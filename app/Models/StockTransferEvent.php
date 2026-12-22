<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

#[Fillable([
    'company_id', 'stock_transfer_id', 'action', 'event_date', 'shipment_id', 'user_id',
    'api_key_id', 'notes', 'details', 'request_key', 'request_hash',
])]
class StockTransferEvent extends Model
{
    use BelongsToCompany;

    protected $hidden = ['request_key', 'request_hash', 'api_key_id', 'details'];

    protected static function booted(): void
    {
        $immutable = static function (self $event): void {
            if ($event->getRawOriginal('posted_at') !== null) {
                throw new LogicException('A posted warehouse event cannot be overwritten.');
            }
        };
        static::updating($immutable);
        static::deleting($immutable);
    }

    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shipmentLines(): HasMany
    {
        return $this->hasMany(StockShipmentLine::class, 'shipment_id')->orderBy('id');
    }

    public function outstanding(): array
    {
        $quantities = [];
        foreach ($this->shipmentLines as $part) {
            if (bccomp($part->remaining_qty, '0', 4) > 0) {
                $quantities[$part->item_id] = bcadd($quantities[$part->item_id] ?? '0', $part->remaining_qty, 4);
            }
        }

        return $quantities;
    }

    protected function casts(): array
    {
        return ['event_date' => 'date:Y-m-d', 'details' => 'array', 'posted_at' => 'datetime'];
    }
}
