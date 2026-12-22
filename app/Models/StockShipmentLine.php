<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id', 'shipment_id', 'stock_transfer_line_id', 'item_id', 'issue_movement_id', 'source_layer_id',
    'transit_account_id', 'quantity', 'remaining_qty', 'unit_cost_cents', 'cost_cents', 'remaining_cents',
])]
class StockShipmentLine extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    public function allocations(): HasMany
    {
        return $this->hasMany(StockShipmentAllocation::class);
    }

    /** Round the cumulative allocation once; the last slice always clears the exact residual. */
    public function costFor(string $quantity): int
    {
        if (bccomp($quantity, $this->remaining_qty, 4) === 0) {
            return $this->remaining_cents;
        }

        $consumed = bcadd(bcsub($this->quantity, $this->remaining_qty, 4), $quantity, 4);
        $cents = bcdiv(bcmul((string) $this->cost_cents, $consumed, 4), $this->quantity, 1);

        return (int) bcadd($cents, '0.5', 0) - ($this->cost_cents - $this->remaining_cents);
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'remaining_qty' => 'decimal:4',
            'cost_cents' => 'integer', 'remaining_cents' => 'integer', 'unit_cost_cents' => 'integer',
        ];
    }
}
