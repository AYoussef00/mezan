<?php

namespace App\Services\Zatca;

use App\Models\Company;
use RuntimeException;
use Throwable;

/**
 * Drives the Fatoora device onboarding: CSR → compliance CSID (OTP) →
 * sample compliance checks → production CSID.
 */
final class ZatcaOnboarding
{
    public const STEP_PROFILE = 1;

    public const STEP_DEVICE = 2;

    public const STEP_OTP = 3;

    public const STEP_CHECKS = 4;

    public const STEP_ACTIVATE = 5;

    public const STEP_DONE = 6;

    public function __construct(
        private readonly CsrGenerator $csr,
        private readonly FatooraClientFactory $clients,
        private readonly ComplianceSampleBuilder $samples,
        private readonly ZatcaInvoiceStamper $stamper,
    ) {}

    /**
     * Company fields ZATCA validates on every invoice, keyed by field with a readable problem.
     *
     * @return array<string, string>
     */
    public function profileIssues(Company $company): array
    {
        $settings = ZatcaCompanySettings::for($company);
        $issues = [];

        $vat = (string) $settings->vatNumber();
        if (! preg_match('/^3\d{13}3$/', $vat)) {
            $issues['tax_number'] = __('The VAT number must be 15 digits, starting and ending with 3.');
        }
        if (trim($settings->sellerName()) === '') {
            $issues['seller_name'] = __('Enter the seller name as registered with ZATCA.');
        }
        if (! preg_match('/^\d{10}$/', (string) preg_replace('/\D+/', '', (string) $settings->crn()))) {
            $issues['crn'] = __('The commercial registration number must be 10 digits.');
        }
        if (blank($company->address_street_name ?: $company->address_line1)) {
            $issues['address_street_name'] = __('Enter the street name.');
        }
        if (! preg_match('/^\d{4}$/', (string) $company->address_building_number)) {
            $issues['address_building_number'] = __('The building number must be 4 digits.');
        }
        if (blank($company->address_district)) {
            $issues['address_district'] = __('Enter the district.');
        }
        if (blank($company->address_city)) {
            $issues['address_city'] = __('Enter the city.');
        }
        if (! preg_match('/^\d{5}$/', (string) $company->address_postal_code)) {
            $issues['address_postal_code'] = __('The postal code must be 5 digits.');
        }

        return $issues;
    }

    public function currentStep(Company $company): int
    {
        $settings = ZatcaCompanySettings::for($company);
        $data = $settings->all();

        if ($settings->hasProductionCredentials() && ! $settings->requiresFreshOnboarding()
            && filled(data_get($data, 'production_request_id') ?: data_get($data, 'manual_credentials'))) {
            return self::STEP_DONE;
        }
        if (! data_get($data, 'profile_confirmed') || $this->profileIssues($company) !== []) {
            return self::STEP_PROFILE;
        }
        if (! filled($settings->csrPem()) || ! filled($settings->privateKeyPem())) {
            return self::STEP_DEVICE;
        }
        if (! $settings->hasComplianceCredentials()) {
            return self::STEP_OTP;
        }
        if (! $this->checksPassed($company)) {
            return self::STEP_CHECKS;
        }

        return self::STEP_ACTIVATE;
    }

    public function checksPassed(Company $company): bool
    {
        $settings = ZatcaCompanySettings::for($company);
        $results = $settings->complianceChecks();
        $keys = $this->samples->keysFor($settings);

        foreach ($keys as $key) {
            if (($results[$key]['status'] ?? null) !== 'passed') {
                return false;
            }
        }

        return $keys !== [];
    }

    /**
     * @return list<string>
     */
    public function sampleKeys(Company $company): array
    {
        return $this->samples->keysFor(ZatcaCompanySettings::for($company));
    }

    /**
     * Creates the device key and CSR and clears every later onboarding step.
     */
    public function createDevice(Company $company): void
    {
        $settings = ZatcaCompanySettings::for($company);
        $settings->merge(['egs_serial' => null]);
        $result = $this->csr->generate(ZatcaCompanySettings::for($company->refresh()));

        ZatcaCompanySettings::for($company->refresh())->merge([
            'private_key' => $result['private_key'],
            'csr' => $result['csr'],
            'egs_serial' => $result['egs_serial'],
            'compliance_csid' => null,
            'compliance_secret_encrypted' => null,
            'compliance_certificate' => null,
            'compliance_request_id' => null,
            'compliance_checks' => [],
            'csid' => null,
            'secret_encrypted' => null,
            'certificate' => null,
            'production_request_id' => null,
            'manual_credentials' => null,
        ]);
    }

    public function issueComplianceCsid(Company $company, string $otp): void
    {
        $settings = ZatcaCompanySettings::for($company);
        $csr = $settings->csrPem();
        if ($csr === null) {
            throw new RuntimeException(__('Create the device certificate request first.'));
        }

        // Older CSRs carried an operator metadata block ahead of the PEM.
        $csr = preg_replace('/-----BEGIN ZATCA METADATA-----.*?-----END ZATCA METADATA-----\n/s', '', $csr) ?? $csr;

        $result = $this->clients->make($settings->environment())
            ->requestComplianceCsid(base64_encode($csr), $otp);

        $token = (string) ($result['binarySecurityToken'] ?? '');
        $secret = (string) ($result['secret'] ?? '');
        if ($token === '' || $secret === '') {
            throw new RuntimeException(__('ZATCA did not return a certificate. Check the code and try again.'));
        }

        $settings->merge([
            'compliance_csid' => $token,
            'compliance_secret' => $secret,
            'compliance_certificate' => ZatcaCompanySettings::certificatePemFromToken($token),
            'compliance_request_id' => isset($result['request_id']) ? (string) $result['request_id'] : null,
            'compliance_checks' => [],
        ]);
    }

