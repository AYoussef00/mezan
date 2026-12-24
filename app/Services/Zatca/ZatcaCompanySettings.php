<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaIntegrationStatus;
use App\Models\Company;
use App\Models\ZatcaChain;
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
     * Any one of these, filled, means a device identity exists, complete or
     * partial. A private key counts too once its CSR is gone (see
     * identityMaterialPresent()).
     */
    private const IDENTITY_MATERIAL_KEYS = [
        'csid', 'secret_encrypted', 'certificate', 'production_request_id', 'manual_credentials',
    ];

    /** The EGS identity, unchanged while protected and kept when retired. */
    private const PROTECTED_KEYS = [
        'csid', 'secret_encrypted', 'certificate', 'private_key_encrypted', 'egs_serial', 'production_request_id',
        'manual_credentials', 'csr',
    ];

    /**
     * Written only by recordIssuedCredentials(), when ZATCA has just issued
     * the identity through onboarding: where it was issued, and a fingerprint
     * of exactly what was stored.
     */
    private const ISSUANCE_KEYS = ['credentials_environment', 'credentials_fingerprint'];

    /** Onboarding state cleared when a Production device is retired. */
    private const ONBOARDING_KEYS = [
        'csr', 'compliance_csid', 'compliance_secret_encrypted', 'compliance_certificate', 'compliance_request_id',
        'manual_credentials', 'connected_at',
    ];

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
        $this->write($state);
    }

    /**
     * Store credentials ZATCA has just issued through onboarding and stamp
     * them with the environment they were issued in. The stamp is only kept
     * when that is still the configured environment.
     *
     * @param  array<string, mixed>  $state
     */
    public function recordIssuedCredentials(array $state, ZatcaEnvironment $issuedIn): void
    {
        $this->write($state, $issuedIn);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function write(array $state, ?ZatcaEnvironment $issuedIn = null): void
    {
        foreach (array_keys($state) as $key) {
            if (in_array($key, self::REGULATORY_KEYS, true)) {
                throw new LogicException('The ZATCA regulatory phase is recorded through its own workflow, never in connection settings.');
            }

            if ($key === self::RESTORE_MARKER) {
                throw new LogicException('The restored-copy onboarding marker is only written by restore and by verified onboarding.');
            }

            if (in_array($key, self::ISSUANCE_KEYS, true)) {
                throw new LogicException('Where ZATCA credentials were issued is only recorded by onboarding.');
            }
        }

        $incoming = self::identityFingerprints($state);

        foreach (['private_key', 'secret', 'compliance_secret'] as $plainKey) {
            if (array_key_exists($plainKey, $state) && filled($state[$plainKey])) {
                $state[$plainKey.'_encrypted'] = Crypt::encryptString((string) $state[$plainKey]);
                unset($state[$plainKey]);
            }
        }

        // Every check reads the settings as locked for this write, never the
        // possibly stale copy this object was built from.
        $this->persist(function (array $zatca) use ($state, $issuedIn, $incoming): array {
            $original = (array) data_get($zatca, self::RESTORE_MARKER.'.identity_fingerprints', []);
            if ($original !== [] && array_intersect($incoming, $original) !== []) {
                throw new RuntimeException(__('This organization was restored from a backup. It cannot reuse the original organization\'s ZATCA device or certificate; onboard a new device instead.'));
            }

            $retired = [];
            foreach ((array) ($zatca['retired_devices'] ?? []) as $device) {
                $retired = [...$retired, ...array_values(array_intersect_key(self::identityFingerprints((array) $device), array_flip(['csid', 'certificate'])))];
            }
            if (array_intersect(array_intersect_key($incoming, array_flip(['csid', 'certificate'])), $retired) !== []) {
                throw new RuntimeException(__('This ZATCA device was retired. Its credentials cannot be used again; onboard a new device instead.'));
            }

            if (self::protectsIdentity($zatca)) {
                self::assertKeepsIdentity($zatca, $state);
            } elseif (array_key_exists('environment', $state) && $state['environment'] !== ($zatca['environment'] ?? null)
                && self::identityMaterialPresent($zatca)) {
                throw new RuntimeException(__('Disconnect the current ZATCA device before switching environments.'));
            }

            $next = array_merge($zatca, $state);

            $device = self::credentialsFingerprint($zatca);
            if ($device !== null && self::credentialsFingerprint($next) !== $device) {
                $this->assertDeviceIdle($zatca);
            }

            if ($issuedIn !== null) {
                $stamped = ($next['environment'] ?? null) === $issuedIn->value;
                $next['credentials_environment'] = $stamped ? $issuedIn->value : null;
                $next['credentials_fingerprint'] = $stamped ? self::credentialsFingerprint($next) : null;
            } elseif (! self::identityMaterialPresent($next)) {
                $next['credentials_environment'] = null;
                $next['credentials_fingerprint'] = null;
            }

            return $next;
        });
    }

    /**
     * A complete device identity may only be changed or removed once nothing
     * depends on it. Runs under the company row lock taken by persist(), so
     * signing (which takes the same lock first) cannot start in between.
     *
     * @param  array<string, mixed>  $zatca  the settings as locked
     */
    private function assertDeviceIdle(array $zatca): void
    {
        $companyId = (int) $this->company->getKey();
        $deviceKey = trim((string) ($zatca['egs_serial'] ?? '')) ?: 'manual';

        $chainIds = ZatcaChain::query()
            ->where('company_id', $companyId)
            ->where('device_key', $deviceKey)
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        match (ZatcaOutstandingDocuments::problem($companyId, $chainIds)) {
            ZatcaOutstandingDocuments::IN_FLIGHT => throw new RuntimeException(__('Some documents are still being submitted to ZATCA. Wait until they finish before changing the ZATCA device.')),
            ZatcaOutstandingDocuments::NEEDS_ATTENTION => throw new RuntimeException(__('Some documents signed by this device need attention. Resolve them before changing the ZATCA device.')),
            null => null,
        };
    }

    /**
     * A device identity exists that is not positively known to be a
     * Simulation one, so it may be a Production identity. It is only ever
     * replaced through ZatcaOnboarding::retireProductionDevice().
     */
    public function hasProtectedIdentity(): bool
    {
        return self::protectsIdentity($this->all());
    }

    /**
     * Fails closed: anything short of a Simulation identity that onboarding
     * stamped, unchanged since, in the Simulation environment, is protected,
     * whatever the stored environment says.
     *
     * @param  array<string, mixed>  $zatca
     */
    public static function protectsIdentity(array $zatca): bool
    {
        return self::identityMaterialPresent($zatca) && ! self::simulationIssued($zatca);
    }

    /**
     * @param  array<string, mixed>  $zatca
     */
    private static function identityMaterialPresent(array $zatca): bool
    {
        foreach (self::IDENTITY_MATERIAL_KEYS as $key) {
            if (filled($zatca[$key] ?? null)) {
                return true;
            }
        }

        // During onboarding the key travels with its CSR; a key without one
        // is what is left of an identity.
        return filled($zatca['private_key_encrypted'] ?? null) && blank($zatca['csr'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $zatca
     */
    private static function simulationIssued(array $zatca): bool
    {
        $simulation = ZatcaEnvironment::Simulation->value;
        $stamp = $zatca['credentials_fingerprint'] ?? null;
        $current = self::credentialsFingerprint($zatca);

        return ($zatca['environment'] ?? null) === $simulation
            && ($zatca['credentials_environment'] ?? null) === $simulation
            && blank($zatca['manual_credentials'] ?? null)
            && is_string($stamp) && $current !== null
            && hash_equals($current, $stamp);
    }

    /**
     * Fingerprint of the full signing identity (CSID, secret, certificate,
     * key, device), or null when it is incomplete.
     */
    public function deviceIdentity(): ?string
    {
        return self::credentialsFingerprint($this->all());
    }

    /**
     * Binds the issuance stamp to the exact identity stored with it.
     *
     * @param  array<string, mixed>  $zatca
     */
    private static function credentialsFingerprint(array $zatca): ?string
    {
        $parts = [];
        foreach (['csid', 'secret_encrypted', 'certificate', 'private_key_encrypted', 'egs_serial'] as $key) {
            $value = $zatca[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                if ($key === 'egs_serial') {
                    continue;
                }

                return null;
            }
            $parts[$key] = hash('sha256', $value);
        }

        return hash('sha256', (string) json_encode($parts));
    }

    /**
     * Move the protected identity into `retired_devices`, stored values
     * unchanged (secrets stay encrypted), and clear the active connection.
     * Decided on the settings as locked for the write.
     *
     * @param  array<string, mixed>  $meta
     */
    public function retireProtectedIdentity(array $meta): void
    {
        $this->persist(function (array $zatca) use ($meta): array {
            if (! self::protectsIdentity($zatca)) {
                throw new RuntimeException(__('There is no Production device to retire.'));
            }

            $zatca['retired_devices'] = [
                ...(array) ($zatca['retired_devices'] ?? []),
                [
                    ...$meta,
                    'environment' => $zatca['environment'] ?? null,
                    'connected_at' => $zatca['connected_at'] ?? null,
                    ...array_intersect_key($zatca, array_flip([...self::PROTECTED_KEYS, ...self::ISSUANCE_KEYS])),
                ],
            ];

            foreach ([...self::PROTECTED_KEYS, ...self::ISSUANCE_KEYS, ...self::ONBOARDING_KEYS] as $key) {
                $zatca[$key] = null;
            }
            $zatca['compliance_checks'] = [];
            $zatca['enabled'] = false;

            return $zatca;
        });
    }

    /**
     * @param  array<string, mixed>  $zatca
     * @param  array<string, mixed>  $state
     */
    private static function assertKeepsIdentity(array $zatca, array $state): void
    {
        foreach ($state as $key => $value) {
            $refused = match (true) {
                $key === 'environment' => $value !== ($zatca['environment'] ?? null),
                in_array($key, self::PROTECTED_KEYS, true) => $value !== ($zatca[$key] ?? null),
                default => false,
            };

            if ($refused) {
                throw new RuntimeException(__('This organization has a ZATCA device that may be connected to Production. Its device, credentials and environment cannot be changed or removed here; retire the Production device first.'));
            }
        }
    }

    public function isRestoredCopy(): bool
    {
        return is_array(data_get($this->all(), self::RESTORE_MARKER));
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
        // overwrite settings another request saved in the meantime. Written
        // with a query: model saves never write the ZATCA subtree (see
        // Company::performUpdate()).
        $settings = DB::transaction(function () use ($mutate) {
            $locked = Company::withTrashed()->whereKey($this->company->getKey())->lockForUpdate()->first(['id', 'settings'])
                ?? throw new LogicException('ZATCA settings can only be written for a saved company.');
            $settings = (array) ($locked->settings ?? []);
            $settings['zatca'] = $mutate((array) ($settings['zatca'] ?? []));

            Company::withTrashed()->whereKey($locked->getKey())->update(['settings' => json_encode($settings, JSON_THROW_ON_ERROR)]);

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
