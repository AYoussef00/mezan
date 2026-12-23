<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaIntegrationStatus;
use App\Models\Company;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/**
 * Read/write ZATCA onboarding state under company.settings['zatca'].
 * Secrets (private key, CSID secret) are encrypted at rest with the APP_KEY.
 */
final class ZatcaCompanySettings
{
    private const REGULATORY_KEYS = [
        'regulatory_phase', 'phase_2_enforcement_date', 'phase_2_wave', 'phase_2_notification_date',
        'phase_2_notification_reference', 'voluntary_phase_2_enabled', 'voluntary_phase_2_effective_date',
        'phase_verification_source', 'evidence_effective_date',
    ];

    public const RESTORE_MARKER = 'restored_requires_onboarding';

    /**
     * Non-secret profile facts a backup or restored copy may carry. Anything
     * not listed (credentials, keys, certificates, device, onboarding state)
     * is dropped at both boundaries.
     */
    private const TRANSFERABLE_KEYS = [
        'enabled', 'environment', 'seller_name', 'crn', 'branch_name', 'business_category', 'invoice_types',
    ];

    public function __construct(private readonly Company $company) {}

    public static function for(Company $company): self
    {
        return new self($company);
    }

    public function enabled(): bool
    {
        return (bool) data_get($this->all(), 'enabled', false);
    }

    public function environment(): ZatcaEnvironment
    {
        $raw = (string) data_get($this->all(), 'environment', ZatcaEnvironment::Simulation->value);

        return ZatcaEnvironment::tryFrom($raw) ?? ZatcaEnvironment::Simulation;
    }

    public function sellerName(): string
    {
        $name = trim((string) data_get($this->all(), 'seller_name', ''));

        return $name !== '' ? $name : (string) ($this->company->legal_name ?: $this->company->name);
    }

    public function vatNumber(): ?string
    {
        $vat = preg_replace('/\D+/', '', (string) ($this->company->tax_number ?? '')) ?: null;

        return $vat;
    }

    public function crn(): ?string
    {
        $crn = trim((string) data_get($this->all(), 'crn', ''));

        if ($crn !== '') {
            return $crn;
        }

        $registration = trim((string) ($this->company->company_registration_number ?? ''));

        return $registration !== '' ? $registration : null;
    }

    /**
     * Invoice types the device is allowed to issue (CSR "title"): standard, simplified flags.
     * 1100 = both, 1000 = standard (B2B) only, 0100 = simplified (B2C) only.
     */
    public function invoiceTypes(): string
    {
        $types = (string) data_get($this->all(), 'invoice_types', '1100');

        return in_array($types, ['1100', '1000', '0100'], true) ? $types : '1100';
    }

    public function issuesStandard(): bool
    {
        return $this->invoiceTypes()[0] === '1';
    }

    public function issuesSimplified(): bool
    {
        return $this->invoiceTypes()[1] === '1';
    }

    public function branchName(): string
    {
        $branch = trim((string) data_get($this->all(), 'branch_name', ''));

        return $branch !== '' ? $branch : 'Main Branch';
    }

    public function businessCategory(): string
    {
        $category = trim((string) data_get($this->all(), 'business_category', ''));

        return $category !== '' ? $category : 'Trading';
    }

    public function registeredAddress(): string
    {
        return trim((string) ($this->company->address_city ?: $this->company->address_line1 ?: 'Riyadh'));
    }

    /**
     * Results of the onboarding sample-invoice checks, keyed by sample.
     *
     * @return array<string, array{status: string, errors?: array<int, mixed>, warnings?: array<int, mixed>}>
     */
    public function complianceChecks(): array
    {
        return (array) data_get($this->all(), 'compliance_checks', []);
    }

    public function complianceCertificatePem(): ?string
    {
        $cert = (string) data_get($this->all(), 'compliance_certificate', '');

        return $cert !== '' ? $cert : null;
    }

    /**
     * ZATCA returns base64(base64 DER); signing and QR need a PEM.
     */
    public static function certificatePemFromToken(string $binarySecurityToken): ?string
    {
        $body = base64_decode($binarySecurityToken, true);
        if (! is_string($body) || $body === '') {
            return null;
        }

        $body = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $body) ?? '';

