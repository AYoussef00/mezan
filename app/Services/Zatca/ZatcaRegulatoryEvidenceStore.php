<?php

namespace App\Services\Zatca;

use App\Models\ZatcaRegulatoryEvidenceFile;
use App\Models\ZatcaRegulatoryPhaseRecord;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Write-once storage for regulatory evidence. Files are keyed by their SHA-256
 * on the private disk; a stored file is never overwritten and every read is
 * checked against the hash taken at upload.
 */
class ZatcaRegulatoryEvidenceStore
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
    ];

    public function put(ZatcaRegulatoryPhaseRecord $record, UploadedFile $file, ?int $uploadedBy): ZatcaRegulatoryEvidenceFile
    {
        $mime = (string) $file->getMimeType();
        $extension = self::MIME_TYPES[$mime] ?? null;
        $size = (int) $file->getSize();

        if ($extension === null || $size <= 0 || $size > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                'evidence' => __('Evidence must be a PDF, PNG or JPG file of at most 10 MB.'),
            ]);
        }

        $contents = (string) file_get_contents($file->getRealPath());
        $sha = hash('sha256', $contents);
        $disk = $this->disk();
        $path = sprintf('zatca/regulatory-evidence/%d/%s.%s', $record->company_id, $sha, $extension);
        $storage = Storage::disk($disk);

        if ($storage->exists($path)) {
            if (! hash_equals($sha, hash('sha256', (string) $storage->get($path)))) {
                throw new ZatcaArtifactIntegrityException('Refusing to overwrite stored regulatory evidence.');
            }
        } elseif (! $storage->put($path, $contents)) {
            throw new ZatcaArtifactIntegrityException('Unable to store the regulatory evidence.');
        }

        $evidence = new ZatcaRegulatoryEvidenceFile;
        $evidence->forceFill([
            'company_id' => $record->company_id,
            'phase_record_id' => $record->id,
            'disk' => $disk,
            'path' => $path,
            'original_filename' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 255),
            'mime_type' => $mime,
            'size_bytes' => $size,
            'sha256' => $sha,
            'uploaded_by' => $uploadedBy,
            'created_at' => now(),
        ])->save();

        return $evidence;
    }

    /**
     * File contents, guaranteed identical to what was uploaded.
     */
    public function readVerified(ZatcaRegulatoryEvidenceFile $evidence): string
    {
        $storage = Storage::disk($evidence->disk);
        $contents = $storage->exists($evidence->path) ? (string) $storage->get($evidence->path) : null;

        if ($contents === null || ! hash_equals($evidence->sha256, hash('sha256', $contents))) {
            throw new ZatcaArtifactIntegrityException('Stored regulatory evidence failed its integrity check.');
        }

        return $contents;
    }

    public function isIntact(ZatcaRegulatoryEvidenceFile $evidence): bool
    {
        try {
            $this->readVerified($evidence);

            return true;
        } catch (ZatcaArtifactIntegrityException) {
            return false;
        }
    }

    private function disk(): string
    {
        return (string) config('zatca.xml_disk', 'local');
    }
}
