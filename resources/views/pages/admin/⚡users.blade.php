<?php

use App\Actions\Users\BillProvisionedSubscription;
use App\Actions\Users\ImpersonateUser;
use App\Concerns\ProfileValidationRules;
use App\Enums\Section;
use App\Enums\SecurityEvent;
use App\Enums\SubscriptionBillingCycle;
use App\Livewire\Concerns\ManagesUserAssistant;
use App\Models\Company;
use App\Models\Membership;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Auth\Impersonation;
use App\Support\Locales;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Security\AccessRevoker;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Site Admin — Users')] class extends Component {
    use ManagesUserAssistant;
    use ProfileValidationRules;
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    /** '' = all, 'active' = signed-in-able, 'disabled' = locked out. */
    #[Url(as: 'status')]
    public string $statusFilter = '';

    /** The user being edited. Locked — the client must not be able to retarget it. */
    #[Locked]
    public ?int $editingId = null;

    /**
     * Deliberately named for the columns they map to, not the `f_`-prefixed
     * convention used elsewhere: ProfileValidationRules' Rule::unique() infers
     * the column from the property name, so `f_email` would check a column that
     * doesn't exist and let duplicates through.
     */
    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $locale = '';

    public string $subscription_plan_id = '';

    public string $subscription_starts_at = '';

    public string $subscription_ends_at = '';

    public string $billing_cycle = 'yearly';

    public bool $issue_invoice = true;

    public string $disableReason = '';

    /** User whose company sidebar sections are being edited. */
    #[Locked]
    public ?int $sidebarUserId = null;

    public string $sidebarUserName = '';

    public string $sidebarCompanyId = '';

    /** Empty = unrestricted (role defaults). Otherwise Section values. */
    public bool $sidebarRestrict = false;

    /** @var list<string> */
    public array $sidebarSections = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    /**
     * Grant or revoke the site-admin role. Refuses to remove the last remaining
     * usable admin — a disabled admin can't sign in, so they don't count.
     */
    public function toggleSiteAdmin(int $userId): void
    {
        $user = $this->authorizedUser($userId);

        if ($user->site_admin && $this->usableSiteAdminCount() <= 1 && ! $user->isDisabled()) {
            Flux::toast(variant: 'warning', text: __('At least one site admin is required.'));

            return;
        }

        $user->forceFill(['site_admin' => ! $user->site_admin])->save();

        Flux::toast(variant: 'success', text: $user->site_admin
            ? __(':name is now a site admin.', ['name' => $user->name])
            : __('Removed site admin from :name.', ['name' => $user->name]));
    }

    public function openEdit(int $userId): void
    {
        $user = $this->authorizedUser($userId);

        $this->resetValidation();
        $this->editingId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->phone = $user->phone ?? '';
        $this->locale = $user->locale ?? '';
        $this->subscription_plan_id = $user->subscription_plan_id ? (string) $user->subscription_plan_id : '';
        $this->subscription_starts_at = optional($user->subscription_starts_at)?->toDateString() ?? '';
        $this->subscription_ends_at = optional($user->subscription_ends_at)?->toDateString() ?? '';
        $this->billing_cycle = SubscriptionBillingCycle::Yearly->value;
        $this->issue_invoice = true;

        Flux::modal('user-form')->show();
    }

    /**
     * Save the name/email edit. Profile fields are fillable; subscription
     * columns are force-filled so they cannot be mass-assigned elsewhere.
     */
    public function saveUser(SecurityLogRecorder $recorder, BillProvisionedSubscription $biller): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $user = User::findOrFail($this->editingId);

        $validated = $this->validate([
            ...$this->profileRules($user->id, withPhone: true),
            'subscription_plan_id' => [
                'nullable',
                'integer',
                Rule::exists('subscription_plans', 'id'),
            ],
            'subscription_starts_at' => ['nullable', 'date', 'required_with:subscription_plan_id'],
            'subscription_ends_at' => [
                'nullable',
                'date',
                'required_with:subscription_plan_id',
                'after_or_equal:subscription_starts_at',
            ],
            'billing_cycle' => ['required', Rule::enum(SubscriptionBillingCycle::class)],
            'issue_invoice' => ['boolean'],
        ]);
        $validated['locale'] = filled($validated['locale'] ?? null) ? $validated['locale'] : null;

        $previousEnds = optional($user->subscription_ends_at)?->toDateString();

        $validated['phone'] = filled($validated['phone'] ?? null)
            ? preg_replace('/\D+/', '', (string) $validated['phone'])
            : null;

        $user->fill(collect($validated)->only(['name', 'email', 'phone', 'locale'])->all());

        /* @chisel-email-verification */
        // A changed address is unproven until the new one is confirmed — same
        // rule the user's own profile page applies to themselves.
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        /* @end-chisel-email-verification */

        $user->forceFill([
            'subscription_plan_id' => $validated['subscription_plan_id'] ?: null,
            'subscription_starts_at' => $validated['subscription_starts_at'] ?: null,
            'subscription_ends_at' => $validated['subscription_ends_at'] ?: null,
        ])->save();

        $invoiceNo = null;
        $shouldBill = $this->issue_invoice
            && filled($validated['subscription_plan_id'])
            && filled($validated['subscription_ends_at'])
            && (
                $user->subscription_invoice_id === null
                || $previousEnds !== $validated['subscription_ends_at']
            );

        if ($shouldBill) {
            $billingCompany = auth()->user()?->currentCompany;
            abort_unless($billingCompany !== null, 422);

            $plan = SubscriptionPlan::query()->findOrFail((int) $validated['subscription_plan_id']);
            $invoice = $biller->handle(
                user: $user->fresh(),
                plan: $plan,
                cycle: SubscriptionBillingCycle::from($validated['billing_cycle']),
                company: $billingCompany,
                invoiceDate: $validated['subscription_starts_at'] ?: now()->toDateString(),
            );
            $invoiceNo = $invoice->invoice_no;
            $user->refresh();
        }

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'profile_updated',
            'actor' => auth()->user()?->email,
            'subscription_plan_id' => $user->subscription_plan_id,
            'subscription_ends_at' => optional($user->subscription_ends_at)?->toDateString(),
            'subscription_invoice_id' => $user->subscription_invoice_id,
        ]);

        Flux::modal('user-form')->close();
        Flux::toast(
            variant: 'success',
            text: $invoiceNo
                ? __('User updated. Sales invoice :invoice was posted.', ['invoice' => $invoiceNo])
                : __('User updated.'),
        );
    }

    public function loginAs(int $userId, ImpersonateUser $impersonator)
    {
        $target = $this->authorizedUser($userId);
        abort_if(Impersonation::isActive(), 403);
        abort_if($target->site_admin, 403);
        abort_if($target->isDisabled(), 403);
        abort_if(auth()->id() === $target->id, 403);
        abort_unless($target->companies()->exists(), 403);

        $impersonator->start(auth()->user(), $target);

        $company = $target->fresh()->currentCompany ?? $target->companies()->orderBy('name')->first();

        return $this->redirect(route('dashboard', ['company' => $company->slug]), navigate: false);
    }

    /**
     * Open the site-admin sidebar section editor for a user across their companies.
     */
    public function openSidebarAccess(int $userId): void
    {
        $user = $this->authorizedUser($userId);

        $this->resetValidation();
        $this->sidebarUserId = $user->id;
        $this->sidebarUserName = $user->name;
        $this->sidebarCompanyId = '';
        $this->sidebarRestrict = false;
        $this->sidebarSections = [];

        $first = $user->companies()->orderBy('name')->first();
        if ($first !== null) {
            $this->sidebarCompanyId = (string) $first->id;
            $this->loadSidebarMembershipState($user, $first);
        }

        Flux::modal('user-sidebar-access')->show();
    }

    public function updatedSidebarCompanyId(string $value): void
    {
        if ($this->sidebarUserId === null || $value === '') {
            $this->sidebarRestrict = false;
            $this->sidebarSections = [];

            return;
        }

        $user = User::findOrFail($this->sidebarUserId);
        $company = Company::findOrFail((int) $value);
        abort_unless($user->belongsToCompany($company), 404);

        $this->loadSidebarMembershipState($user, $company);
    }

    public function saveSidebarAccess(SecurityLogRecorder $recorder): void
    {
        abort_unless(auth()->user()?->site_admin, 404);
        abort_unless($this->sidebarUserId !== null, 404);

        $validated = $this->validate([
            'sidebarCompanyId' => ['required', 'integer', Rule::exists('companies', 'id')],
            'sidebarRestrict' => ['boolean'],
            'sidebarSections' => ['array'],
            'sidebarSections.*' => [Rule::in(Section::values())],
        ]);

        if ($validated['sidebarRestrict'] && ($validated['sidebarSections'] ?? []) === []) {
            $this->addError('sidebarSections', __('Select at least one section, or turn off the restriction.'));

            return;
        }

        $user = User::findOrFail($this->sidebarUserId);
        $company = Company::findOrFail((int) $validated['sidebarCompanyId']);
        abort_unless($user->belongsToCompany($company), 404);

        $membership = Membership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $previous = $membership->allowed_sections;
        $next = $validated['sidebarRestrict']
            ? array_values(array_unique($validated['sidebarSections']))
            : null;

        $membership->forceFill(['allowed_sections' => $next])->save();

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'sidebar_sections_updated',
            'actor' => auth()->user()?->email,
            'company_id' => $company->id,
            'from_allowed_sections' => $previous,
            'to_allowed_sections' => $next,
        ]);

        Flux::modal('user-sidebar-access')->close();
        Flux::toast(variant: 'success', text: __('Sidebar access updated for :name.', ['name' => $user->name]));
    }

    private function loadSidebarMembershipState(User $user, Company $company): void
    {
        $membership = Membership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->first();

        if ($membership === null) {
            $this->sidebarRestrict = false;
            $this->sidebarSections = [];

            return;
        }

        $this->sidebarRestrict = $membership->allowed_sections !== null;
        $this->sidebarSections = $membership->allowed_sections
            ?? array_map(fn (Section $s) => $s->value, Section::cases());
    }

    /* @chisel-email-verification */
    public function markEmailVerified(int $userId, SecurityLogRecorder $recorder): void
    {
        $user = $this->authorizedUser($userId);

        if ($user->hasVerifiedEmail()) {
            return;
        }

        // markEmailAsVerified() fires Verified, which the security log listener
        // already records against the user.
        $user->markEmailAsVerified();

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'email_marked_verified',
            'actor' => auth()->user()?->email,
        ]);

        Flux::toast(variant: 'success', text: __(':name\'s email is now verified.', ['name' => $user->name]));
    }

    public function resendVerification(int $userId): void
    {
        $user = $this->authorizedUser($userId);

        if ($user->hasVerifiedEmail()) {
            return;
        }

        $user->sendEmailVerificationNotification();

        Flux::toast(variant: 'success', text: __('Verification link sent to :email.', ['email' => $user->email]));
    }
    /* @end-chisel-email-verification */

    /**
     * Send the standard password-reset link. The admin never sets, sees, or
     * bypasses the password. PasswordResetLinkSent is logged by the listener.
     */
    public function sendPasswordReset(int $userId, SecurityLogRecorder $recorder): void
    {
        $user = $this->authorizedUser($userId);

        Password::sendResetLink(['email' => $user->email]);

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'password_reset_sent',
            'actor' => auth()->user()?->email,
        ]);

        Flux::toast(variant: 'success', text: __('Password reset link sent to :email.', ['email' => $user->email]));
    }

    /**
     * Clear a user's two-factor enrolment when they've lost their authenticator
     * and recovery codes. Weakens the account, so it is logged twice: Fortify's
     * TwoFactorAuthenticationDisabled event (via the security log listener) and
     * an admin-attributed row here. Passkeys are untouched.
     */
    public function resetTwoFactor(int $userId, DisableTwoFactorAuthentication $disable, SecurityLogRecorder $recorder): void
    {
        $user = $this->authorizedUser($userId);

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return;
        }

        // The admin portal requires 2FA, so clearing the last enrolled admin
        // would lock every operator out of /admin with no way back in.
        if ($user->site_admin && $this->twoFactorSiteAdminCount() <= 1) {
            Flux::toast(variant: 'warning', text: __('At least one site admin must keep two-factor authentication.'));

            return;
        }

        $disable($user);
        $user->twoFactorRememberedDevices()->delete();

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'two_factor_reset',
            'actor' => auth()->user()?->email,
        ]);

        Flux::toast(variant: 'success', text: __('Two-factor authentication reset for :name.', ['name' => $user->name]));
    }

    /**
     * Lock the account out of the platform, or let it back in.
     *
     * Disabling tears down sessions, OAuth tokens and the API keys the user
     * minted; re-enabling does not bring those back — they sign in again and
     * re-mint them.
     */
    public function toggleDisabled(int $userId, AccessRevoker $revoker, SecurityLogRecorder $recorder): void
    {
        $user = $this->authorizedUser($userId);

        if ($user->isDisabled()) {
            $user->forceFill([
                'disabled_at' => null,
                'disabled_by' => null,
                'disabled_reason' => null,
            ])->save();

            $recorder->record(SecurityEvent::UserEnabled, $user, metadata: [
                'actor' => auth()->user()?->email,
            ]);

            Flux::toast(variant: 'success', text: __(':name can sign in again.', ['name' => $user->name]));

            return;
        }

        if ($user->is(auth()->user())) {
            Flux::toast(variant: 'warning', text: __('You cannot disable your own account.'));

            return;
        }

        if ($user->site_admin && $this->usableSiteAdminCount() <= 1) {
            Flux::toast(variant: 'warning', text: __('At least one site admin must stay enabled.'));

            return;
        }

        $reason = trim($this->disableReason);

        DB::transaction(function () use ($user, $reason, $revoker) {
            $user->forceFill([
                'disabled_at' => now(),
                'disabled_by' => auth()->user()?->email,
                'disabled_reason' => $reason !== '' ? $reason : null,
            ])->save();

            $revoker->revokeForAccountDisabled($user);
        });

        $this->disableReason = '';

        $recorder->record(SecurityEvent::UserDisabled, $user, metadata: [
            'actor' => auth()->user()?->email,
            'reason' => $reason !== '' ? $reason : null,
        ]);

        Flux::toast(variant: 'success', text: __(':name has been disabled.', ['name' => $user->name]));
    }

    protected function assistantTarget(int $userId): User
    {
        return $this->authorizedUser($userId);
    }

    /**
     * Re-check the site-admin guard on every mutation and resolve the target.
     *
     * The route middleware does not run on Livewire's XHR endpoint, and
     * Livewire::test() bypasses HTTP middleware entirely — this in-component
     * guard is the one that actually holds.
     */
    private function authorizedUser(int $userId): User
    {
        abort_unless(auth()->user()?->site_admin, 404);

        return User::findOrFail($userId);
    }

    /** Site admins who could actually sign in and use the portal. */
    private function usableSiteAdminCount(): int
    {
        return User::query()
            ->where('site_admin', true)
            ->whereNull('disabled_at')
            ->count();
    }

    private function twoFactorSiteAdminCount(): int
    {
        return User::query()
            ->where('site_admin', true)
            ->whereNull('disabled_at')
            ->whereNotNull('two_factor_secret')
            ->whereNotNull('two_factor_confirmed_at')
            ->count();
    }

    #[Computed]
    public function plans()
    {
        return SubscriptionPlan::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Companies the sidebar-access user belongs to.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function sidebarCompanies(): array
    {
        if ($this->sidebarUserId === null) {
            return [];
        }

        return User::find($this->sidebarUserId)
            ?->companies()
            ->orderBy('name')
            ->get(['companies.id', 'companies.name'])
            ->map(fn (Company $c) => ['id' => $c->id, 'name' => $c->name])
            ->all() ?? [];
    }

    /**
     * @return list<Section>
     */
    #[Computed]
    public function sectionOptions(): array
    {
        return Section::cases();
    }

    #[Computed]
    public function users()
    {
        return User::query()
            ->with('subscriptionPlan')
            ->withCount('companies')
            ->when($this->statusFilter === 'active', fn ($q) => $q->whereNull('disabled_at'))
            ->when($this->statusFilter === 'disabled', fn ($q) => $q->whereNotNull('disabled_at'))
            ->when($this->search !== '', fn ($q) => $q->where(function ($q) {
                $q->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('email', 'like', '%'.$this->search.'%')
                    ->orWhere('phone', 'like', '%'.$this->search.'%');
            }))
            ->orderBy('name')
            ->paginate(25);
    }
}; ?>