    /**
     * Signs and submits each required sample, storing a result per sample.
     *
     * @param  (callable(string, array{status: string, errors: array<int, mixed>, warnings: array<int, mixed>}): void)|null  $onResult
     * @return array<string, array{status: string, errors: array<int, mixed>, warnings: array<int, mixed>}>
     */
    public function runComplianceChecks(Company $company, ?callable $onResult = null): array
    {
        $results = [];
        foreach ($this->samples->keysFor(ZatcaCompanySettings::for($company)) as $key) {
            $results[$key] = $this->runComplianceCheck($company, $key);
            $onResult && $onResult($key, $results[$key]);
        }

        return $results;
    }

    /**
     * Signs one sample with the compliance certificate and submits it to ZATCA.
     *
     * @return array{status: string, errors: list<string>, warnings: list<string>}
     */
    public function runComplianceCheck(Company $company, string $key): array
    {
        $settings = ZatcaCompanySettings::for($company);
        $csid = $settings->complianceCsid();
        $secret = $settings->complianceSecret();
        $certificate = $settings->complianceCertificatePem();
        $privateKey = $settings->privateKeyPem();
        $keys = $this->samples->keysFor($settings);

        if (! $csid || ! $secret || ! $certificate || ! $privateKey) {
            throw new RuntimeException(__('Issue the compliance certificate before running the checks.'));
        }
        if (! in_array($key, $keys, true)) {
            throw new RuntimeException('Unknown ZATCA compliance sample: '.$key);
        }

        try {
            $sample = $this->samples->build($key, $company, $settings, array_search($key, $keys, true) + 1, InvoiceHashCalculator::BOOTSTRAP_PIH);
            $stamped = $this->stamper->stamp($sample['xml'], $privateKey, $certificate, [
                'seller_name' => $settings->sellerName(),
                'vat_number' => (string) $settings->vatNumber(),
                'timestamp' => $sample['timestamp'],
                'invoice_total' => $sample['total'],
                'vat_total' => $sample['vat'],
            ], $sample['simplified']);

            $response = $this->clients->make($settings->environment())
                ->checkComplianceInvoice($csid, $secret, $stamped['invoice_hash'], $sample['uuid'], base64_encode($stamped['xml']));
            $passed = $response['errors'] === []
                && ! in_array(strtoupper($response['status']), ['ERROR', 'NOT_PASS', 'NOT_REPORTED', 'NOT_CLEARED'], true);

            $result = [
                'status' => $passed ? 'passed' : 'failed',
                'errors' => $this->messages($response['errors']),
                'warnings' => $this->messages($response['warnings']),
            ];
        } catch (Throwable $e) {
            report($e);
            $result = ['status' => 'failed', 'errors' => [$e->getMessage()], 'warnings' => []];
        }

        $fresh = ZatcaCompanySettings::for($company->refresh());
        $fresh->merge(['compliance_checks' => array_merge($fresh->complianceChecks(), [$key => $result])]);

        return $result;
    }

    public function issueProductionCsid(Company $company): void
    {
        $settings = ZatcaCompanySettings::for($company);
        $csid = $settings->complianceCsid();
        $secret = $settings->complianceSecret();
        $requestId = (string) data_get($settings->all(), 'compliance_request_id', '');

        if (! $csid || ! $secret || $requestId === '') {
            throw new RuntimeException(__('Issue the compliance certificate before activating.'));
        }

        $restoredCopy = $settings->isRestoredCopy();
        if ($restoredCopy && ! $this->checksPassed($company)) {
            throw new RuntimeException(__('All compliance checks must pass before activation.'));
        }

        $result = $this->clients->make($settings->environment())->requestProductionCsid($csid, $secret, $requestId);
        $token = (string) ($result['binarySecurityToken'] ?? '');
        $productionSecret = (string) ($result['secret'] ?? '');
        if ($token === '' || $productionSecret === '') {
            throw new RuntimeException(__('ZATCA did not return the production certificate.'));
        }

        $settings->merge([
            'csid' => $token,
            'secret' => $productionSecret,
            'certificate' => ZatcaCompanySettings::certificatePemFromToken($token),
            'production_request_id' => isset($result['request_id']) ? (string) $result['request_id'] : 'issued',
            'enabled' => true,
            'connected_at' => now()->toIso8601String(),
        ]);

        if ($restoredCopy) {
            ZatcaCompanySettings::for($company->refresh())->markFreshOnboardingVerified();
        }
    }

    /**
     * Removes every certificate so the company can onboard a new device.
     */
    public function disconnect(Company $company): void
    {
        ZatcaCompanySettings::for($company)->merge([
            'enabled' => false,
            'csr' => null,
            'private_key_encrypted' => null,
            'egs_serial' => null,
            'compliance_csid' => null,
            'compliance_secret_encrypted' => null,
            'compliance_certificate' => null,
            'compliance_request_id' => null,
            'compliance_checks' => [],
            'csid' => null,
            'secret_encrypted' => null,
            'certificate' => null,
            'production_request_id' => null,
            'manual_credentials' => null,
            'connected_at' => null,
        ]);
    }

    /**
     * @param  array<int, mixed>  $messages
     * @return list<string>
     */
    private function messages(array $messages): array
    {
        return array_values(array_map(function ($message) {
            if (is_array($message)) {
                $code = $message['code'] ?? '';
                $text = $message['message'] ?? json_encode($message);

                return trim(($code !== '' ? "[{$code}] " : '').$text);
            }

            return (string) $message;
        }, $messages));
    }
}
