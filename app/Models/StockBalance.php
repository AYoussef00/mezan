<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['company_id', 'warehouse_id', 'item_id', 'on_hand', 'reserved', 'value_cents', 'reorder_point', 'version'])]
class StockBalance extends Model
{
    use BelongsToCompany;

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function available(): string
    {
        return bcsub($this->on_hand, $this->reserved, 4);
    }

    protected function casts(): array
    {
        return [
            'on_hand' => 'decimal:4', 'reserved' => 'decimal:4',
            'reorder_point' => 'decimal:4', 'value_cents' => 'integer', 'version' => 'integer',
        ];
    }
}
