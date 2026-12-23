<?php

namespace App\Models;

use App\Services\Zatca\ZatcaChainLedger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The ICV counter and previous-invoice-hash of one company's EGS device.
 * Only {@see ZatcaChainLedger} moves it, under a row lock.
 *
 * @property int $id
 * @property int $company_id
 * @property string $device_key
 * @property string|null $environment
 * @property int $last_icv
 * @property string|null $last_invoice_hash
 */
class ZatcaChain extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'last_icv' => 'integer',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return HasMany<ZatcaChainEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(ZatcaChainEntry::class);
    }
}
