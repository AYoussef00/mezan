<?php

use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaEnvironment;
use App\Models\Company;
use App\Services\Zatca\CsrGenerator;
use App\Services\Zatca\FatooraClientFactory;
use App\Services\Zatca\ZatcaCompanySettings;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('ZATCA e-invoicing')] class extends Component {
    public Company $company;

    public bool $enabled = false;

    public string $environment = 'simulation';

    public string $seller_name = '';

    public string $crn = '';

    public string $egs_serial = '';

    public string $otp = '';

    public string $manual_csid = '';

    public string $manual_secret = '';

    public string $manual_certificate = '';

    public ?string $lastError = null;

    public ?string $lastSuccess = null;

    public function mount(Company $company): void
    {
        abort_unless($company->supports(JurisdictionCapability::ZatcaEInvoicing), 404);

        $this->company = $company;
        $settings = ZatcaCompanySettings::for($company);

        $this->enabled = $settings->enabled();
        $this->environment = $settings->environment()->value;
        $this->seller_name = $settings->sellerName();
        $this->crn = (string) ($settings->crn() ?? '');
        $this->egs_serial = (string) ($settings->egSSerialNumber() ?? '');
    }

    public function saveProfile(): void
    {
        $this->validate([
            'seller_name' => ['required', 'string', 'max:255'],
            'environment' => ['required', 'in:simulation,production'],
            'crn' => ['nullable', 'string', 'max:64'],
            'egs_serial' => ['nullable', 'string', 'max:255'],
        ]);

        ZatcaCompanySettings::for($this->company)->merge([
            'enabled' => $this->enabled,
            'environment' => $this->environment,
            'seller_name' => $this->seller_name,
            'crn' => $this->crn !== '' ? $this->crn : null,
            'egs_serial' => $this->egs_serial !== '' ? $this->egs_serial : null,
        ]);

        $this->company->refresh();
        $this->lastSuccess = __('ZATCA settings saved.');
        $this->lastError = null;
    }

    public function generateCsr(CsrGenerator $generator): void
    {
        $this->saveProfile();

        try {
            $settings = ZatcaCompanySettings::for($this->company->fresh());
            $result = $generator->generate($settings);

            $settings->merge([
                'private_key' => $result['private_key'],
                'csr' => $result['csr'],
                'egs_serial' => $result['egs_serial'],
            ]);

            $this->egs_serial = $result['egs_serial'];
            $this->company->refresh();
            $this->lastSuccess = __('CSR and private key generated. Request a compliance CSID with the OTP from Fatoora.');
            $this->lastError = null;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->lastSuccess = null;
        }
    }

    public function requestComplianceCsid(FatooraClientFactory $clients): void
    {
        $this->validate([
            'otp' => ['required', 'string', 'min:4', 'max:16'],
        ]);

        $settings = ZatcaCompanySettings::for($this->company->fresh());
        $csr = $settings->csrPem();
        if ($csr === null) {
            $this->lastError = __('Generate a CSR before requesting a compliance CSID.');
            $this->lastSuccess = null;

            return;
        }

        $csrOnly = preg_replace('/-----BEGIN ZATCA METADATA-----.*?-----END ZATCA METADATA-----\n/s', '', $csr) ?? $csr;
        $csrBase64 = base64_encode($csrOnly);

        try {
            $client = $clients->make($settings->environment());
            $result = $client->requestComplianceCsid($csrBase64, $this->otp);

            $token = (string) ($result['binarySecurityToken'] ?? '');
            $secret = (string) ($result['secret'] ?? '');
            $certificate = $token !== '' ? base64_decode($token, true) : false;

            $settings->merge([
                'compliance_csid' => $token !== '' ? $token : null,
                'compliance_secret' => $secret !== '' ? $secret : null,
                'certificate' => is_string($certificate) && $certificate !== '' ? $certificate : null,
                // For simulation onboarding, compliance CSID is also used to report
                // until a production CSID is issued via the compliance checks flow.
                'csid' => $token !== '' ? $token : null,
                'secret' => $secret !== '' ? $secret : null,
                'compliance_request_id' => $result['request_id'] ?? null,
            ]);

            $this->otp = '';
            $this->company->refresh();
            $this->lastSuccess = __('Compliance CSID stored. Simplified invoices can now be reported after posting.');
            $this->lastError = null;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->lastSuccess = null;
        }
    }

    public function saveManualCredentials(): void
    {
        $this->validate([
            'manual_csid' => ['required', 'string'],
            'manual_secret' => ['required', 'string'],
            'manual_certificate' => ['nullable', 'string'],
        ]);

        ZatcaCompanySettings::for($this->company)->merge([
            'csid' => $this->manual_csid,
            'secret' => $this->manual_secret,
            'certificate' => $this->manual_certificate !== '' ? $this->manual_certificate : null,
            'enabled' => true,
        ]);

        $this->enabled = true;
        $this->manual_csid = '';
        $this->manual_secret = '';
        $this->manual_certificate = '';
        $this->company->refresh();
        $this->lastSuccess = __('CSID credentials saved.');
        $this->lastError = null;
    }

    public function with(): array
    {
        $settings = ZatcaCompanySettings::for($this->company);

        return [
            'settings' => $settings,
            'vatNumber' => $settings->vatNumber(),
            'hasCsr' => filled($settings->csrPem()),
            'hasCredentials' => $settings->hasProductionCredentials(),
            'environments' => ZatcaEnvironment::cases(),
        ];
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout
        :heading="__('ZATCA e-invoicing')"
        :subheading="__('Connect MIZAN to Fatoora for simplified (B2C) tax invoices: TLV QR on every posted invoice, and optional reporting once a CSID is onboarded.')"
        contentClass="max-w-3xl"
    >
        <div class="space-y-8" data-test="zatca-settings">
            @if ($lastSuccess)
                <flux:callout variant="success" icon="check-circle">{{ $lastSuccess }}</flux:callout>
            @endif
            @if ($lastError)
                <flux:callout variant="danger" icon="exclamation-triangle">{{ $lastError }}</flux:callout>
            @endif

            <div class="rounded-lg border border-border p-4 space-y-4">
                <flux:heading size="sm">{{ __('Seller profile') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">
                    {{ __('VAT number') }}:
                    <span class="font-medium text-foreground">{{ $vatNumber ?: __('Not set — add it on the company profile') }}</span>
                </flux:text>

                <flux:switch wire:model.live="enabled" :label="__('Enable ZATCA reporting')" />

                <flux:select wire:model="environment" :label="__('Environment')">
                    @foreach ($environments as $env)
                        <flux:select.option :value="$env->value">{{ $env->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="seller_name" :label="__('Seller name on invoices')" />
                <flux:input wire:model="crn" :label="__('Commercial registration (CRN)')" />
                <flux:input wire:model="egs_serial" :label="__('EGS device serial')" :description="__('Leave blank to auto-generate when creating a CSR.')" />

                <flux:button variant="primary" wire:click="saveProfile">{{ __('Save') }}</flux:button>
            </div>

            <div class="rounded-lg border border-border p-4 space-y-4">
                <flux:heading size="sm">{{ __('Onboarding') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">
                    {{ __('1) Generate a CSR. 2) In the Fatoora portal, create an OTP for this EGS. 3) Request a compliance CSID below.') }}
                </flux:text>

                <div class="flex flex-wrap gap-3">
                    <flux:button wire:click="generateCsr" variant="filled">{{ __('Generate CSR') }}</flux:button>
                </div>

                @if ($hasCsr)
                    <flux:badge color="green" size="sm">{{ __('CSR on file') }}</flux:badge>
                    <flux:input wire:model="otp" :label="__('Fatoora OTP')" autocomplete="one-time-code" />
                    <flux:button wire:click="requestComplianceCsid" variant="primary">{{ __('Request compliance CSID') }}</flux:button>
                @endif

                @if ($hasCredentials)
                    <flux:badge color="green">{{ __('CSID configured — reporting enabled') }}</flux:badge>
                @else
                    <flux:badge color="zinc">{{ __('No CSID yet — QR will still be generated locally') }}</flux:badge>
                @endif
            </div>

            <div class="rounded-lg border border-border p-4 space-y-4">
                <flux:heading size="sm">{{ __('Paste existing CSID') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">
                    {{ __('If you already completed onboarding outside MIZAN, paste the binary security token (CSID), secret, and certificate PEM.') }}
                </flux:text>
                <flux:textarea wire:model="manual_csid" :label="__('CSID / binary security token')" rows="3" />
                <flux:input wire:model="manual_secret" type="password" :label="__('Secret')" viewable />
                <flux:textarea wire:model="manual_certificate" :label="__('Certificate PEM (optional)')" rows="4" />
                <flux:button wire:click="saveManualCredentials" variant="primary">{{ __('Save credentials') }}</flux:button>
            </div>
        </div>
    </x-pages::settings.layout>
</section>
