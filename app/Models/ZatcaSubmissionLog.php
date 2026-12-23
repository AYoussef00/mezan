<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only audit trail of every ZATCA chain, submission and recovery step.
 * Never holds keys, secrets, CSIDs or signed/cleared XML.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $zatca_chain_id
 * @property string|null $device_key
 * @property string|null $documentable_type
 * @property int|null $documentable_id
 * @property string|null $document_uuid
 * @property int|null $icv
 * @property string $operation
 * @property int $attempt
 * @property string|null $status_from
 * @property string|null $status_to
 * @property int|null $http_status
 * @property string|null $error_class
 * @property string|null $message
 * @property array<string, mixed>|null $response
 */
class ZatcaSubmissionLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('ZATCA submission logs are immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('ZATCA submission logs are immutable.');
        });
    }

    protected function casts(): array
    {
        return [
            'icv' => 'integer',
            'attempt' => 'integer',
            'http_status' => 'integer',
            'response' => 'array',
        ];
    }
}