        return $body !== '' ? "-----BEGIN CERTIFICATE-----\n".chunk_split($body, 64, "\n")."-----END CERTIFICATE-----\n" : null;
    }

    public function egSSerialNumber(): ?string
    {
        $serial = trim((string) data_get($this->all(), 'egs_serial', ''));

        return $serial !== '' ? $serial : null;
    }

    /**
     * The ICV/PIH chain belongs to one EGS device; a new device starts a new chain.
     */
    public function deviceKey(): string
    {
        return $this->egSSerialNumber() ?? 'manual';
    }

    /**
     * Highest ICV signed into the current device's chain.
     */
    public function acceptedIcv(): int
    {
        return app(ZatcaChainLedger::class)->peek($this->company, $this)['icv'];
    }

    public function nextIcv(): int
    {
        return $this->acceptedIcv() + 1;
    }

    public function previousInvoiceHash(): string
    {
        // Falls back to the official ZATCA bootstrap PIH for the first invoice.
        return app(ZatcaChainLedger::class)->peek($this->company, $this)['previous_hash'];
    }

    public function hasProductionCredentials(): bool
    {
        return filled(data_get($this->all(), 'csid'))
            && filled(data_get($this->all(), 'secret_encrypted'))
            && filled(data_get($this->all(), 'certificate'))
            && filled(data_get($this->all(), 'private_key_encrypted'));
    }

    public function hasComplianceCredentials(): bool
    {
        return filled(data_get($this->all(), 'compliance_csid'))
            && filled(data_get($this->all(), 'compliance_secret_encrypted'));
    }

    /**
     * How far the Fatoora connection has got. Technical state only: which
     * regulatory phase applies is answered by ZatcaRegulatoryProfile.
     */
    public function integrationStatus(): ZatcaIntegrationStatus
    {
        return match (true) {
            $this->requiresFreshOnboarding() => ZatcaIntegrationStatus::RequiresOnboarding,
            filled(data_get($this->all(), 'integration_suspended_at')) => ZatcaIntegrationStatus::Suspended,
            $this->hasProductionCredentials() => $this->environment() === ZatcaEnvironment::Production
                ? ZatcaIntegrationStatus::Production
                : ZatcaIntegrationStatus::Sandbox,
            $this->hasComplianceCredentials() => ZatcaIntegrationStatus::Compliance,
            default => ZatcaIntegrationStatus::NotStarted,
        };
    }

    public function privateKeyPem(): ?string
    {
        return $this->decrypt('private_key_encrypted');
    }

    public function certificatePem(): ?string
    {
        $cert = (string) data_get($this->all(), 'certificate', '');

        return $cert !== '' ? $cert : null;
    }

    public function csid(): ?string
    {
        $csid = (string) data_get($this->all(), 'csid', '');

        return $csid !== '' ? $csid : null;
    }

    public function secret(): ?string
    {
        return $this->decrypt('secret_encrypted');
    }

    public function complianceCsid(): ?string
    {
        $csid = (string) data_get($this->all(), 'compliance_csid', '');

        return $csid !== '' ? $csid : null;
    }

    public function complianceSecret(): ?string
    {
        return $this->decrypt('compliance_secret_encrypted');
    }

    public function csrPem(): ?string
    {
        $csr = (string) data_get($this->all(), 'csr', '');

        return $csr !== '' ? $csr : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return (array) data_get($this->company->settings ?? [], 'zatca', []);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function merge(array $state): void
    {
        foreach (array_keys($state) as $key) {
            if (in_array($key, self::REGULATORY_KEYS, true)) {
                throw new LogicException('The ZATCA regulatory phase is recorded through its own workflow, never in connection settings.');
            }

            if ($key === self::RESTORE_MARKER) {
                throw new LogicException('The restored-copy onboarding marker is only written by restore and by verified onboarding.');
            }
        }

        $original = (array) data_get($this->all(), self::RESTORE_MARKER.'.identity_fingerprints', []);
        if ($original !== [] && array_intersect(self::identityFingerprints($state), $original) !== []) {
            throw new RuntimeException(__('This organization was restored from a backup. It cannot reuse the original organization\'s ZATCA device or certificate; onboard a new device instead.'));
        }

        foreach (['private_key', 'secret', 'compliance_secret'] as $plainKey) {
            if (array_key_exists($plainKey, $state) && filled($state[$plainKey])) {
                $state[$plainKey.'_encrypted'] = Crypt::encryptString((string) $state[$plainKey]);
                unset($state[$plainKey]);
            }
        }

        $this->persist(fn (array $zatca): array => array_merge($zatca, $state));
    }

    /**
     * Whether this is a restored copy that has not yet completed its own
     * ZATCA onboarding. Until it has, nothing may be chained, signed or sent.
     *
     * New credentials alone never clear this: onboarding must have issued a
     * production CSID through ZATCA, in the environment now configured, for
     * exactly the credentials now stored, none of which may be the original
     * organization's.
     */
    public function isRestoredCopy(): bool
    {
        return is_array(data_get($this->all(), self::RESTORE_MARKER));
    }

    public function requiresFreshOnboarding(): bool
    {
        $marker = data_get($this->all(), self::RESTORE_MARKER);
        if (! is_array($marker)) {
            return false;
        }

        $verified = $marker['onboarded'] ?? null;
        if (! is_array($verified)) {
            return true;
        }

        if (! $this->hasProductionCredentials() || $this->privateKeyPem() === null || $this->secret() === null) {
            return true;
        }

        $current = self::identityFingerprints($this->all());
        if (array_intersect($current, (array) ($marker['identity_fingerprints'] ?? [])) !== []) {
            return true;
        }

        foreach (['csid', 'certificate', 'egs_serial'] as $part) {
            if (($current[$part] ?? null) === null || ($current[$part] ?? null) !== ($verified['identity'][$part] ?? null)) {
                return true;
            }
        }

        return ($verified['environment'] ?? null) !== $this->environment()->value;
    }

    /**
     * Record that a restored copy completed onboarding: ZATCA issued a
     * production CSID, in the configured environment, for a new device.
     */
    public function markFreshOnboardingVerified(): void
    {
        if (! $this->isRestoredCopy()) {
            return;
        }

        $current = self::identityFingerprints($this->all());
        $original = (array) data_get($this->all(), self::RESTORE_MARKER.'.identity_fingerprints', []);

        if (! $this->hasProductionCredentials() || $this->privateKeyPem() === null || $this->secret() === null
            || array_intersect($current, $original) !== []) {
            throw new RuntimeException(__('Onboarding did not produce a new, usable ZATCA identity for this restored organization.'));
        }

        $environment = $this->environment()->value;

        $this->persist(function (array $zatca) use ($current, $environment): array {
            $zatca[self::RESTORE_MARKER]['onboarded'] = [
                'at' => now()->toIso8601String(),
                'environment' => $environment,
                'identity' => $current,
            ];

            return $zatca;
        });
    }

    /**
     * Connection settings safe to carry into a backup or a restored copy.
     * Profile facts survive; every credential, certificate, key, device and
     * onboarding result is dropped, and the copy is marked as needing its own
     * onboarding. Only SHA-256 fingerprints of the dropped identity are kept,
     * so the copy can refuse it later. Pure: the input array is not changed.
     *
     * @param  array<string, mixed>  $zatca
     * @return array<string, mixed>
     */
    public static function forTransfer(array $zatca, ?int $sourceCompanyId): array
    {
        if ($zatca === []) {
            return [];
        }

        $marker = is_array($zatca[self::RESTORE_MARKER] ?? null) ? $zatca[self::RESTORE_MARKER] : [];
        $fingerprints = array_values(array_unique([
            ...array_values((array) ($marker['identity_fingerprints'] ?? [])),
            ...array_values((array) ($marker['onboarded']['identity'] ?? [])),
            ...array_values(self::identityFingerprints($zatca)),
        ]));

        $kept = array_intersect_key($zatca, array_flip(self::TRANSFERABLE_KEYS));
        $kept[self::RESTORE_MARKER] = [
            'marked_at' => now()->toIso8601String(),
            'source_company_id' => $sourceCompanyId ?? ($marker['source_company_id'] ?? null),
            'identity_fingerprints' => $fingerprints,
        ];

        return $kept;
    }

    /**
     * Apply forTransfer() to a raw `companies.settings` value, which arrives
     * as decoded JSON or as a JSON string, returning the same shape.
     */
    public static function transferCompanySettings(mixed $settings, ?int $sourceCompanyId): mixed
    {
        $decoded = is_string($settings) ? json_decode($settings, true) : $settings;
        if (! is_array($decoded) || ! is_array($decoded['zatca'] ?? null)) {
            return $settings;
        }

        $decoded['zatca'] = self::forTransfer($decoded['zatca'], $sourceCompanyId);

        return is_string($settings) ? json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $decoded;
    }

    /**
     * SHA-256 of each identity value present, normalized so a certificate
     * re-pasted with different line breaks still matches.
     *
     * @param  array<string, mixed>  $zatca
     * @return array<string, string>
     */
    public static function identityFingerprints(array $zatca): array
    {
        $prints = [];
        foreach (['csid', 'certificate', 'compliance_csid', 'compliance_certificate', 'egs_serial'] as $key) {
            $value = $zatca[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $normalized = str_contains($key, 'certificate')
                ? preg_replace('/-----[A-Z ]+-----|\s+/', '', $value)
                : trim($value);

            $prints[$key] = hash('sha256', $key.':'.$normalized);
        }

        return $prints;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function persist(callable $mutate): void
    {
        // Re-read under a row lock so a stale in-memory company cannot
        // overwrite settings another request saved in the meantime.
        $settings = DB::transaction(function () use ($mutate) {
            $locked = Company::query()->whereKey($this->company->getKey())->lockForUpdate()->first();
            $settings = ($locked ?? $this->company)->settings ?? [];
            $settings['zatca'] = $mutate((array) ($settings['zatca'] ?? []));

            ($locked ?? $this->company)->forceFill(['settings' => $settings])->save();

            return $settings;
        });

        $this->company->forceFill(['settings' => $settings])->syncOriginalAttribute('settings');
    }

    public function isReadyForLocalQr(): bool
    {
        return $this->vatNumber() !== null
            && strlen((string) $this->vatNumber()) === 15
            && $this->sellerName() !== '';
    }

    public function isReadyForReporting(): bool
    {
        return config('zatca.enabled')
            && $this->enabled()
            && $this->isReadyForLocalQr()
            && $this->hasProductionCredentials()
            && ! $this->requiresFreshOnboarding();
    }

    private function decrypt(string $key): ?string
    {
        $payload = data_get($this->all(), $key);
        if (! filled($payload)) {
            return null;
        }

        try {
            return Crypt::decryptString((string) $payload);
        } catch (DecryptException) {
            return null;
        }
    }
}
