<?php

namespace App\Services\Zatca;

use App\Models\Company;
use App\Models\ZatcaChain;
use App\Models\ZatcaChainEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of ICV/PIH state. One chain per company EGS device.
 *
 * Callers take the next slot with {@see lockNext()} inside a transaction; the
 * row stays locked until commit, so concurrent workers queue behind it and
 * never see the same counter. {@see append()} records the signed document and
 * moves the chain. If anything throws before commit, the slot is untouched.
 */
final class ZatcaChainLedger
{
    public function __construct(private readonly InvoiceHashCalculator $hashes) {}

    /**
     * The chain for the company's current device, created on first use.
     */
    public function active(Company $company, ZatcaCompanySettings $settings): ZatcaChain
    {
        if ($settings->requiresFreshOnboarding()) {
            throw new LogicException('A restored organization cannot open a ZATCA chain before onboarding its own device.');
        }

        $deviceKey = $settings->deviceKey();

        $chain = ZatcaChain::query()
            ->where('company_id', $company->id)
            ->where('device_key', $deviceKey)
            ->first();

        if ($chain !== null) {
            return $chain;
        }

        ZatcaChain::query()->insertOrIgnore([
            'company_id' => $company->id,
            'device_key' => $deviceKey,
            'environment' => $settings->environment()->value,
            'last_icv' => 0,
            'last_invoice_hash' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ZatcaChain::query()
            ->where('company_id', $company->id)
            ->where('device_key', $deviceKey)
            ->firstOrFail();
    }

    /**
     * Lock the chain row and return the next ICV and PIH. Must run inside a
     * transaction that ends with {@see append()} or a rollback.
     *
     * @return array{chain: ZatcaChain, icv: int, previous_hash: string}
     */
    public function lockNext(ZatcaChain $chain): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('ZATCA chain slots can only be taken inside a transaction.');
        }

        $locked = ZatcaChain::query()->whereKey($chain->getKey())->lockForUpdate()->firstOrFail();

        return [
            'chain' => $locked,
            'icv' => (int) $locked->last_icv + 1,
            'previous_hash' => $this->nextPreviousHash($locked),
        ];
    }

    /**
     * Record a signed document in the slot taken by {@see lockNext()}.
     */
    public function append(ZatcaChain $locked, int $icv, string $previousHash, Model $document, string $uuid, string $invoiceHash): ZatcaChainEntry
    {
        if ($icv !== (int) $locked->last_icv + 1) {
            throw new LogicException('ZATCA chain moved while a slot was held.');
        }

        $raw = base64_decode($invoiceHash, true);
        if (! is_string($raw) || strlen($raw) !== 32) {
            throw new LogicException('ZATCA invoice hash must be a base64 SHA-256 digest.');
        }

        if ($previousHash !== $this->nextPreviousHash($locked)) {
            throw new LogicException('ZATCA PIH does not continue the chain.');
        }

        $entry = ZatcaChainEntry::query()->create([
            'zatca_chain_id' => $locked->id,
            'company_id' => $locked->company_id,
            'icv' => $icv,
            'documentable_type' => $document->getMorphClass(),
            'documentable_id' => $document->getKey(),
            'document_uuid' => $uuid,
            'invoice_hash' => $invoiceHash,
            'previous_invoice_hash' => $previousHash,
        ]);

        $locked->forceFill([
            'last_icv' => $icv,
            'last_invoice_hash' => $this->hashes->previousInvoiceHashFor($invoiceHash),
        ])->save();

        return $entry;
    }

    /**
     * Read-only view of where the device's chain stands (no lock).
     *
     * @return array{icv: int, previous_hash: string}
     */
    public function peek(Company $company, ZatcaCompanySettings $settings): array
    {
        $chain = ZatcaChain::query()
            ->where('company_id', $company->id)
            ->where('device_key', $settings->deviceKey())
            ->first();

        return [
            'icv' => (int) ($chain?->last_icv ?? 0),
            'previous_hash' => $chain !== null ? $this->nextPreviousHash($chain) : InvoiceHashCalculator::BOOTSTRAP_PIH,
        ];
    }

    /**
     * PIH for the chain's next document: the bootstrap PIH before the first
     * document, otherwise the newest document's invoice hash.
     */
    private function nextPreviousHash(ZatcaChain $chain): string
    {
        if (blank($chain->last_invoice_hash)) {
            return InvoiceHashCalculator::BOOTSTRAP_PIH;
        }

        return $this->hashes->chainHeadAsPreviousInvoiceHash((string) $chain->last_invoice_hash);
    }
}
