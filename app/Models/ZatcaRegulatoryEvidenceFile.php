<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A file supporting a regulatory phase record. Write-once: the SHA-256 taken
 * at upload is what every later read is checked against.
 *
 * @property int $id
 * @property int $company_id
 * @property int $phase_record_id
 * @property string $disk
 * @property string $path
 * @property string $original_filename
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $sha256
 * @property int|null $uploaded_by
 */
class ZatcaRegulatoryEvidenceFile extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Regulatory evidence is immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('Regulatory evidence is retained and cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ZatcaRegulatoryPhaseRecord, $this>
     */
    public function record(): BelongsTo
    {
        return $this->belongsTo(ZatcaRegulatoryPhaseRecord::class, 'phase_record_id');
    }
}
