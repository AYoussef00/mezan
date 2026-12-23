<?php

namespace App\Services\Zatca;

use App\Models\CreditMemo;
use App\Models\ZatcaArtifact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Write-once storage for e-invoice XML. Every file gets its own path (keyed by
 * ICV, kind and content hash) and a {@see ZatcaArtifact} row with its SHA-256.
 * Nothing is ever overwritten; reads are checked against the recorded hash.
 */
final class ZatcaDocumentStore
{
    public function put(Model $document, string $kind, string $xml, ?int $icv, ?string $uuid): ZatcaArtifact
    {
        $disk = $this->disk();
        $sha = hash('sha256', $xml);
        $prefix = $this->prefix($document);
        $dir = trim((string) config('zatca.xml_directory', 'zatca/xml'), '/');
        $companyId = (int) $document->getAttribute('company_id');
        $path = sprintf('%s/%d/%s-%d/icv-%d-%s-%s.xml', $dir, $companyId, $prefix, $document->getKey(), (int) $icv, $kind, substr($sha, 0, 16));

        $existing = ZatcaArtifact::query()->where('disk', $disk)->where('path', $path)->first();
        if ($existing !== null) {
            if ($existing->sha256 !== $sha || (int) $existing->company_id !== $companyId) {
                throw new ZatcaArtifactIntegrityException('A different ZATCA document already occupies this storage path.');
            }

            return $existing;
        }

        $storage = Storage::disk($disk);
        if ($storage->exists($path) && hash('sha256', (string) $storage->get($path)) !== $sha) {
            throw new ZatcaArtifactIntegrityException('Refusing to overwrite a stored ZATCA document.');
        }

        if (! $storage->exists($path) && ! $storage->put($path, $xml)) {
            throw new ZatcaArtifactIntegrityException('Unable to store the ZATCA document.');
        }

        return ZatcaArtifact::query()->create([
            'company_id' => $companyId,
            'documentable_type' => $document->getMorphClass(),
            'documentable_id' => $document->getKey(),
            'kind' => $kind,
            'disk' => $disk,
            'path' => $path,
            'sha256' => $sha,
            'bytes' => strlen($xml),
            'icv' => $icv,
            'document_uuid' => $uuid,
        ]);
    }

    /**
     * Adopt a file written before artifacts were tracked, as long as it still
     * hashes to the invoice hash recorded on the document.
     */
    public function adoptLegacySigned(Model $document, string $path, string $invoiceHash, InvoiceHashCalculator $hashes): ZatcaArtifact
    {
        $storage = Storage::disk($this->disk());
        $xml = $storage->exists($path) ? (string) $storage->get($path) : '';

        if ($xml === '' || ! hash_equals($invoiceHash, $hashes->hash($xml))) {
            throw new ZatcaArtifactIntegrityException('The stored ZATCA document no longer matches its invoice hash.');
        }

        return $this->put(
            $document,
            ZatcaArtifact::KIND_SIGNED,
            $xml,
            (int) $document->getAttribute('zatca_icv'),
            (string) $document->getAttribute('uuid'),
        );
    }

    public function latest(Model $document, string $kind): ?ZatcaArtifact
    {
        return ZatcaArtifact::query()
            ->where('company_id', (int) $document->getAttribute('company_id'))
            ->where('documentable_type', $document->getMorphClass())
            ->where('documentable_id', $document->getKey())
            ->where('kind', $kind)
            ->latest('id')
            ->first();
    }

    /**
     * File contents, guaranteed identical to what was first stored.
     */
    public function readVerified(ZatcaArtifact $artifact): string
    {
        $storage = Storage::disk($artifact->disk);
        $xml = $storage->exists($artifact->path) ? (string) $storage->get($artifact->path) : null;

        if ($xml === null || ! hash_equals($artifact->sha256, hash('sha256', $xml))) {
            throw new ZatcaArtifactIntegrityException('Stored ZATCA document failed its integrity check.');
        }

        return $xml;
    }

    private function disk(): string
    {
        return (string) config('zatca.xml_disk', 'local');
    }

    private function prefix(Model $document): string
    {
        return $document instanceof CreditMemo ? 'credit-memo' : 'invoice';
    }
}
