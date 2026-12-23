<?php

use App\Actions\Users\DeletePlatformUser;
use App\Actions\Users\ImpersonateUser;
use App\Actions\Users\ProvisionUser;
use App\Concerns\PasswordValidationRules;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Enums\SecurityEvent;
use App\Enums\SubscriptionBillingCycle;
use App\Livewire\Concerns\ManagesUserAssistant;
use App\Models\Company;
use App\Models\Membership;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Auth\Impersonation;
use App\Support\UserPresence;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Users')] class extends Component {
    use ManagesUserAssistant;
    use PasswordValidationRules;
    use WithPagination;

    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public string $subscription_plan_id = '';

    public string $subscription_starts_at = '';

    public string $subscription_ends_at = '';

    public string $billing_cycle = 'yearly';

    #[Locked]
    public ?int $sidebarUserId = null;

    public string $sidebarUserName = '';

    public string $sidebarCompanyId = '';

    public bool $sidebarRestrict = false;

    /** @var list<string> */
    public array $sidebarSections = [];

    #[Locked]
    public ?int $passwordUserId = null;

    public string $passwordUserName = '';

    public string $new_password = '';

    public string $new_password_confirmation = '';

    #[Locked]
    public ?int $roleUserId = null;

    public string $roleUserName = '';

    public string $rolePlatformRole = 'user';

    public string $roleCompanyId = '';

    public string $roleCompanyRole = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
        abort_unless($this->canManageUsers(), 404);

        $this->subscription_starts_at = now()->toDateString();
        $this->subscription_ends_at = now()->addYear()->toDateString();
        $this->billing_cycle = SubscriptionBillingCycle::Yearly->value;
    }

    private function canManageUsers(): bool
    {
        $actor = Auth::user();

        if (! $actor) {
            return false;
        }

        return $actor->can('access-site-admin') || $actor->can('update', $this->company);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSubscriptionPlanId(string $value): void
    {
        if ($value === '' || $this->subscription_starts_at === '') {
            return;
        }

        $this->syncEndsFromCycle();
    }

    public function updatedBillingCycle(string $value): void
    {
        $this->syncEndsFromCycle();
    }

    public function createUser(ProvisionUser $provisioner, SecurityLogRecorder $recorder): void
    {
        abort_unless($this->canManageUsers(), 404);

        $user = $provisioner->handle([
            'name' => $this->name,
            'email' => $this->email,
            'password' => $this->password,
            'password_confirmation' => $this->password_confirmation,
            'subscription_plan_id' => $this->subscription_plan_id,
            'subscription_starts_at' => $this->subscription_starts_at,
            'subscription_ends_at' => $this->subscription_ends_at,
            'billing_cycle' => $this->billing_cycle,
        ], $this->company);

        if (! Auth::user()?->isPlatformOwner()) {
            $this->company->members()->syncWithoutDetaching([
                $user->id => ['role' => CompanyRole::Accountant->value],
            ]);

            if ($user->current_company_id === null) {
                $user->forceFill(['current_company_id' => $this->company->id])->save();
            }
        }

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'provisioned',
            'actor' => Auth::user()?->email,
            'subscription_plan_id' => $user->subscription_plan_id,
            'subscription_ends_at' => optional($user->subscription_ends_at)?->toDateString(),
            'subscription_invoice_id' => $user->subscription_invoice_id,
            'billing_cycle' => $this->billing_cycle,
        ]);

        $invoiceNo = $user->subscriptionInvoice?->invoice_no;

        $this->reset('name', 'email', 'password', 'password_confirmation', 'subscription_plan_id');
        $this->subscription_starts_at = now()->toDateString();
        $this->billing_cycle = SubscriptionBillingCycle::Yearly->value;
        $this->subscription_ends_at = now()->addYear()->toDateString();
        $this->resetPage();
        unset($this->users);

        Flux::toast(
            variant: 'success',
            text: $invoiceNo
                ? __(':name can sign in now. Sales invoice :invoice was posted.', ['name' => $user->name, 'invoice' => $invoiceNo])
                : __(':name can sign in now and will land on company setup.', ['name' => $user->name]),
        );
    }

    public function loginAs(int $userId, ImpersonateUser $impersonator)
    {
        abort_unless(Auth::user()?->can('access-site-admin'), 404);
        abort_if(Impersonation::isActive(), 403);

        $target = $this->platformUser($userId);
        abort_if($target->isDisabled(), 403);
        abort_if($target->site_admin, 403);
        abort_if(Auth::id() === $target->id, 403);
        abort_unless($target->companies()->exists(), 403);

        $within = $target->belongsToCompany($this->company) ? $this->company : null;
        $impersonator->start(Auth::user(), $target, $within, $this->company);

        $company = $within
            ?? $target->fresh()->currentCompany
            ?? $target->companies()->orderBy('name')->first();

        return $this->redirect(route('dashboard', ['company' => $company->slug]), navigate: false);
    }

    protected function assistantTarget(int $userId): User
    {
        return $this->platformUser($userId);
    }

    public function openSetPassword(int $userId): void
    {
        abort_unless($this->canManageUsers(), 404);

        $user = $this->platformUser($userId);

        $this->resetValidation();
        $this->passwordUserId = $user->id;
        $this->passwordUserName = $user->name;
        $this->new_password = '';
        $this->new_password_confirmation = '';

        Flux::modal('user-password')->show();
    }

    public function savePassword(SecurityLogRecorder $recorder): void
    {
        abort_unless($this->canManageUsers(), 404);
        abort_unless($this->passwordUserId !== null, 404);

        $validated = $this->validate([
            'new_password' => $this->passwordRules(),
        ]);

        $user = $this->platformUser($this->passwordUserId);
        $user->forceFill([
            'password' => $validated['new_password'],
            'remember_token' => Str::random(60),
        ])->save();

        if (! $user->is(Auth::user()) && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        }

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'password_set',
            'actor' => Auth::user()?->email,
            'via' => 'company_users_page',
        ]);

        $this->reset('new_password', 'new_password_confirmation', 'passwordUserId', 'passwordUserName');
        Flux::modal('user-password')->close();
        Flux::toast(variant: 'success', text: __('Password set for :name.', ['name' => $user->name]));
    }

    public function deleteUser(int $userId, DeletePlatformUser $deleter): void
    {
        abort_unless($this->canManageUsers(), 404);

        $user = $this->platformUser($userId);

        if ($user->is(Auth::user())) {
            Flux::toast(variant: 'warning', text: __('You cannot delete your own account.'));

            return;
        }

        if ($user->isPlatformOwner()) {
            Flux::toast(variant: 'warning', text: __('Platform owner accounts cannot be deleted.'));

            return;
        }

        if ($user->site_admin && ! $user->isDisabled() && $this->usableSiteAdminCount() <= 1) {
            Flux::toast(variant: 'warning', text: __('At least one site admin is required.'));

            return;
        }

        $name = $user->name;
        $deleter->handle(Auth::user(), $user);

        unset($this->users);
        Flux::toast(variant: 'success', text: __(':name has been deleted.', ['name' => $name]));
    }

    public function openEditRole(int $userId): void
    {
        abort_unless($this->canManageUsers(), 404);

        $user = $this->platformUser($userId);

        $this->resetValidation();
        $this->roleUserId = $user->id;
        $this->roleUserName = $user->name;
        $this->rolePlatformRole = $user->platformRole()->value;
        $this->roleCompanyId = '';
        $this->roleCompanyRole = '';

        $first = $user->companies()->orderBy('name')->first();
        if ($first !== null) {
            $this->roleCompanyId = (string) $first->id;
            $this->roleCompanyRole = (string) ($first->pivot->role ?? '');
        }

        Flux::modal('user-role')->show();
    }

    public function updatedRoleCompanyId(string $value): void
    {
        if ($this->roleUserId === null || $value === '') {
            $this->roleCompanyRole = '';

            return;
        }

        $user = $this->platformUser($this->roleUserId);
        $company = $user->companies()->where('companies.id', (int) $value)->first();
        $this->roleCompanyRole = $company !== null ? (string) ($company->pivot->role ?? '') : '';
    }

    public function saveUserRole(): void
    {
        abort_unless($this->canManageUsers(), 404);

        if ($this->roleUserId === null) {
            return;
        }

        $user = $this->platformUser($this->roleUserId);

        if (Auth::user()?->can('access-platform-owner') && ! $user->isPlatformOwner()) {
            $this->validate([
                'rolePlatformRole' => ['required', Rule::in(array_column(\App\Enums\PlatformRole::cases(), 'value'))],
            ]);

            $user->forceFill([
                'platform_owner' => $this->rolePlatformRole === \App\Enums\PlatformRole::PlatformOwner->value,
                'site_admin' => in_array($this->rolePlatformRole, [
                    \App\Enums\PlatformRole::PlatformOwner->value,
                    \App\Enums\PlatformRole::SiteAdmin->value,
                ], true),
            ])->save();
        }

        if ($this->roleCompanyId !== '' && $this->roleCompanyRole !== '') {
            $this->validate([
                'roleCompanyRole' => ['required', Rule::in(array_column(\App\Enums\CompanyRole::cases(), 'value'))],
            ]);

            $company = $user->companies()->where('companies.id', (int) $this->roleCompanyId)->first();
            if ($company !== null) {
                $user->companies()->updateExistingPivot($company->id, [
                    'role' => $this->roleCompanyRole,
                ]);
            }
        }

        $this->roleUserId = null;
        unset($this->users);
        Flux::modal('user-role')->close();
        Flux::toast(variant: 'success', text: __('User role updated.'));
    }

    /** @return list<array{id: string, name: string}> */
    #[Computed]
    public function roleCompanies(): array
    {
        if ($this->roleUserId === null) {
            return [];
        }

        return $this->platformUser($this->roleUserId)
            ->companies()
            ->orderBy('name')
            ->get(['companies.id', 'companies.name'])
            ->map(fn (Company $company) => ['id' => (string) $company->id, 'name' => $company->name])
            ->all();
    }

    public function toggleSiteAdmin(int $userId): void
    {
        abort_unless(Auth::user()?->can('access-platform-owner'), 403);

        $user = $this->platformUser($userId);

        if ($user->isPlatformOwner()) {
            Flux::toast(variant: 'warning', text: __('Platform owner role cannot be changed.'));

            return;
        }

        $makeAdmin = ! $user->site_admin;
        $user->forceFill(['site_admin' => $makeAdmin])->save();

        unset($this->users);
        Flux::toast(
            variant: 'success',
            text: $makeAdmin
                ? __(':name is now a site admin.', ['name' => $user->name])
                : __(':name is no longer a site admin.', ['name' => $user->name]),
        );
    }

    public function openSidebarAccess(int $userId): void
    {
        abort_unless($this->canManageUsers(), 404);

        $user = $this->platformUser($userId);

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
        abort_unless($this->canManageUsers(), 404);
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
            'actor' => Auth::user()?->email,
            'company_id' => $company->id,
            'from_allowed_sections' => $previous,
            'to_allowed_sections' => $next,
            'via' => 'company_users_page',
        ]);

        Flux::modal('user-sidebar-access')->close();
        unset($this->users);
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

    private function syncEndsFromCycle(): void
    {
        if ($this->subscription_starts_at === '') {
            return;
        }

        $start = \Illuminate\Support\Carbon::parse($this->subscription_starts_at);
        $this->subscription_ends_at = $this->billing_cycle === SubscriptionBillingCycle::Monthly->value
            ? $start->copy()->addMonth()->toDateString()
            : $start->copy()->addYear()->toDateString();
    }

    #[Computed]
    public function plans()
    {
        return SubscriptionPlan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Every platform login, including users of other organizations and
     * accounts still waiting on company setup.
     */
    #[Computed]
    public function users()
    {
        $page = User::query()
            ->when(! Auth::user()?->isPlatformOwner(), function ($query) {
                $query->where('platform_owner', false)
                    ->whereHas('companies', fn ($q) => $q->where('companies.id', $this->company->id));
            })
            ->with([
                'subscriptionPlan',
                'subscriptionInvoice',
                'companies' => fn ($q) => $q->orderBy('name'),
                'companyMemberships' => fn ($q) => $q->with(['company' => fn ($company) => $company->withTrashed()]),
            ])
            ->withCount('companies')
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('phone', 'like', $term)
                        ->orWhereHas('companies', fn ($company) => $company->where('name', 'like', $term));
                });
            })
            ->orderByDesc('id')
            ->paginate(25);

        $presence = UserPresence::forUserIds($page->getCollection()->pluck('id'));

        $page->setCollection(
            $page->getCollection()->map(function (User $user) use ($presence) {
                $row = $presence[$user->id] ?? ['online' => false, 'days' => null];
                $user->setAttribute('presence_online', $row['online']);
                $user->setAttribute('presence_days', $row['days']);

                return $user;
            })
        );

        return $page;
    }

    public function daysNotOpenedLabel(User $user): string
    {
        $days = $user->presence_days;

        return UserPresence::daysLabel(is_numeric($days) ? (int) $days : null);
    }

    private function usableSiteAdminCount(): int
    {
        return User::query()
            ->where('site_admin', true)
            ->whereNull('disabled_at')
            ->count();
    }

    private function platformUser(int $userId): User
    {
        abort_unless($this->canManageUsers(), 404);

        $query = User::query()->whereKey($userId);

        if (! Auth::user()?->isPlatformOwner()) {
            $query->where('platform_owner', false)
                ->whereHas('companies', fn ($q) => $q->where('companies.id', $this->company->id));
        }

        return $query->firstOrFail();
    }

    /**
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

    /**
     * @return list<array{company: string, role: string, restricted: bool, archived: bool}>
     */
    public function membershipRows(User $user): array
    {
        return $user->companyMemberships
            ->sortBy(fn (Membership $m) => mb_strtolower((string) $m->company?->name))
            ->values()
            ->map(function (Membership $membership) {
                $role = $membership->role instanceof CompanyRole
                    ? $membership->role
                    : CompanyRole::tryFrom((string) $membership->role);

                return [
                    'company' => $membership->company?->name ?? __('Unknown'),
                    'role' => $role?->label() ?? (string) $membership->role,
                    'restricted' => $membership->allowed_sections !== null,
                    'archived' => $membership->company?->trashed() === true,
                ];
            })
            ->all();
    }
}; ?>

