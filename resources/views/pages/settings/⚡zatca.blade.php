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

    public string $manual_private_key = '';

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
            $this->lastSuccess = __('The certificate request is ready. Get a one-time code from the Fatoora portal, then paste it in the last step.');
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
            $this->lastError = __('Create the certificate request before issuing the certificate.');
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

            $state = [
                'compliance_csid' => $token !== '' ? $token : null,
                'compliance_secret' => $secret !== '' ? $secret : null,
                'certificate' => is_string($certificate) && $certificate !== '' ? $certificate : null,
                'compliance_request_id' => $result['request_id'] ?? null,
            ];

            // Simulation reports with the compliance certificate. Production
            // keeps that certificate for compliance checks until the production CSID is issued.
            if ($settings->environment() !== ZatcaEnvironment::Production) {
                $state['csid'] = $token !== '' ? $token : null;
                $state['secret'] = $secret !== '' ? $secret : null;
            }

            $settings->merge($state);

            $this->otp = '';
            $this->company->refresh();
            $this->lastSuccess = __('The certificate is saved. Individual invoices are reported after posting. Company invoices are cleared before they are delivered.');
            $this->lastError = null;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->lastSuccess = null;
        }
    }

    public function requestProductionCsid(FatooraClientFactory $clients): void
    {
        $settings = ZatcaCompanySettings::for($this->company->fresh());

        if ($settings->environment() !== ZatcaEnvironment::Production) {
            $this->lastError = __('Production certificate requests are only available in the production environment.');
            $this->lastSuccess = null;

            return;
        }

        $csid = $settings->complianceCsid();
        $secret = $settings->complianceSecret();
        $requestId = (string) data_get($settings->all(), 'compliance_request_id', '');

        if ($csid === null || $secret === null || $requestId === '') {
            $this->lastError = __('Issue the compliance certificate before requesting the production certificate.');
            $this->lastSuccess = null;

            return;
        }

        try {
            $result = $clients->make($settings->environment())->requestProductionCsid($csid, $secret, $requestId);
            $token = (string) ($result['binarySecurityToken'] ?? '');
            $productionSecret = (string) ($result['secret'] ?? '');
            $certificate = $token !== '' ? base64_decode($token, true) : false;

            $settings->merge([
                'csid' => $token !== '' ? $token : null,
                'secret' => $productionSecret !== '' ? $productionSecret : null,
                'certificate' => is_string($certificate) && $certificate !== '' ? $certificate : $settings->certificatePem(),
                'production_request_id' => $result['request_id'] ?? null,
                'enabled' => true,
            ]);

            $this->enabled = true;
            $this->company->refresh();
            $this->lastSuccess = __('The production certificate is saved. Company invoices are cleared before they are delivered.');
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
            'manual_certificate' => ['required', 'string'],
            'manual_private_key' => ['required', 'string'],
        ]);

        ZatcaCompanySettings::for($this->company)->merge([
            'csid' => $this->manual_csid,
            'secret' => $this->manual_secret,
            'certificate' => $this->manual_certificate,
            'private_key' => $this->manual_private_key,
            'enabled' => true,
        ]);

        $this->enabled = true;
        $this->manual_csid = '';
        $this->manual_secret = '';
        $this->manual_certificate = '';
        $this->manual_private_key = '';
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
        :subheading="__('Posted invoices are sent to ZATCA after this connection is complete.')"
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

                <flux:switch wire:model.live="enabled" :label="__('Enable ZATCA e-invoicing')" />

                <flux:select wire:model="environment" :label="__('Environment')">
                    @foreach ($environments as $env)
                        <flux:select.option :value="$env->value">{{ $env->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="seller_name" :label="__('Seller name on invoices')" />
                <flux:input wire:model="crn" :label="__('Commercial registration (CRN)')" />
                <flux:input wire:model="egs_serial" :label="__('EGS device serial')" :description="__('Leave blank to auto-generate when creating a CSR.')" />

                <flux:button variant="primary" wire:click="saveProfile" data-test="zatca-save-profile">{{ __('Save') }}</flux:button>
            </div>

            <div class="rounded-lg border border-border p-5 space-y-5">
                <div class="space-y-1">
                    <flux:heading size="sm">{{ __('Connect the certificate') }}</flux:heading>
                    <flux:text class="text-sm text-muted-foreground">
                        {{ __('Follow the three steps in order. The connection is complete only after the certificate is issued.') }}
                    </flux:text>
                </div>

                <ol class="space-y-4">
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-900 text-xs font-semibold text-white dark:bg-white dark:text-zinc-900">1</span>
                        <div class="min-w-0 flex-1 space-y-3">
                            <div>
                                <p class="text-sm font-semibold text-foreground">{{ __('Create the certificate request') }}</p>
                                <p class="mt-1 text-sm text-muted-foreground">{{ __('MEZAN builds the request from the seller details you saved above.') }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <flux:button wire:click="generateCsr" variant="primary" data-test="zatca-generate-csr">{{ __('Create certificate request') }}</flux:button>
                                @if ($hasCsr)
                                    <flux:badge color="green" size="sm">{{ __('Certificate request is ready') }}</flux:badge>
                                @endif
                            </div>
                        </div>
                    </li>

                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-900 text-xs font-semibold text-white dark:bg-white dark:text-zinc-900">2</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-foreground">{{ __('Get a one-time code from the Fatoora portal') }}</p>
                            <p class="mt-1 text-sm text-muted-foreground">{{ __('In the Fatoora portal, create a one-time code for this device. The code expires quickly, so use it right away.') }}</p>
                        </div>
                    </li>

                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-900 text-xs font-semibold text-white dark:bg-white dark:text-zinc-900">3</span>
                        <div class="min-w-0 flex-1 space-y-3">
                            <div>
                                <p class="text-sm font-semibold text-foreground">{{ __('Paste the code and issue the certificate') }}</p>
                                <p class="mt-1 text-sm text-muted-foreground">
                                    @if ($hasCsr)
                                        {{ __('Paste the code from the Fatoora portal, then issue the certificate.') }}
                                    @else
                                        {{ __('This step opens after the certificate request is created.') }}
                                    @endif
                                </p>
                            </div>
                            @if ($hasCsr)
                                <flux:input wire:model="otp" :label="__('Fatoora verification code')" autocomplete="one-time-code" data-test="zatca-otp" />
                                <flux:button wire:click="requestComplianceCsid" variant="primary" data-test="zatca-request-csid">{{ __('Issue the certificate') }}</flux:button>
                            @endif
                            @if ($environment === 'production' && $settings->hasComplianceCredentials() && ! $settings->hasProductionCredentials())
                                <flux:button wire:click="requestProductionCsid" variant="primary" data-test="zatca-request-production-csid">{{ __('Request the production certificate') }}</flux:button>
                            @endif
                        </div>
                    </li>
                </ol>

                @if ($hasCredentials)
                    <flux:callout variant="success" icon="check-circle" data-test="zatca-csid-ready">
                        <p class="font-medium">{{ __('Linked to ZATCA') }}</p>
                        <p class="mt-1">{{ __('Individual invoices are reported after posting. Company invoices are cleared before they are delivered.') }}</p>
                    </flux:callout>
                @else
                    <flux:callout variant="warning" icon="information-circle">
                        <p class="font-medium">{{ __('Not linked yet') }}</p>
                        <p class="mt-1">{{ __('Invoices are not sent to ZATCA until the certificate is issued. A local code can still be printed on individual invoices.') }}</p>
                    </flux:callout>
                @endif
            </div>

            <div class="rounded-lg border border-border p-4 space-y-4">
                <flux:heading size="sm">{{ __('Already have a certificate?') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">
                    {{ __('If the certificate was issued outside MEZAN, paste it here. You need the security token, the secret, the certificate, and the private key.') }}
                </flux:text>
                <flux:textarea wire:model="manual_csid" :label="__('CSID / binary security token')" rows="3" />
                <flux:input wire:model="manual_secret" type="password" :label="__('Secret')" viewable />
                <flux:textarea wire:model="manual_certificate" :label="__('Certificate PEM (required for XAdES)')" rows="4" />
                <flux:textarea wire:model="manual_private_key" :label="__('Private key PEM (required for XAdES)')" rows="4" />
                <flux:button wire:click="saveManualCredentials" variant="primary">{{ __('Save credentials') }}</flux:button>
            </div>
        </div>
    </x-pages::settings.layout>
</section>
