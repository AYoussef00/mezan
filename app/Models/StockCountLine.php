<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['stock_count_id', 'item_id', 'snapshot_qty', 'snapshot_version', 'counted_qty'])]
class StockCountLine extends Model
{
    // Blind counts must never expose book quantities through automatic serialization.
    protected $hidden = ['snapshot_qty', 'snapshot_version'];

    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function variance(): ?string
    {
        return $this->counted_qty === null ? null : bcsub($this->counted_qty, $this->snapshot_qty, 4);
    }

    protected function casts(): array
    {
        return [
            'snapshot_qty' => 'decimal:4',
            'snapshot_version' => 'integer',
            'counted_qty' => 'decimal:4',
        ];
    }
}
