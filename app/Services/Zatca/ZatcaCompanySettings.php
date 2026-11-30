<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;
use App\Models\Company;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Read/write ZATCA onboarding state under company.settings['zatca'].
 * Secrets (private key, CSID secret) are encrypted at rest with the APP_KEY.
 */
final class ZatcaCompanySettings
{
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

        return $crn !== '' ? $crn : null;
    }

    public function egSSerialNumber(): ?string
    {
        $serial = trim((string) data_get($this->all(), 'egs_serial', ''));

        return $serial !== '' ? $serial : null;
    }

    public function nextIcv(): int
    {
        return max(1, (int) data_get($this->all(), 'icv', 0) + 1);
    }

    public function previousInvoiceHash(): string
    {
        $hash = (string) data_get($this->all(), 'previous_invoice_hash', '');

        // Official ZATCA bootstrap PIH for the first invoice in the chain.
        return $hash !== '' ? $hash : InvoiceHashCalculator::BOOTSTRAP_PIH;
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
        $settings = $this->company->settings ?? [];
        $current = (array) ($settings['zatca'] ?? []);

        foreach (['private_key', 'secret', 'compliance_secret'] as $plainKey) {
            if (array_key_exists($plainKey, $state) && filled($state[$plainKey])) {
                $state[$plainKey.'_encrypted'] = Crypt::encryptString((string) $state[$plainKey]);
                unset($state[$plainKey]);
            }
        }

        $settings['zatca'] = array_merge($current, $state);
        $this->company->forceFill(['settings' => $settings])->save();
    }

    public function advanceHashChain(int $icv, string $invoiceHash): void
    {
        $this->merge([
            'icv' => $icv,
            'previous_invoice_hash' => $invoiceHash,
        ]);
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
            && $this->hasProductionCredentials();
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
