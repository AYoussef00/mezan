<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'stock_transfer_event_id', 'stock_shipment_line_id', 'receipt_movement_id',
    'quantity', 'cost_cents',
])]
class StockShipmentAllocation extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'cost_cents' => 'integer'];
    }
}
