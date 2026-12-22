<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['company_id', 'stock_transfer_id', 'item_id', 'quantity'])]
class StockTransferLine extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function inTransit(): string
    {
        return bcsub(bcsub(bcsub($this->shipped, $this->received, 4), $this->returned, 4), $this->shortage, 4);
    }

    protected function casts(): array
    {
        return array_fill_keys(['quantity', 'reserved', 'shipped', 'received', 'returned', 'shortage', 'cancelled'], 'decimal:4');
    }
}