<x-pages::admin.layout
    :heading="__('Users')"
    :subheading="__('Every user on the platform.')"
    content-class="max-w-5xl"
>
    <div class="mb-4 flex flex-wrap items-end gap-3">
        <flux:input
            wire:model.live.debounce.300ms="search"
            placeholder="{{ __('Search name, email, or phone…') }}"
            icon="magnifying-glass"
            class="sm:max-w-md"
            data-test="user-search"
        />

        <flux:select wire:model.live="statusFilter" class="max-w-[180px]" data-test="user-status-filter">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="disabled">{{ __('Disabled') }}</flux:select.option>
        </flux:select>
    </div>

    <flux:input
        wire:model="disableReason"
        :label="__('Reason for disabling (optional)')"
        placeholder="{{ __('e.g. Abuse report, compromised account, customer request') }}"
        class="mb-4 sm:max-w-md"
        data-test="disable-reason"
    />

    {{-- Mobile: stacked cards --}}
    <div class="space-y-3 lg:hidden">
        @forelse ($this->users as $user)
            <div class="rounded-lg border border-border p-4 @if($user->isDisabled()) opacity-60 @endif" wire:key="user-card-{{ $user->id }}">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="font-medium">{{ $user->name }}</div>
                        <div class="text-sm text-muted-foreground">{{ $user->email }}</div>
                        @if ($user->phone)
                            <div class="text-sm text-muted-foreground tabular-nums">{{ $user->phone }}</div>
                        @endif
                    </div>
                    <div class="flex flex-col items-end gap-2">
                        @include('pages.admin.partials.user-active-toggle', ['user' => $user])
                        @if ($user->site_admin)
                            <flux:badge color="purple" size="sm">{{ __('Site admin') }}</flux:badge>
                        @endif
                    </div>
                </div>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                    <flux:badge :color="$user->hasEnabledTwoFactorAuthentication() ? 'green' : 'zinc'" size="sm">
                        {{ $user->hasEnabledTwoFactorAuthentication() ? __('2FA on') : __('2FA off') }}
                    </flux:badge>
                    @if ($user->subscriptionRequiresRenewal())
                        <flux:badge color="amber" size="sm">{{ __('Subscription expired') }}</flux:badge>
                    @elseif ($user->subscriptionPlan)
                        <span>{{ $user->subscriptionPlan->name }} · {{ $user->subscription_ends_at?->isoFormat('ll') }}</span>
                    @endif
                    <span>{{ trans_choice(':count company|:count companies', $user->companies_count, ['count' => $user->companies_count]) }}</span>
                    <span>{{ __('Joined :date', ['date' => $user->created_at?->isoFormat('ll')]) }}</span>
                </div>
                @if ($user->isDisabled())
                    <div class="mt-2 text-xs text-muted-foreground" data-test="user-disabled-note">
                        {{ __('Disabled :when by :by', [
                            'when' => $user->disabled_at?->isoFormat('ll'),
                            'by' => $user->disabled_by ?? '—',
                        ]) }}@if ($user->disabled_reason) — {{ $user->disabled_reason }}@endif
                    </div>
                @endif
                <div class="mt-3">
                    @include('pages.admin.partials.user-row-actions', ['user' => $user])
                </div>
            </div>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground">{{ __('No users found.') }}</flux:text>
        @endforelse
    </div>

    {{-- Desktop: full table --}}
    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Name') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Email') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Phone') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Account') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Plan') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('2FA') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ trans('assistant.label') }}</th>
                    <th class="px-4 py-2 text-right font-medium">{{ __('Companies') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Joined') }}</th>
                    <th class="px-4 py-2 text-right font-medium"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->users as $user)
                    <tr wire:key="user-row-{{ $user->id }}" data-test="user-row" class="@if($user->isDisabled()) opacity-60 @endif">
                        <td class="px-4 py-2 font-medium">{{ $user->name }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $user->email }}</td>
                        <td class="px-4 py-2 text-muted-foreground tabular-nums">{{ $user->phone ?: '—' }}</td>
                        <td class="px-4 py-2">
                            @include('pages.admin.partials.user-active-toggle', ['user' => $user])
                        </td>
                        <td class="px-4 py-2">
                            <div class="flex flex-wrap items-center gap-1">
                                @if ($user->isDisabled())
                                    <flux:badge color="red" size="sm" data-test="user-disabled-badge">{{ __('Disabled') }}</flux:badge>
                                @elseif ($user->subscriptionRequiresRenewal())
                                    <flux:badge color="amber" size="sm">{{ __('Expired') }}</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                                @endif
                                @if ($user->site_admin)
                                    <flux:badge color="purple" size="sm">{{ __('Site admin') }}</flux:badge>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">
                            @if ($user->subscriptionPlan)
                                <div>{{ $user->subscriptionPlan->name }}</div>
                                <div class="text-xs">{{ $user->subscription_ends_at?->isoFormat('ll') ?? '—' }}</div>
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            <flux:badge :color="$user->hasEnabledTwoFactorAuthentication() ? 'green' : 'zinc'" size="sm">
                                {{ $user->hasEnabledTwoFactorAuthentication() ? __('On') : __('Off') }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-2">@include('pages.admin.partials.user-assistant')</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($user->companies_count) }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $user->created_at?->isoFormat('ll') }}</td>
                        <td class="px-4 py-2 text-right">
                            @include('pages.admin.partials.user-row-actions', ['user' => $user])
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="px-4 py-8 text-center text-muted-foreground">{{ __('No users found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->users->links() }}</div>

    <flux:modal name="user-form" class="max-w-lg">
        <form wire:submit="saveUser" class="space-y-6">
            <flux:heading size="lg">{{ __('Edit user') }}</flux:heading>

            <flux:input wire:model="name" :label="__('Name')" required data-test="user-name" />
            <flux:input wire:model="email" type="email" :label="__('Email')" required data-test="user-email" />
            <flux:input wire:model="phone" type="tel" :label="__('Phone')" placeholder="05XXXXXXXX" data-test="user-phone" />
            <flux:select
                wire:model="locale"
                :label="__('System language')"
                :description="__('The language of the staff app. Invoices sent to customers use each customer\'s document language.')"
                data-test="user-locale-select"
            >
                <flux:select.option value="">{{ __('Default (:locale)', ['locale' => Locales::label(config('app.default_locale'))]) }}</flux:select.option>
                @foreach (Locales::options() as $code => $label)
                    <flux:select.option :value="$code">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:separator variant="subtle" />

            <flux:heading size="sm">{{ __('Subscription') }}</flux:heading>
            <flux:select wire:model="subscription_plan_id" :label="__('Plan')" data-test="user-plan">
                <flux:select.option value="">{{ __('No plan') }}</flux:select.option>
                @foreach ($this->plans as $plan)
                    <flux:select.option value="{{ $plan->id }}">
                        {{ $plan->name }}@if (! $plan->is_active) ({{ __('inactive') }})@endif
                    </flux:select.option>
                @endforeach
            </flux:select>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="billing_cycle" :label="__('Billing cycle')" data-test="user-cycle">
                    @foreach (SubscriptionBillingCycle::cases() as $cycle)
                        <flux:select.option value="{{ $cycle->value }}">{{ $cycle->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <div class="flex items-end pb-1">
                    <flux:switch wire:model="issue_invoice" :label="__('Post sales invoice')" />
                </div>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="subscription_starts_at" type="date" :label="__('Starts')" data-test="user-starts" />
                <flux:input wire:model="subscription_ends_at" type="date" :label="__('Ends')" data-test="user-ends" />
            </div>
            <flux:text class="text-sm text-muted-foreground">
                {{ __('When enabled, a posted invoice for the plan price is created in your current organization.') }}
            </flux:text>

            {{-- @chisel-email-verification --}}
            <flux:text class="text-sm text-muted-foreground">
                {{ __('Changing the email clears its verified status and the user will need to confirm the new address.') }}
            </flux:text>
            {{-- @end-chisel-email-verification --}}

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="user-save">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="user-sidebar-access" class="max-w-lg">
        <form wire:submit="saveSidebarAccess" class="space-y-6" data-test="user-sidebar-form">
            <div>
                <flux:heading size="lg">{{ __('Sidebar access') }}</flux:heading>
                <flux:subheading>{{ $sidebarUserName }}</flux:subheading>
            </div>

            @if ($this->sidebarCompanies === [])
                <flux:text class="text-sm text-muted-foreground">{{ __('This user does not belong to any company yet.') }}</flux:text>
            @else
                <flux:select wire:model.live="sidebarCompanyId" :label="__('Company')" data-test="sidebar-company">
                    @foreach ($this->sidebarCompanies as $company)
                        <flux:select.option value="{{ $company['id'] }}">{{ $company['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:switch
                    wire:model.live="sidebarRestrict"
                    :label="__('Limit sidebar sections')"
                    :description="__('When on, only the checked sections appear for this user in the selected company — including Owners.')"
                    data-test="sidebar-restrict"
                />

                @if ($sidebarRestrict)
                    <flux:fieldset>
                        <flux:legend>{{ __('Visible sections') }}</flux:legend>
                        <flux:description>{{ __('Unchecked sections are hidden from the sidebar and blocked by access control.') }}</flux:description>
                        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            @foreach ($this->sectionOptions as $section)
                                <flux:checkbox
                                    wire:model="sidebarSections"
                                    value="{{ $section->value }}"
                                    :label="$section->label()"
                                    data-test="sidebar-section-{{ $section->value }}"
                                />
                            @endforeach
                        </div>
                        <flux:error name="sidebarSections" />
                    </flux:fieldset>
                @endif
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                @if ($this->sidebarCompanies !== [])
                    <flux:button variant="primary" type="submit" data-test="sidebar-save">{{ __('Save') }}</flux:button>
                @endif
            </div>
        </form>
    </flux:modal>
</x-pages::admin.layout>
