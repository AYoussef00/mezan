<?php

use App\Enums\JurisdictionCapability;
use App\Enums\ZatcaEnvironment;
use App\Models\Company;
use App\Services\Zatca\QrImageEncoder;
use App\Services\Zatca\TlvQrEncoder;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaOnboarding;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('ZATCA e-invoicing')] class extends Component {
    public Company $company;

    // Step 1 — company data
    public string $seller_name = '';

    public string $tax_number = '';

    public string $crn = '';

    public string $address_street_name = '';

    public string $address_building_number = '';

    public string $address_district = '';

    public string $address_city = '';

    public string $address_postal_code = '';

    public string $branch_name = '';

    public string $invoice_types = '1100';

    public bool $enabled = false;

    // Step 2 — environment
    public string $environment = 'simulation';

    // Step 3 — OTP
    public string $otp = '';

    // Advanced
    public bool $showAdvanced = false;

    public string $manual_csid = '';

    public string $manual_secret = '';

    public string $manual_certificate = '';

    public string $manual_private_key = '';

    public string $retire_vat_confirmation = '';

    public string $retire_reason = '';

    public string $retire_password = '';

    public string $retire_two_factor_code = '';

    public ?string $lastError = null;

    public ?string $lastErrorDetails = null;

    public ?string $lastSuccess = null;

    public function mount(Company $company): void
    {
        abort_unless($company->supports(JurisdictionCapability::ZatcaEInvoicing), 404);

        $this->company = $company;
        $this->fillFromCompany();
    }

    private function fillFromCompany(): void
    {
        $settings = ZatcaCompanySettings::for($this->company);

        $this->seller_name = $settings->sellerName();
        $this->tax_number = (string) ($this->company->tax_number ?? '');
        $this->crn = (string) ($settings->crn() ?? '');
        $this->address_street_name = (string) ($this->company->address_street_name ?: $this->company->address_line1 ?: '');
        $this->address_building_number = (string) ($this->company->address_building_number ?? '');
        $this->address_district = (string) ($this->company->address_district ?? '');
        $this->address_city = (string) ($this->company->address_city ?? '');
        $this->address_postal_code = (string) ($this->company->address_postal_code ?? '');
        $this->branch_name = (string) data_get($settings->all(), 'branch_name', '');
        $this->invoice_types = $settings->invoiceTypes();
        $this->environment = $settings->environment()->value;
        $this->enabled = $settings->enabled();
    }

    public function saveProfile(): void
    {
        $onboarding = app(ZatcaOnboarding::class);
        $this->resetMessages();

        $this->validate([
            'seller_name' => ['required', 'string', 'max:255'],
            'tax_number' => ['required', 'string', 'max:32'],
            'crn' => ['required', 'string', 'max:32'],
            'address_street_name' => ['required', 'string', 'max:255'],
            'address_building_number' => ['required', 'string', 'max:16'],
            'address_district' => ['required', 'string', 'max:255'],
            'address_city' => ['required', 'string', 'max:255'],
            'address_postal_code' => ['required', 'string', 'max:16'],
            'branch_name' => ['nullable', 'string', 'max:100'],
            'invoice_types' => ['required', 'in:1100,1000,0100'],
        ]);

        $digits = fn (string $value) => preg_replace('/\D+/', '', $this->toLatinDigits($value)) ?? '';

        $this->company->forceFill([
            'tax_number' => $digits($this->tax_number),
            'company_registration_number' => $digits($this->crn),
            'address_street_name' => trim($this->address_street_name),
            'address_building_number' => $digits($this->address_building_number),
            'address_district' => trim($this->address_district),
            'address_city' => trim($this->address_city),
            'address_postal_code' => $digits($this->address_postal_code),
        ])->save();

        $settings = ZatcaCompanySettings::for($this->company);
        $previousTypes = $settings->invoiceTypes();
        $typesChanged = $previousTypes !== $this->invoice_types;

        if ($typesChanged && $settings->hasProtectedIdentity()) {
            $this->addError('invoice_types', __('The Production device is issued for the current invoice types. Retire the Production device before changing them.'));

            return;
        }

        $settings->merge([
            'seller_name' => trim($this->seller_name),
            'crn' => $digits($this->crn),
            'branch_name' => trim($this->branch_name) ?: null,
            'invoice_types' => $this->invoice_types,
        ]);

        $this->company->refresh();
        $this->fillFromCompany();

        $issues = $onboarding->profileIssues($this->company);
        foreach ($issues as $field => $message) {
            $this->addError($field, $message);
        }

        if ($issues !== []) {
            $this->lastError = __('Fix the highlighted fields to continue.');

            return;
        }

        // The device certificate encodes the invoice types, so a change needs a new device.
        if ($typesChanged && filled(ZatcaCompanySettings::for($this->company)->csrPem())) {
            try {
                $onboarding->disconnect($this->company);
            } catch (\RuntimeException $e) {
                ZatcaCompanySettings::for($this->company->refresh())->merge(['invoice_types' => $previousTypes]);
                $this->company->refresh();
                $this->fillFromCompany();
                $this->addError('invoice_types', $e->getMessage());

                return;
            }
        }

        ZatcaCompanySettings::for($this->company->refresh())->merge(['profile_confirmed' => true]);
        $this->company->refresh();
        $this->lastSuccess = __('Company data verified. Next: prepare the e-invoicing device.');
    }

    public function editProfile(): void
    {
        $this->resetMessages();
        ZatcaCompanySettings::for($this->company)->merge(['profile_confirmed' => false]);
        $this->company->refresh();
    }

    public function createDevice(): void
    {
        $onboarding = app(ZatcaOnboarding::class);
        $this->resetMessages();
        $this->validate(['environment' => ['required', 'in:simulation,production']]);

        try {
            ZatcaCompanySettings::for($this->company)->merge(['environment' => $this->environment]);
            $onboarding->createDevice($this->company->refresh());
            $this->company->refresh();
            $this->lastSuccess = __('The device is ready. Now get the verification code from the Fatoora portal.');
        } catch (\Throwable $e) {
            $this->fail($e, __('The device could not be prepared.'));
        }
    }

    public function backToDevice(): void
    {
        $this->resetMessages();

        try {
            ZatcaCompanySettings::for($this->company)->merge(['csr' => null, 'private_key_encrypted' => null]);
        } catch (\RuntimeException $e) {
            $this->lastError = $e->getMessage();
        }

        $this->company->refresh();
    }

    public function issueComplianceCsid(): void
    {
        $onboarding = app(ZatcaOnboarding::class);
        $this->resetMessages();
        $this->otp = preg_replace('/\D+/', '', $this->toLatinDigits($this->otp)) ?? '';
        $this->validate(['otp' => ['required', 'digits:6']], [
            'otp.digits' => __('The verification code is 6 digits.'),
        ]);

        try {
            $onboarding->issueComplianceCsid($this->company, $this->otp);
            $this->otp = '';
            $this->company->refresh();
            $this->lastSuccess = __('ZATCA accepted the code. Next: the automatic compliance checks.');
        } catch (\Throwable $e) {
            $message = str_contains(strtolower($e->getMessage()), 'otp')
                ? __('The verification code is wrong or expired. Create a new code in the Fatoora portal and try again.')
                : __('ZATCA did not accept the request.');
            $this->fail($e, $message);
        }
    }

    /**
     * @return array{status: string, errors: list<string>, warnings: list<string>}
     */
    public function runCheck(string $key): array
    {
        $onboarding = app(ZatcaOnboarding::class);
        $this->resetMessages();

        try {
            $result = $onboarding->runComplianceCheck($this->company, $key);
        } catch (\Throwable $e) {
            $result = ['status' => 'failed', 'errors' => [$e->getMessage()], 'warnings' => []];
        }

        $this->company->refresh();

        return $result;
    }

    public function resetChecks(): void
    {
        $this->resetMessages();
        ZatcaCompanySettings::for($this->company)->merge(['compliance_checks' => []]);
        $this->company->refresh();
    }

    public function activate(): void
    {
        $onboarding = app(ZatcaOnboarding::class);
        $this->resetMessages();

        if (! $onboarding->checksPassed($this->company)) {
            $this->lastError = __('All compliance checks must pass before activation.');

            return;
        }

        try {
            $onboarding->issueProductionCsid($this->company);
            $this->company->refresh();
            $this->enabled = true;
            $this->lastSuccess = __('Connected to ZATCA successfully.');
        } catch (\Throwable $e) {
            $this->fail($e, __('Activation failed.'));
        }
    }

    public function updatedEnabled(bool $value): void
    {
        ZatcaCompanySettings::for($this->company)->merge(['enabled' => $value]);
        $this->company->refresh();
    }

    public function startOver(?string $environment = null): void
    {
        $onboarding = app(ZatcaOnboarding::class);
        $this->resetMessages();

        try {
            $onboarding->disconnect($this->company);
            if (in_array($environment, ['simulation', 'production'], true)) {
                ZatcaCompanySettings::for($this->company->refresh())->merge(['environment' => $environment]);
            }
        } catch (\RuntimeException $e) {
            $this->lastError = $e->getMessage();
        }

        $this->company->refresh();
        $this->fillFromCompany();
    }

    public function retireProductionDevice(): void
    {
        $this->resetMessages();

        try {
            app(ZatcaOnboarding::class)->retireProductionDevice(
                $this->company,
                auth()->user(),
                $this->retire_vat_confirmation,
                $this->retire_reason,
                $this->retire_password,
                $this->retire_two_factor_code !== '' ? $this->retire_two_factor_code : null,
            );
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\RuntimeException $e) {
            $this->lastError = $e->getMessage();

            return;
        } finally {
            $this->retire_vat_confirmation = '';
            $this->retire_password = '';
            $this->retire_two_factor_code = '';
        }

        $this->retire_reason = '';
        $this->company->refresh();
        $this->fillFromCompany();
        $this->lastSuccess = __('The Production device was retired and kept on record. You can now onboard a new device.');
    }

    public function saveManualCredentials(): void
    {
        $this->resetMessages();
        $this->validate([
            'manual_csid' => ['required', 'string'],
            'manual_secret' => ['required', 'string'],
            'manual_certificate' => ['required', 'string'],
            'manual_private_key' => ['required', 'string'],
        ]);

        $certificate = str_contains($this->manual_certificate, 'BEGIN CERTIFICATE')
            ? $this->manual_certificate
            : ZatcaCompanySettings::certificatePemFromToken(base64_encode(trim($this->manual_certificate)));

        try {
            ZatcaCompanySettings::for($this->company)->merge([
                'csid' => trim($this->manual_csid),
                'secret' => trim($this->manual_secret),
                'certificate' => $certificate,
                'private_key' => $this->manual_private_key,
                'enabled' => true,
                'manual_credentials' => true,
                'profile_confirmed' => true,
                'connected_at' => now()->toIso8601String(),
            ]);
        } catch (\RuntimeException $e) {
            $this->reset('manual_csid', 'manual_secret', 'manual_certificate', 'manual_private_key');
            $this->lastError = $e->getMessage();

            return;
        }

        $this->reset('manual_csid', 'manual_secret', 'manual_certificate', 'manual_private_key', 'showAdvanced');
        $this->company->refresh();
        $this->enabled = true;
        $this->lastSuccess = ZatcaCompanySettings::for($this->company)->requiresFreshOnboarding()
            ? __('CSID credentials saved. This restored organization still cannot send invoices to ZATCA until it completes onboarding of a new device.')
            : __('CSID credentials saved.');
    }

    private function fail(\Throwable $e, string $message): void
    {
        report($e);
        $this->lastError = $message;
        $this->lastErrorDetails = $e->getMessage();
    }

    private function resetMessages(): void
    {
        $this->lastError = null;
        $this->lastErrorDetails = null;
        $this->lastSuccess = null;
        $this->resetErrorBag();
    }

    private function toLatinDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    public function with(): array
    {
        $onboarding = app(ZatcaOnboarding::class);
        $settings = ZatcaCompanySettings::for($this->company);
        $step = $onboarding->currentStep($this->company);
        $keys = $onboarding->sampleKeys($this->company);
        $checks = $settings->complianceChecks();
        $passed = count(array_filter($keys, fn ($k) => ($checks[$k]['status'] ?? null) === 'passed'));

        $percent = match ($step) {
            1 => 0,
            2 => 20,
            3 => 40,
            4 => 60 + (int) round(($keys === [] ? 0 : $passed / count($keys)) * 20),
            5 => 85,
            default => 100,
        };

        $sampleQr = null;
        if ($step === ZatcaOnboarding::STEP_DONE && $settings->isReadyForLocalQr()) {
            $sampleQr = app(QrImageEncoder::class)->dataUri(app(TlvQrEncoder::class)->encode([
                'seller_name' => $settings->sellerName(),
                'vat_number' => (string) $settings->vatNumber(),
                'timestamp' => now()->timezone($this->company->timezone ?: 'Asia/Riyadh')->format('Y-m-d\TH:i:s'),
                'invoice_total' => '115.00',
                'vat_total' => '15.00',
            ]), 5);
        }

        return [
            'settings' => $settings,
            'step' => $step,
            'percent' => $percent,
            'sampleKeys' => $keys,
            'checks' => $checks,
            'portalUrl' => (string) config('zatca.environments.'.$settings->environment()->value.'.portal_url', 'https://fatoora.zatca.gov.sa/'),
            'isProduction' => $settings->environment() === ZatcaEnvironment::Production,
            'sampleQr' => $sampleQr,
            'steps' => [
                1 => ['icon' => 'building-office-2', 'title' => __('Company data')],
                2 => ['icon' => 'cpu-chip', 'title' => __('Prepare device')],
                3 => ['icon' => 'key', 'title' => __('Verification code')],
                4 => ['icon' => 'clipboard-document-check', 'title' => __('Compliance checks')],
                5 => ['icon' => 'bolt', 'title' => __('Activation')],
                6 => ['icon' => 'check-badge', 'title' => __('Connected')],
            ],
            'sampleLabels' => [
                'standard_invoice' => __('Standard tax invoice (B2B)'),
                'standard_credit' => __('Standard credit note (B2B)'),
                'standard_debit' => __('Standard debit note (B2B)'),
                'simplified_invoice' => __('Simplified tax invoice (B2C)'),
                'simplified_credit' => __('Simplified credit note (B2C)'),
                'simplified_debit' => __('Simplified debit note (B2C)'),
            ],
        ];
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout
        :heading="__('ZATCA e-invoicing')"
        :subheading="__('Connect your company to the ZATCA Fatoora platform in a few guided steps. Every invoice is then signed, sent to ZATCA and printed with its QR code automatically.')"
        contentClass="max-w-4xl"
    >
        <div class="space-y-6" data-test="zatca-settings">
            <flux:callout icon="scale" data-test="zatca-regulatory-link">
                <flux:callout.text>
                    {{ __('Connecting to Fatoora does not decide which e-invoicing phase applies to you. Record the phase from your official ZATCA notification separately.') }}
                    <flux:link href="{{ route('zatca.regulatory', $company) }}">{{ __('ZATCA regulatory phase') }}</flux:link>
                </flux:callout.text>
            </flux:callout>

            @if (\App\Services\Zatca\ZatcaCompanySettings::for($company)->requiresFreshOnboarding())
                <flux:callout variant="warning" icon="exclamation-triangle" data-test="zatca-restored-onboarding">
                    <flux:callout.heading>{{ __('This organization was restored from a backup') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Its ZATCA credentials and device were not restored. No tax invoice is sent to ZATCA, and none can be delivered as compliant, until you onboard a new device here and ZATCA issues its production certificate. Documents restored mid-submission belong to the original organization and must be reconciled there.') }}
                    </flux:callout.text>
                </flux:callout>
            @endif

            {{-- Progress header --}}
            <div class="rounded-2xl border border-border bg-gradient-to-br from-emerald-50 to-white p-5 dark:from-emerald-950/30 dark:to-zinc-900" data-test="zatca-progress">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="flex size-11 items-center justify-center rounded-xl bg-emerald-600 text-white shadow-sm">
                            <flux:icon.qr-code class="size-6" />
                        </div>
                        <div>
                            <p class="text-base font-semibold text-foreground">{{ __('Connection to ZATCA (Fatoora)') }}</p>
                            <p class="text-sm text-muted-foreground">
                                @if ($step === 6)
                                    {{ __('Connected — invoices are sent automatically') }}
                                @else
                                    {{ __('Step :current of :total', ['current' => $step, 'total' => 5]) }} — {{ $steps[$step]['title'] }}
                                @endif
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <flux:badge size="sm" :color="$isProduction ? 'emerald' : 'amber'">
                            {{ $isProduction ? __('Production environment') : __('Simulation environment (test)') }}
                        </flux:badge>
                        <span class="text-2xl font-bold tabular-nums text-emerald-700 dark:text-emerald-400" data-test="zatca-percent">{{ $percent }}%</span>
                    </div>
                </div>

                <div class="mt-4 h-2.5 w-full overflow-hidden rounded-full bg-emerald-100 dark:bg-emerald-900/40">
                    <div class="h-full rounded-full bg-emerald-600 transition-all duration-700 ease-out" style="width: {{ $percent }}%"></div>
                </div>

                <ol class="mt-5 grid grid-cols-3 gap-y-4 sm:grid-cols-6">
                    @foreach ($steps as $number => $info)
                        @php($state = $number < $step ? 'done' : ($number === $step ? 'current' : 'todo'))
                        <li class="flex flex-col items-center gap-1.5 text-center">
                            <span @class([
                                'flex size-9 items-center justify-center rounded-full border-2 transition',
                                'border-emerald-600 bg-emerald-600 text-white' => $state === 'done' || ($state === 'current' && $number === 6),
                                'border-emerald-600 bg-white text-emerald-700 ring-4 ring-emerald-100 dark:bg-zinc-900 dark:ring-emerald-900/50' => $state === 'current' && $number !== 6,
                                'border-zinc-200 bg-white text-zinc-400 dark:border-zinc-700 dark:bg-zinc-900' => $state === 'todo',
                            ])>
                                @if ($state === 'done')
                                    <flux:icon.check class="size-4" />
                                @else
                                    <flux:icon :name="$info['icon']" class="size-4" />
                                @endif
                            </span>
                            <span @class([
                                'text-xs font-medium',
                                'text-foreground' => $state !== 'todo',
                                'text-muted-foreground' => $state === 'todo',
                            ])>{{ $info['title'] }}</span>
                        </li>
                    @endforeach
                </ol>
            </div>

            @if ($lastSuccess)
                <flux:callout variant="success" icon="check-circle">{{ $lastSuccess }}</flux:callout>
            @endif
            @if ($lastError)
                <flux:callout variant="danger" icon="exclamation-triangle" data-test="zatca-error">
                    <p class="font-medium">{{ $lastError }}</p>
                    @if ($lastErrorDetails)
                        <details class="mt-2 text-xs">
                            <summary class="cursor-pointer">{{ __('Technical details') }}</summary>
                            <pre class="mt-1 whitespace-pre-wrap break-all" dir="ltr">{{ \Illuminate\Support\Str::limit($lastErrorDetails, 1500) }}</pre>
                        </details>
                    @endif
                </flux:callout>
            @endif

            {{-- STEP 1: Company data --}}
            @if ($step === 1)
                <div class="rounded-2xl border border-border p-6 space-y-5" data-test="zatca-step-profile">
                    <div>
                        <flux:heading size="lg">{{ __('1. Check your company data') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('ZATCA checks these details on every invoice. They must match your VAT registration exactly.') }}</flux:text>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="seller_name" :label="__('Seller name (as registered with ZATCA)')" class="sm:col-span-2" />
                        <flux:input wire:model="tax_number" :label="__('VAT number')" placeholder="3XXXXXXXXXXXXX3" dir="ltr" inputmode="numeric" :description="__('15 digits, starts and ends with 3')" />
                        <flux:input wire:model="crn" :label="__('Commercial registration (CRN)')" placeholder="1010XXXXXX" dir="ltr" inputmode="numeric" :description="__('10 digits')" />
                    </div>

                    <div>
                        <p class="mb-3 text-sm font-semibold text-foreground">{{ __('National address') }}</p>
                        <div class="grid gap-4 sm:grid-cols-3">
                            <flux:input wire:model="address_street_name" :label="__('Street')" class="sm:col-span-2" />
                            <flux:input wire:model="address_building_number" :label="__('Building number')" dir="ltr" inputmode="numeric" :description="__('4 digits')" />
                            <flux:input wire:model="address_district" :label="__('District')" />
                            <flux:input wire:model="address_city" :label="__('City')" />
                            <flux:input wire:model="address_postal_code" :label="__('Postal code')" dir="ltr" inputmode="numeric" :description="__('5 digits')" />
                        </div>
                    </div>

                    <div>
                        <p class="mb-3 text-sm font-semibold text-foreground">{{ __('Which invoices do you issue?') }}</p>
                        <div class="grid gap-3 sm:grid-cols-3">
                            @foreach ([
                                '1100' => [__('Both'), __('Companies and individuals — recommended')],
                                '1000' => [__('Companies only (B2B)'), __('Standard tax invoices, cleared by ZATCA')],
                                '0100' => [__('Individuals only (B2C)'), __('Simplified invoices, reported to ZATCA')],
                            ] as $value => [$title, $hint])
                                <label @class([
                                    'cursor-pointer rounded-xl border-2 p-4 transition',
                                    'border-emerald-600 bg-emerald-50 dark:bg-emerald-950/30' => $invoice_types === (string) $value,
                                    'border-border hover:border-zinc-300' => $invoice_types !== (string) $value,
                                ])>
                                    <input type="radio" wire:model.live="invoice_types" value="{{ $value }}" class="sr-only">
                                    <p class="text-sm font-semibold text-foreground">{{ $title }}</p>
                                    <p class="mt-1 text-xs text-muted-foreground">{{ $hint }}</p>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <flux:input wire:model="branch_name" :label="__('Branch name (optional)')" :placeholder="__('Main Branch')" />

                    <div class="flex justify-end">
                        <flux:button variant="primary" wire:click="saveProfile" data-test="zatca-save-profile">{{ __('Save and continue') }}</flux:button>
                    </div>
                </div>
            @endif

            {{-- STEP 2: Environment + device --}}
            @if ($step === 2)
                <div class="rounded-2xl border border-border p-6 space-y-5" data-test="zatca-step-device">
                    <div>
                        <flux:heading size="lg">{{ __('2. Choose the environment and prepare the device') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('MEZAN creates a secure e-invoicing device (encryption key + certificate request) for your company. Nothing is sent to ZATCA yet.') }}</flux:text>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ([
                            'simulation' => ['beaker', __('Simulation (test)'), __('Try the full connection without affecting your real tax records. Uses the simulation portal inside Fatoora.')],
                            'production' => ['shield-check', __('Production (live)'), __('Real connection. Every invoice you issue is sent to ZATCA officially.')],
                        ] as $value => [$icon, $title, $hint])
                            <label @class([
                                'flex cursor-pointer gap-3 rounded-xl border-2 p-4 transition',
                                'border-emerald-600 bg-emerald-50 dark:bg-emerald-950/30' => $environment === $value,
                                'border-border hover:border-zinc-300' => $environment !== $value,
                            ])>
                                <input type="radio" wire:model.live="environment" value="{{ $value }}" class="sr-only">
                                <flux:icon :name="$icon" class="size-6 shrink-0 text-emerald-700" />
                                <span>
                                    <span class="block text-sm font-semibold text-foreground">{{ $title }}</span>
                                    <span class="mt-1 block text-xs text-muted-foreground">{{ $hint }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <flux:button variant="ghost" wire:click="editProfile">{{ __('Back') }}</flux:button>
                        <flux:button variant="primary" icon="cpu-chip" wire:click="createDevice" wire:loading.attr="disabled" data-test="zatca-generate-csr">
                            <span wire:loading.remove wire:target="createDevice">{{ __('Prepare the device') }}</span>
                            <span wire:loading wire:target="createDevice">{{ __('Preparing…') }}</span>
                        </flux:button>
                    </div>
                </div>
            @endif

            {{-- STEP 3: OTP --}}
            @if ($step === 3)
                <div class="rounded-2xl border border-border p-6 space-y-5" data-test="zatca-step-otp">
                    <div>
                        <flux:heading size="lg">{{ __('3. Get the verification code (OTP) from the Fatoora portal') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('Keep this page open and follow these steps in a new tab:') }}</flux:text>
                    </div>

                    <ol class="space-y-3">
                        @foreach (array_filter([
                            __('Open the Fatoora portal and sign in with your ZATCA (ERAD) account.'),
                            $isProduction ? null : __('On the portal home page, choose "Simulation Portal" (test environment).'),
                            __('Choose "Onboard New Solution Unit/Device".'),
                            __('Set the number of codes to 1, then click "Generate OTP Code".'),
                            __('Copy the 6-digit code and paste it below. The code is valid for one hour only.'),
                        ]) as $i => $instruction)
                            <li class="flex items-start gap-3">
                                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-xs font-bold text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300">{{ $loop->iteration }}</span>
                                <span class="text-sm text-foreground">{{ $instruction }}</span>
                            </li>
                        @endforeach
                    </ol>

                    <flux:button :href="$portalUrl" target="_blank" icon="arrow-top-right-on-square" variant="filled">{{ __('Open the Fatoora portal') }}</flux:button>

                    <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50">
                        <form wire:submit="issueComplianceCsid" class="flex flex-wrap items-end gap-3">
                            <div class="w-full max-w-xs">
                                <flux:input wire:model="otp" :label="__('Verification code (OTP)')" placeholder="123456" maxlength="6" dir="ltr" inputmode="numeric" autocomplete="one-time-code" class="text-center font-mono text-lg tracking-[0.5em]" data-test="zatca-otp" />
                            </div>
                            <flux:button type="submit" variant="primary" icon="key" wire:loading.attr="disabled" data-test="zatca-request-csid">
                                <span wire:loading.remove wire:target="issueComplianceCsid">{{ __('Verify and continue') }}</span>
                                <span wire:loading wire:target="issueComplianceCsid">{{ __('Contacting ZATCA…') }}</span>
                            </flux:button>
                        </form>
                    </div>

                    <div class="flex justify-start">
                        <flux:button variant="ghost" size="sm" wire:click="backToDevice">{{ __('Change the environment') }}</flux:button>
                    </div>
                </div>
            @endif

            {{-- STEP 4: Compliance checks --}}
            @if ($step === 4)
                <div
                    class="rounded-2xl border border-border p-6 space-y-5"
                    data-test="zatca-step-checks"
                    x-data="{
                        keys: @js($sampleKeys),
                        results: @js(collect($checks)->only($sampleKeys)->all()),
                        running: false,
                        current: null,
                        get done() { return this.keys.filter(k => this.results[k]).length },
                        get allPassed() { return this.keys.every(k => this.results[k]?.status === 'passed') },
                        get anyFailed() { return this.keys.some(k => this.results[k]?.status === 'failed') },
                        async run() {
                            this.running = true;
                            this.results = {};
                            for (const key of this.keys) {
                                this.current = key;
                                this.results[key] = await $wire.runCheck(key);
                            }
                            this.current = null;
                            this.running = false;
                            if (this.allPassed) { await $wire.activate(); }
                        },
                    }"
                >
                    <div>
                        <flux:heading size="lg">{{ __('4. Automatic compliance checks') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('ZATCA requires sample documents to be signed and validated before the device is activated. MEZAN creates and sends them for you — no real invoices are recorded.') }}</flux:text>
                    </div>

                    <div>
                        <div class="mb-1 flex justify-between text-xs text-muted-foreground">
                            <span>{{ __('Progress') }}</span>
                            <span class="tabular-nums" x-text="done + ' / ' + keys.length"></span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                            <div class="h-full rounded-full bg-emerald-600 transition-all duration-500" :style="'width:' + (keys.length ? done / keys.length * 100 : 0) + '%'"></div>
                        </div>
                    </div>

                    <ul class="divide-y divide-border rounded-xl border border-border">
                        @foreach ($sampleKeys as $key)
                            <li class="p-3">
                                <div class="flex items-center justify-between gap-3">
                                    <span class="text-sm text-foreground">{{ $sampleLabels[$key] ?? $key }}</span>
                                    <span class="flex items-center gap-1.5 text-xs font-medium">
                                        <template x-if="current === '{{ $key }}'">
                                            <span class="flex items-center gap-1.5 text-sky-600"><flux:icon.arrow-path class="size-4 animate-spin" /> {{ __('Checking…') }}</span>
                                        </template>
                                        <template x-if="current !== '{{ $key }}' && results['{{ $key }}']?.status === 'passed'">
                                            <span class="flex items-center gap-1.5 text-emerald-600"><flux:icon.check-circle class="size-4" /> {{ __('Passed') }}</span>
                                        </template>
                                        <template x-if="current !== '{{ $key }}' && results['{{ $key }}']?.status === 'failed'">
                                            <span class="flex items-center gap-1.5 text-red-600"><flux:icon.x-circle class="size-4" /> {{ __('Failed') }}</span>
                                        </template>
                                        <template x-if="current !== '{{ $key }}' && ! results['{{ $key }}']">
                                            <span class="text-muted-foreground">{{ __('Waiting') }}</span>
                                        </template>
                                    </span>
                                </div>
                                <template x-if="results['{{ $key }}']?.errors?.length">
                                    <ul class="mt-2 space-y-1 rounded-lg bg-red-50 p-2 text-xs text-red-700 dark:bg-red-950/30 dark:text-red-300" dir="ltr">
                                        <template x-for="message in results['{{ $key }}'].errors"><li x-text="message"></li></template>
                                    </ul>
                                </template>
                            </li>
                        @endforeach
                    </ul>

                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <flux:button variant="primary" icon="play" x-on:click="run()" x-bind:disabled="running" data-test="zatca-run-checks">
                            <span x-show="! running && ! anyFailed">{{ __('Start the checks') }}</span>
                            <span x-show="! running && anyFailed" x-cloak>{{ __('Run the checks again') }}</span>
                            <span x-show="running" x-cloak>{{ __('Checking with ZATCA…') }}</span>
                        </flux:button>
                    </div>
                </div>
            @endif

            {{-- STEP 5: Activation --}}
            @if ($step === 5)
                <div class="rounded-2xl border border-border p-6 space-y-5" data-test="zatca-step-activate">
                    <div>
                        <flux:heading size="lg">{{ __('5. Activate the connection') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('All checks passed. One last step: get the final certificate from ZATCA so MEZAN can send your real invoices.') }}</flux:text>
                    </div>
                    <div class="flex justify-end">
                        <flux:button variant="primary" icon="bolt" wire:click="activate" wire:loading.attr="disabled" data-test="zatca-request-production-csid">
                            <span wire:loading.remove wire:target="activate">{{ __('Activate now') }}</span>
                            <span wire:loading wire:target="activate">{{ __('Activating…') }}</span>
                        </flux:button>
                    </div>
                </div>
            @endif

            {{-- STEP 6: Connected --}}
            @if ($step === 6)
                <div class="rounded-2xl border-2 border-emerald-600 p-6" data-test="zatca-csid-ready">
                    <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                        <div class="flex-1 space-y-4">
                            <div class="flex items-center gap-3">
                                <flux:icon.check-badge class="size-10 text-emerald-600" />
                                <div>
                                    <p class="text-lg font-bold text-foreground">{{ __('Linked to ZATCA') }}</p>
                                    <p class="text-sm text-muted-foreground">{{ __('Your invoices are now signed, sent to ZATCA and printed with the QR code automatically.') }}</p>
                                </div>
                            </div>

                            <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/50">
                                    <dt class="text-xs text-muted-foreground">{{ __('Environment') }}</dt>
                                    <dd class="font-medium text-foreground">{{ $isProduction ? __('Production (live)') : __('Simulation (test)') }}</dd>
                                </div>
                                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/50">
                                    <dt class="text-xs text-muted-foreground">{{ __('VAT number') }}</dt>
                                    <dd class="font-medium text-foreground" dir="ltr">{{ $settings->vatNumber() }}</dd>
                                </div>
                                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/50">
                                    <dt class="text-xs text-muted-foreground">{{ __('Connected on') }}</dt>
                                    <dd class="font-medium text-foreground">{{ data_get($settings->all(), 'connected_at') ? \Illuminate\Support\Carbon::parse(data_get($settings->all(), 'connected_at'))->translatedFormat('j F Y') : '—' }}</dd>
                                </div>
                                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/50">
                                    <dt class="text-xs text-muted-foreground">{{ __('Invoices sent so far') }}</dt>
                                    <dd class="font-medium text-foreground tabular-nums">{{ $settings->acceptedIcv() }}</dd>
                                </div>
                            </dl>

                            <ul class="space-y-2 text-sm text-foreground">
                                <li class="flex gap-2"><flux:icon.check class="size-5 shrink-0 text-emerald-600" /> {{ __('Individual (B2C) invoices are reported to ZATCA within seconds of posting.') }}</li>
                                <li class="flex gap-2"><flux:icon.check class="size-5 shrink-0 text-emerald-600" /> {{ __('Company (B2B) invoices are cleared by ZATCA before they are delivered to the customer.') }}</li>
                                <li class="flex gap-2"><flux:icon.check class="size-5 shrink-0 text-emerald-600" /> {{ __('The ZATCA QR code appears on every printed and PDF invoice.') }}</li>
                            </ul>
                        </div>

                        @if ($sampleQr)
                            <div class="flex flex-col items-center gap-2 rounded-xl border border-border bg-white p-4">
                                <img src="{{ $sampleQr }}" alt="{{ __('Sample ZATCA QR code') }}" class="size-36" />
                                <span class="text-xs text-zinc-500">{{ __('QR code sample on the invoice') }}</span>
                            </div>
                        @endif
                    </div>

                    <div class="mt-6 flex flex-wrap items-center gap-3 border-t border-border pt-4">
                        <flux:switch wire:model.live="enabled" :label="__('Send invoices to ZATCA automatically')" />
                        <div class="ms-auto flex flex-wrap gap-2">
                            @unless ($isProduction)
                                <flux:button variant="primary" size="sm" icon="shield-check" wire:click="startOver('production')" wire:confirm="{{ __('Move to the production environment? You will need a new code from the Fatoora portal.') }}" data-test="zatca-go-live">{{ __('Go live (production)') }}</flux:button>
                            @endunless
                            @unless ($settings->hasProtectedIdentity())
                                <flux:button variant="ghost" size="sm" icon="arrow-path" wire:click="startOver" wire:confirm="{{ __('Disconnect and onboard a new device? Invoices stop being sent until the new connection is complete.') }}">{{ __('Reconnect') }}</flux:button>
                            @endunless
                        </div>
                    </div>
                </div>

                @unless ($isProduction)
                    <flux:callout variant="warning" icon="beaker">
                        <p class="font-medium">{{ __('You are connected to the simulation (test) environment.') }}</p>
                        <p class="mt-1">{{ __('Invoices are not legally reported yet. When you are ready, click "Go live" and repeat the steps with a production code.') }}</p>
                    </flux:callout>
                @endunless
            @endif

            @if ($settings->hasProtectedIdentity())
                <details class="rounded-2xl border border-border p-4 text-sm" data-test="zatca-retire-device">
                    <summary class="cursor-pointer font-medium text-red-700 dark:text-red-400">{{ __('Retire the Production device') }}</summary>
                    <div class="mt-3 space-y-3">
                        <flux:text>{{ __('Only an owner can do this, and only when no document is still being sent to ZATCA or waiting for attention. The current device and credentials are kept on record, invoices stop being sent, and you must onboard a new device.') }}</flux:text>
                        <flux:input wire:model="retire_vat_confirmation" :label="__('Type the VAT number to confirm')" autocomplete="off" />
                        <flux:textarea wire:model="retire_reason" :label="__('Reason')" rows="2" />
                        <flux:input wire:model="retire_password" type="password" :label="__('Current password')" autocomplete="current-password" />
                        @if (auth()->user()?->hasEnabledTwoFactorAuthentication())
                            <flux:input wire:model="retire_two_factor_code" :label="__('Two-factor code')" inputmode="numeric" autocomplete="one-time-code" />
                        @endif
                        <flux:button variant="danger" size="sm" wire:click="retireProductionDevice">{{ __('Retire the Production device') }}</flux:button>
                    </div>
                </details>
            @endif

            {{-- Help --}}
            @if ($step < 6)
                <div class="rounded-2xl bg-zinc-50 p-5 text-sm dark:bg-zinc-800/50">
                    <p class="flex items-center gap-2 font-semibold text-foreground"><flux:icon.light-bulb class="size-5 text-amber-500" /> {{ __('Good to know') }}</p>
                    <ul class="mt-2 list-disc space-y-1 ps-6 text-muted-foreground">
                        <li>{{ __('Until the connection is complete, MEZAN still prints a basic ZATCA QR code on simplified invoices.') }}</li>
                        <li>{{ __('Start with the simulation environment to try everything safely, then go live.') }}</li>
                        <li>{{ __('Each branch or point of sale can be onboarded as its own device.') }}</li>
                    </ul>
                </div>
            @endif

            {{-- Advanced: manual credentials --}}
            <div class="rounded-2xl border border-dashed border-border p-4">
                <button type="button" wire:click="$toggle('showAdvanced')" class="flex w-full items-center justify-between text-sm font-medium text-muted-foreground">
                    <span>{{ __('Advanced: I already have a certificate from another system') }}</span>
                    <flux:icon :name="$showAdvanced ? 'chevron-up' : 'chevron-down'" class="size-4" />
                </button>
                @if ($showAdvanced)
                    <div class="mt-4 space-y-4">
                        <flux:text class="text-sm">{{ __('If the certificate was issued outside MEZAN, paste it here. You need the security token, the secret, the certificate, and the private key.') }}</flux:text>
                        <flux:textarea wire:model="manual_csid" :label="__('CSID / binary security token')" rows="3" dir="ltr" />
                        <flux:input wire:model="manual_secret" type="password" :label="__('Secret')" viewable dir="ltr" />
                        <flux:textarea wire:model="manual_certificate" :label="__('Certificate PEM (required for XAdES)')" rows="4" dir="ltr" />
                        <flux:textarea wire:model="manual_private_key" :label="__('Private key PEM (required for XAdES)')" rows="4" dir="ltr" />
                        <flux:button wire:click="saveManualCredentials" variant="primary">{{ __('Save credentials') }}</flux:button>
                    </div>
                @endif
            </div>
        </div>
    </x-pages::settings.layout>
</section>
