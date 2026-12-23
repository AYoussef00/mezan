<?php

use App\Enums\CompanyRole;
use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaEvidenceType;
use App\Enums\ZatcaRegulatoryPermission;
use App\Enums\ZatcaRegulatoryPhase;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Models\ZatcaRegulatoryPhaseRecord;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaRegulatoryAccess;
use App\Services\Zatca\ZatcaRegulatoryPhaseWorkflow;
use App\Services\Zatca\ZatcaRegulatoryProfile;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('ZATCA regulatory phase')] class extends Component {
    use WithFileUploads;

    public Company $company;

    public string $regulatory_phase = '';

    public string $phase_2_enforcement_date = '';

    public string $phase_2_wave = '';

    public string $phase_2_notification_date = '';

    public string $phase_2_notification_reference = '';

    public bool $voluntary_phase_2_enabled = false;

    public string $voluntary_phase_2_effective_date = '';

    public string $phase_verification_source = '';

    public string $evidence_effective_date = '';

    public string $verification_notes = '';

    public string $change_reason = '';

    public bool $confirm_historical = false;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $evidence = [];

    public string $exception_reason = '';

    public string $password = '';

    public string $two_factor_code = '';

    public bool $exception_confirmed = false;

    public string $rejection_reason = '';

    public function mount(Company $company): void
    {
        abort_unless($company->supports(JurisdictionCapability::ZatcaEInvoicing), 404);
        abort_unless(ZatcaRegulatoryAccess::can(Auth::user(), $company, ZatcaRegulatoryPermission::View), 403);

        $this->company = $company;
    }

    public function submit(ZatcaRegulatoryPhaseWorkflow $workflow): void
    {
        $this->guarded(function () use ($workflow) {
            $this->validateUploads();
            $workflow->submit($this->company, $this->user(), $this->input(), $this->evidence);
        });

        $this->resetForm();
        Flux::toast(variant: 'success', text: __('Submitted. The phase applies only once the record is verified.'));
    }

    public function submitAsSingleApprover(ZatcaRegulatoryPhaseWorkflow $workflow): void
    {
        $this->guarded(function () use ($workflow) {
            $this->validateUploads();
            $workflow->correctAsSingleApprover(
                $this->company,
                $this->user(),
                [...$this->input(), 'exception_reason' => $this->exception_reason],
                $this->evidence,
                $this->password,
                $this->two_factor_code !== '' ? $this->two_factor_code : null,
                $this->exception_confirmed,
            );
        });

        $this->resetForm();
        Flux::toast(variant: 'success', text: __('The correction is verified. Every owner has been notified.'));
    }

    public function verify(int $recordId, ZatcaRegulatoryPhaseWorkflow $workflow): void
    {
        $this->guarded(fn () => $workflow->verify($this->record($recordId), $this->user()));

        Flux::toast(variant: 'success', text: __('Regulatory phase verified.'));
    }

    public function reject(int $recordId, ZatcaRegulatoryPhaseWorkflow $workflow): void
    {
        $this->guarded(fn () => $workflow->reject($this->record($recordId), $this->user(), $this->rejection_reason));

        $this->rejection_reason = '';
        Flux::toast(text: __('Record rejected.'));
    }

    public function setGrant(int $membershipId, string $permission, bool $grant, ZatcaRegulatoryAccess $access): void
    {
        $membership = Membership::query()->where('company_id', $this->company->id)->findOrFail($membershipId);

        $this->guarded(fn () => $access->setGrant(
            $this->company,
            $this->user(),
            $membership,
            ZatcaRegulatoryPermission::from($permission),
            $grant,
        ));
    }

    private function guarded(callable $action): void
    {
        try {
            $action();
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } finally {
            $this->password = '';
            $this->two_factor_code = '';
            unset($this->current, $this->pending, $this->history, $this->grants);
        }
    }

    private function validateUploads(): void
    {
        $this->validate([
            'evidence' => ['array', 'max:5'],
            'evidence.*' => ['file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(): array
    {
        return [
            'regulatory_phase' => $this->regulatory_phase,
            'phase_2_enforcement_date' => $this->phase_2_enforcement_date,
            'phase_2_wave' => $this->phase_2_wave,
            'phase_2_notification_date' => $this->phase_2_notification_date,
            'phase_2_notification_reference' => $this->phase_2_notification_reference,
            'voluntary_phase_2_enabled' => $this->voluntary_phase_2_enabled,
            'voluntary_phase_2_effective_date' => $this->voluntary_phase_2_effective_date,
            'phase_verification_source' => $this->phase_verification_source,
            'evidence_effective_date' => $this->evidence_effective_date,
            'verification_notes' => $this->verification_notes,
            'change_reason' => $this->change_reason,
            'confirm_historical' => $this->confirm_historical,
        ];
    }

    private function resetForm(): void
    {
        $this->reset([
            'regulatory_phase', 'phase_2_enforcement_date', 'phase_2_wave', 'phase_2_notification_date',
            'phase_2_notification_reference', 'voluntary_phase_2_enabled', 'voluntary_phase_2_effective_date',
            'phase_verification_source', 'evidence_effective_date', 'verification_notes', 'change_reason',
            'confirm_historical', 'evidence', 'exception_reason', 'exception_confirmed',
        ]);
    }

    private function record(int $id): ZatcaRegulatoryPhaseRecord
    {
        return ZatcaRegulatoryPhaseRecord::query()->where('company_id', $this->company->id)->findOrFail($id);
    }

    private function user(): User
    {
        return Auth::user();
    }

    #[Computed]
    public function current(): ?ZatcaRegulatoryPhaseRecord
    {
        return ZatcaRegulatoryProfile::for($this->company)->current();
    }

    #[Computed]
    public function pending(): ?ZatcaRegulatoryPhaseRecord
    {
        return ZatcaRegulatoryProfile::for($this->company)->pending();
    }

    #[Computed]
    public function history()
    {
        return ZatcaRegulatoryPhaseRecord::query()
            ->where('company_id', $this->company->id)
            ->with('evidence')
            ->orderByDesc('version')
            ->get();
    }

    /**
     * Members an Owner may grant regulatory permissions to.
     */
    #[Computed]
    public function grants()
    {
        if ($this->user()->companyRole($this->company) !== CompanyRole::Owner) {
            return collect();
        }

        return Membership::query()
            ->where('company_id', $this->company->id)
            ->where('user_id', '!=', $this->user()->id)
            ->with('user')
            ->get()
            ->filter(fn (Membership $m): bool => ZatcaRegulatoryAccess::grantableTo($m->role) !== []);
    }

    public function with(): array
    {
        $user = $this->user();

        try {
            $soleManager = app(ZatcaRegulatoryAccess::class)->otherManagers($this->company, $user) === 0;
        } catch (Throwable) {
            $soleManager = false;
        }

        return [
            'today' => ZatcaRegulatoryProfile::for($this->company)->applicableOn(now()),
            'integration' => ZatcaCompanySettings::for($this->company)->integrationStatus(),
            'canManage' => ZatcaRegulatoryAccess::can($user, $this->company, ZatcaRegulatoryPermission::Manage),
            'canEvidence' => ZatcaRegulatoryAccess::can($user, $this->company, ZatcaRegulatoryPermission::Evidence),
            'soleManager' => $soleManager,
            'twoFactor' => $user->hasEnabledTwoFactorAuthentication(),
            'phases' => ZatcaRegulatoryPhase::cases(),
            'sources' => ZatcaEvidenceType::cases(),
        ];
    }
}; ?>

<section class="w-full space-y-6">
    <div>
        <flux:heading size="xl" level="1" data-test="page-title">{{ __('ZATCA regulatory phase') }}</flux:heading>
        <flux:subheading>{{ __('Which e-invoicing phase applies to this organization, and from when. This is recorded from official ZATCA notices, not from the Fatoora connection.') }}</flux:subheading>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        <flux:card class="space-y-2" data-test="regulatory-current">
            <flux:heading>{{ __('Applies today') }}</flux:heading>
            <flux:text class="text-lg font-medium" data-test="regulatory-phase-today">{{ $today->phase->label() }}</flux:text>
            @if ($this->current)
                <flux:text>{{ __('Version :version, verified :date', ['version' => $this->current->version, 'date' => $this->current->verified_at?->toDateString()]) }}</flux:text>
                @if ($this->current->phase_2_enforcement_date)
                    <flux:text>{{ __('Phase 2 enforcement date: :date', ['date' => $this->current->phase_2_enforcement_date->toDateString()]) }}</flux:text>
                @endif
                @if ($this->current->voluntary_phase_2_effective_date)
                    <flux:text>{{ __('Voluntary Phase 2 from: :date', ['date' => $this->current->voluntary_phase_2_effective_date->toDateString()]) }}</flux:text>
                @endif
            @else
                <flux:text>{{ __('No verified regulatory phase is on record yet.') }}</flux:text>
            @endif
        </flux:card>

        <flux:card class="space-y-2" data-test="regulatory-integration">
            <flux:heading>{{ __('Fatoora connection') }}</flux:heading>
            <flux:text class="text-lg font-medium">{{ $integration->label() }}</flux:text>
            <flux:text>{{ __('A connection does not decide the regulatory phase, and its absence does not mean Phase 1.') }}</flux:text>
        </flux:card>
    </div>

    @error('record')
        <flux:callout variant="danger" icon="exclamation-triangle" data-test="regulatory-error">
            <flux:callout.text>{{ $message }}</flux:callout.text>
        </flux:callout>
    @enderror

    @if ($this->pending)
        <flux:card class="space-y-3" data-test="regulatory-pending">
            <flux:heading>{{ __('Waiting for verification: version :version', ['version' => $this->pending->version]) }}</flux:heading>
            <flux:text>{{ $this->pending->regulatory_phase->label() }} · {{ $this->pending->phase_verification_source->label() }}</flux:text>
            @if ($this->pending->isHighImpact())
                <flux:text>{{ __('This change affects documents already issued and must be verified by a different authorized person.') }}</flux:text>
            @endif
            @if ($canManage)
                <div class="flex flex-wrap items-end gap-2">
                    <flux:button variant="primary" wire:click="verify({{ $this->pending->id }})" data-test="regulatory-verify">{{ __('Verify') }}</flux:button>
                    <flux:input wire:model="rejection_reason" :placeholder="__('Reason for rejecting')" class="max-w-sm" />
                    <flux:button variant="danger" wire:click="reject({{ $this->pending->id }})" data-test="regulatory-reject">{{ __('Reject') }}</flux:button>
                </div>
                <flux:error name="rejection_reason" />
                <flux:error name="evidence" />
            @endif
        </flux:card>
    @endif

    @if ($canManage && ! $this->pending)
        <flux:card class="space-y-4" data-test="regulatory-form">
            <flux:heading>{{ $this->current ? __('Submit a correction') : __('Record the regulatory phase') }}</flux:heading>

            <div class="grid gap-4 md:grid-cols-2">
                <flux:select wire:model.live="regulatory_phase" :label="__('Regulatory phase')">
                    <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                    @foreach ($phases as $phase)
                        <flux:select.option value="{{ $phase->value }}">{{ $phase->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="phase_verification_source" :label="__('Based on')">
                    <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                    @foreach ($sources as $source)
                        <flux:select.option value="{{ $source->value }}">{{ $source->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($regulatory_phase === 'phase_2')
                <div class="grid gap-4 md:grid-cols-2">
                    <flux:input type="date" wire:model="phase_2_enforcement_date" :label="__('Phase 2 enforcement date')" />
                    <flux:input wire:model="phase_2_wave" :label="__('Wave')" />
                    <flux:input type="date" wire:model="phase_2_notification_date" :label="__('Notification date')" />
                    <flux:input wire:model="phase_2_notification_reference" :label="__('Notification reference')" />
                    <flux:checkbox wire:model.live="voluntary_phase_2_enabled" :label="__('Adopted Phase 2 voluntarily')" />
                    @if ($voluntary_phase_2_enabled)
                        <flux:input type="date" wire:model="voluntary_phase_2_effective_date" :label="__('Voluntary adoption effective date')" />
                    @endif
                </div>
            @endif

            <flux:input type="date" wire:model="evidence_effective_date" :label="__('Evidence date')" />
            <flux:textarea wire:model="verification_notes" :label="__('Verification notes')" rows="2" />
            @if ($this->current)
                <flux:textarea wire:model="change_reason" :label="__('Reason for the correction')" rows="2" />
            @endif
            <flux:input type="file" wire:model="evidence" multiple accept=".pdf,.png,.jpg,.jpeg" :label="__('Evidence')" :description="__('PDF, PNG or JPG up to 10 MB each.')" />
            <flux:checkbox wire:model="confirm_historical" :label="__('I understand this change may affect documents already issued.')" />
            <flux:error name="confirm_historical" />

            <div class="flex gap-2">
                <flux:button variant="primary" wire:click="submit" data-test="regulatory-submit">{{ __('Submit for verification') }}</flux:button>
            </div>

            @if ($this->current && $soleManager)
                <flux:separator />
                <div class="space-y-3" data-test="regulatory-exception">
                    <flux:heading size="sm">{{ __('No one else can approve this correction') }}</flux:heading>
                    <flux:text>{{ __('A correction that affects issued documents normally needs a second approver. As the only authorized person, you can approve it yourself after confirming your identity. Every owner will be notified.') }}</flux:text>
                    <flux:textarea wire:model="exception_reason" :label="__('Why no second approver is available')" rows="3" />
                    <flux:input type="password" wire:model="password" :label="__('Your password')" autocomplete="current-password" />
                    @if ($twoFactor)
                        <flux:input wire:model="two_factor_code" :label="__('Two-factor code')" autocomplete="one-time-code" />
                    @endif
                    <flux:checkbox wire:model="exception_confirmed" :label="__('I confirm I am approving this correction without a second approver.')" />
                    <flux:error name="exception_confirmed" />
                    <flux:button variant="danger" wire:click="submitAsSingleApprover" data-test="regulatory-exception-submit">{{ __('Approve as the only authorized person') }}</flux:button>
                </div>
            @endif
        </flux:card>
    @endif

    <flux:card class="space-y-3" data-test="regulatory-history">
        <flux:heading>{{ __('History') }}</flux:heading>
        @forelse ($this->history as $record)
            <div class="border-t border-border pt-3 first:border-t-0 first:pt-0" data-test="regulatory-history-row">
                <flux:text class="font-medium">
                    {{ __('Version :version', ['version' => $record->version]) }} · {{ $record->regulatory_phase->label() }} · {{ $record->status->label() }}
                    @if ($record->single_person_exception)
                        · {{ __('Single approver') }}
                    @endif
                </flux:text>
                <flux:text>{{ $record->phase_verification_source->label() }} · {{ __('Submitted :date', ['date' => $record->submitted_at->toDateString()]) }}</flux:text>
                @if ($record->rejection_reason)
                    <flux:text>{{ __('Rejected: :reason', ['reason' => $record->rejection_reason]) }}</flux:text>
                @endif
                @if ($canEvidence)
                    @foreach ($record->evidence as $file)
                        <flux:link href="{{ route('zatca.regulatory.evidence', [$company, $file->id]) }}" data-test="regulatory-evidence-link">{{ $file->original_filename }}</flux:link>
                    @endforeach
                @endif
            </div>
        @empty
            <flux:text>{{ __('Nothing recorded yet.') }}</flux:text>
        @endforelse
    </flux:card>

    @if ($this->grants->isNotEmpty())
        <flux:card class="space-y-3" data-test="regulatory-grants">
            <flux:heading>{{ __('Who else can work with the regulatory phase') }}</flux:heading>
            @foreach ($this->grants as $member)
                @foreach (\App\Services\Zatca\ZatcaRegulatoryAccess::grantableTo($member->role) as $permission)
                    @php($on = in_array($permission->value, (array) ($member->zatca_permissions ?? []), true))
                    <div class="flex items-center justify-between gap-4">
                        <flux:text>{{ $member->user?->name }} · {{ $member->role->label() }} · {{ match ($permission) {
                            \App\Enums\ZatcaRegulatoryPermission::Manage => __('Can record and verify'),
                            \App\Enums\ZatcaRegulatoryPermission::Evidence => __('Can read evidence'),
                            \App\Enums\ZatcaRegulatoryPermission::View => __('Can view'),
                        } }}</flux:text>
                        <flux:button size="sm" wire:click="setGrant({{ $member->id }}, '{{ $permission->value }}', {{ $on ? 'false' : 'true' }})">
                            {{ $on ? __('Revoke') : __('Grant') }}
                        </flux:button>
                    </div>
                @endforeach
            @endforeach
        </flux:card>
    @endif
</section>