<section class="w-full" data-test="users-page">
    <div class="mb-6">
        <flux:heading size="xl" level="1" data-test="page-title">{{ __('Users') }}</flux:heading>
        <flux:subheading>
            {{ __('Every user across all organizations, with each membership and role. Review presence, last open, subscription type, sidebar access, or sign in as a selected user.') }}
        </flux:subheading>
    </div>

    <form wire:submit="createUser" class="mb-8 space-y-4 rounded-lg border border-border bg-card p-5" data-test="provision-user-form">
        <flux:heading size="lg">{{ __('New user') }}</flux:heading>

        <div class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" :label="__('Name')" required autocomplete="name" data-test="provision-name" />
            <flux:input
                wire:model="email"
                type="email"
                :label="__('Username (email)')"
                required
                autocomplete="username"
                data-test="provision-email"
            />
            <flux:input
                wire:model="password"
                type="password"
                :label="__('Password')"
                required
                autocomplete="new-password"
                viewable
                data-test="provision-password"
            />
            <flux:input
                wire:model="password_confirmation"
                type="password"
                :label="__('Confirm password')"
                required
                autocomplete="new-password"
                viewable
                data-test="provision-password-confirmation"
            />
        </div>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <flux:select wire:model.live="subscription_plan_id" :label="__('Subscription plan')" required data-test="provision-plan">
                <flux:select.option value="">{{ __('Select a plan') }}</flux:select.option>
                @foreach ($this->plans as $plan)
                    <flux:select.option value="{{ $plan->id }}">
                        {{ $plan->name }} — {{ $plan->formatMonthlyPrice() }}/{{ __('mo') }}
                    </flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="billing_cycle" :label="__('Billing cycle')" required data-test="provision-cycle">
                @foreach (SubscriptionBillingCycle::cases() as $cycle)
                    <flux:select.option value="{{ $cycle->value }}">{{ $cycle->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="subscription_starts_at" type="date" :label="__('Subscription starts')" required data-test="provision-starts" />
            <flux:input wire:model="subscription_ends_at" type="date" :label="__('Subscription ends')" required data-test="provision-ends" />
        </div>
        <flux:text class="text-sm text-muted-foreground">
            {{ __('A posted sales invoice for the plan price will be created in this organization and counted in sales.') }}
        </flux:text>

        @if ($this->plans->isEmpty())
            <flux:callout variant="warning" icon="exclamation-triangle">
                {{ __('Create at least one active subscription plan in Site Admin → Subscriptions before provisioning users.') }}
                <x-slot:actions>
                    <flux:button size="sm" :href="route('admin.plans')" wire:navigate>{{ __('Manage plans') }}</flux:button>
                </x-slot:actions>
            </flux:callout>
        @endif

        <div class="flex justify-end">
            <flux:button variant="primary" type="submit" data-test="provision-submit" :disabled="$this->plans->isEmpty()">
                {{ __('Create user') }}
            </flux:button>
        </div>
    </form>

    <div class="mb-4">
        <flux:input
            wire:model.live.debounce.300ms="search"
            :label="__('Search')"
            placeholder="{{ __('Name, email, phone, or organization') }}"
            class="w-full max-w-md"
            data-test="users-search"
        />
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm" data-test="users-table">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('User') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Organizations & roles') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Presence') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Days not opened') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Customer type') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Plan') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Joined') }}</th>
                    @can('access-platform-owner')
                        <th class="px-4 py-2 text-left">{{ __('Chat') }}</th>
                    @endcan
                    <th class="px-4 py-2 text-right">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->users as $user)
                    @php($memberships = $this->membershipRows($user))
                    <tr data-test="user-row" data-user-id="{{ $user->id }}" class="hover:bg-muted/50 @if($user->isDisabled()) opacity-60 @endif">
                        <td class="px-4 py-3 align-top">
                            <div class="font-medium">
                                {{ $user->name }}
                                @if ($user->platform_owner)
                                    <flux:badge size="sm" color="amber" class="ms-1">{{ __('Platform owner') }}</flux:badge>
                                @elseif ($user->site_admin)
                                    <flux:badge size="sm" color="purple" class="ms-1">{{ __('Site admin') }}</flux:badge>
                                @endif
                            </div>
                            <div class="text-muted-foreground">{{ $user->email }}</div>
                            @if ($user->phone)
                                <div class="text-xs text-muted-foreground tabular-nums">{{ $user->phone }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 align-top" data-test="user-memberships">
                            @if ($memberships === [])
                                <flux:badge size="sm" color="amber">{{ __('No organization') }}</flux:badge>
                            @else
                                <ul class="space-y-1.5">
                                    @foreach ($memberships as $row)
                                        <li class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-medium">{{ $row['company'] }}</span>
                                            <flux:badge size="sm" color="zinc">{{ $row['role'] }}</flux:badge>
                                            @if ($row['archived'])
                                                <flux:badge size="sm" color="zinc" data-test="membership-deleted-badge">{{ __('Deleted') }}</flux:badge>
                                            @endif
                                            @if ($row['restricted'])
                                                <flux:badge size="sm" color="amber" data-test="sidebar-restricted-badge">{{ __('Sidebar limited') }}</flux:badge>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                        <td class="px-4 py-3 align-top">
                            @if ($user->isDisabled())
                                <flux:badge size="sm" color="red">{{ __('Disabled') }}</flux:badge>
                            @elseif ($user->subscriptionRequiresRenewal())
                                <flux:badge size="sm" color="red" data-test="status-expired">{{ __('Expired') }}</flux:badge>
                            @elseif ($user->companies_count === 0)
                                <flux:badge size="sm" color="amber" data-test="status-pending-setup">{{ __('Pending setup') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="green" data-test="status-active">{{ __('Active') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3 align-top" data-test="user-presence">
                            @if ($user->presence_online)
                                <flux:badge size="sm" color="green" data-test="presence-online">{{ __('Online') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc" data-test="presence-offline">{{ __('Offline') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3 align-top text-muted-foreground tabular-nums" data-test="user-days-not-opened">
                            {{ $this->daysNotOpenedLabel($user) }}
                        </td>
                        <td class="px-4 py-3 align-top" data-test="user-customer-type">
                            @if ($user->isPayingSubscriber())
                                <flux:badge size="sm" color="green" data-test="customer-type-paying">{{ __('Paying subscriber') }}</flux:badge>
                            @elseif ($user->isOnTrial())
                                <flux:badge size="sm" color="amber" data-test="customer-type-trial">{{ __('Trial customer') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc" data-test="customer-type-neither">{{ __('Neither') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3 align-top text-muted-foreground">
                            <div>{{ $user->subscriptionPlan?->name ?? '—' }}</div>
                            <div class="text-xs">{{ \App\Support\Locales::displayDate($user->subscription_ends_at) }}</div>
                            @if ($user->subscriptionInvoice)
                                <div class="text-xs">{{ $user->subscriptionInvoice->invoice_no }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 align-top text-muted-foreground">
                            {{ \App\Support\Locales::displayDate($user->created_at?->timezone(config('app.timezone'))) }}
                        </td>
                        @can('access-platform-owner')
                            <td class="px-4 py-3 align-top" data-test="user-chat-toggle">
                                @include('pages.admin.partials.user-assistant')
                            </td>
                        @endcan
                        <td class="px-4 py-3 align-top text-right" data-test="user-actions-cell">
                            <flux:dropdown align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" data-test="user-actions" />

                                <flux:menu>
                                    <flux:menu.item
                                        icon="key"
                                        wire:click="openSetPassword({{ $user->id }})"
                                        data-test="set-user-password"
                                    >{{ __('Set password') }}</flux:menu.item>

                                    <flux:menu.item
                                        icon="bars-3"
                                        wire:click="openSidebarAccess({{ $user->id }})"
                                        data-test="edit-user-sidebar"
                                        :disabled="$memberships === []"
                                    >{{ __('Sidebar access') }}</flux:menu.item>

                                    @if (! $user->site_admin && ! $user->isDisabled() && Auth::id() !== $user->id && $user->companies_count > 0)
                                        <flux:menu.item
                                            icon="arrow-right-start-on-rectangle"
                                            wire:click="loginAs({{ $user->id }})"
                                            wire:confirm="{{ __('Sign in as :name? You will see the app exactly as they do.', ['name' => $user->name]) }}"
                                            data-test="login-as-user"
                                        >{{ __('Login as user') }}</flux:menu.item>
                                    @endif

                                    <flux:menu.item
                                        icon="shield-check"
                                        wire:click="openEditRole({{ $user->id }})"
                                        data-test="edit-user-role"
                                    >{{ __('Edit role') }}</flux:menu.item>

                                    @if (Auth::id() !== $user->id && ! $user->platform_owner)
                                        <flux:menu.item
                                            icon="trash"
                                            variant="danger"
                                            wire:click="deleteUser({{ $user->id }})"
                                            wire:confirm="{{ __('Delete :name? This removes their login. Their organizations stay.', ['name' => $user->name]) }}"
                                            data-test="delete-user"
                                        >{{ __('Delete user') }}</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="px-4 py-6 text-center text-muted-foreground">{{ __('No users yet.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $this->users->links() }}
    </div>

    <flux:modal name="user-role" class="max-w-lg">
        <form wire:submit="saveUserRole" class="space-y-6" data-test="user-role-form">
            <div>
                <flux:heading size="lg">{{ __('Edit role') }}</flux:heading>
                <flux:subheading>{{ $roleUserName }}</flux:subheading>
            </div>

            @can('access-platform-owner')
                <flux:select wire:model="rolePlatformRole" :label="__('Platform role')" data-test="role-platform-select">
                    @foreach (\App\Enums\PlatformRole::cases() as $platformRole)
                        <flux:select.option value="{{ $platformRole->value }}">{{ $platformRole->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endcan

            @if ($this->roleCompanies !== [])
                <flux:select wire:model.live="roleCompanyId" :label="__('Organization')" data-test="role-company-select">
                    @foreach ($this->roleCompanies as $org)
                        <flux:select.option value="{{ $org['id'] }}">{{ $org['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="roleCompanyRole" :label="__('Organization role')" data-test="role-company-role-select">
                    @foreach (\App\Enums\CompanyRole::cases() as $companyRole)
                        <flux:select.option value="{{ $companyRole->value }}">{{ $companyRole->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="edit-role-save">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="user-password" class="max-w-lg">
        <form wire:submit="savePassword" class="space-y-6" data-test="user-password-form">
            <div>
                <flux:heading size="lg">{{ __('Set password') }}</flux:heading>
                <flux:subheading>{{ $passwordUserName }}</flux:subheading>
            </div>

            <flux:input
                wire:model="new_password"
                type="password"
                :label="__('New password')"
                required
                autocomplete="new-password"
                viewable
                data-test="set-password"
            />
            <flux:input
                wire:model="new_password_confirmation"
                type="password"
                :label="__('Confirm password')"
                required
                autocomplete="new-password"
                viewable
                data-test="set-password-confirmation"
            />
            <flux:text class="text-sm text-muted-foreground">
                {{ __('The user signs in with this password. Existing sessions for that account are signed out.') }}
            </flux:text>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="set-password-save">{{ __('Save') }}</flux:button>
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
                <flux:select wire:model.live="sidebarCompanyId" :label="__('Organization')" data-test="sidebar-company">
                    @foreach ($this->sidebarCompanies as $org)
                        <flux:select.option value="{{ $org['id'] }}">{{ $org['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:switch
                    wire:model.live="sidebarRestrict"
                    :label="__('Limit sidebar sections')"
                    :description="__('When on, only the checked sections appear for this user in the selected organization.')"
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
</section>
