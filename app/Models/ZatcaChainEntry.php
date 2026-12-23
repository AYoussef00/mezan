<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * One signed document in an EGS chain. The (chain, icv) pair is unique, so a
 * counter can never be handed out twice even if a lock were bypassed.
 *
 * @property int $id
 * @property int $zatca_chain_id
 * @property int $company_id
 * @property int $icv
 * @property string $documentable_type
 * @property int $documentable_id
 * @property string $document_uuid
 * @property string $invoice_hash
 * @property string $previous_invoice_hash
 */
class ZatcaChainEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('ZATCA chain entries are immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('ZATCA chain entries are immutable.');
        });
    }

    protected function casts(): array
    {
        return [
            'icv' => 'integer',
        ];
    }

    /** @return BelongsTo<ZatcaChain, $this> */
    public function chain(): BelongsTo
    {
        return $this->belongsTo(ZatcaChain::class, 'zatca_chain_id');
    }

    /** @return MorphTo<Model, $this> */
    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }
}
