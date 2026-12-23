<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A stored e-invoice file (signed XML, ZATCA's cleared XML, or local unsigned
 * XML) with the SHA-256 it had when written. Rows are never changed.
 *
 * @property int $id
 * @property int $company_id
 * @property string $documentable_type
 * @property int $documentable_id
 * @property string $kind
 * @property string $disk
 * @property string $path
 * @property string $sha256
 * @property int $bytes
 * @property int|null $icv
 * @property string|null $document_uuid
 */
class ZatcaArtifact extends Model
{
    public const KIND_SIGNED = 'signed_xml';

    public const KIND_CLEARED = 'cleared_xml';

    public const KIND_UNSIGNED = 'unsigned_xml';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('ZATCA artifacts are immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('ZATCA artifacts are immutable.');
        });
    }

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'icv' => 'integer',
        ];
    }
}
