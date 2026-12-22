<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'stock_adjustment_id', 'item_id', 'warehouse_id',
    'qty_change', 'unit_cost_cents',
    'line_order', 'notes',
    'class_id', 'location_id', 'fund_id',
])]
class StockAdjustmentLine extends Model
{
    /** Historical posted lines cannot be updated, even to add their site. */
    public static function originalSite(): Builder
    {
        return DB::table('stock_movements as original')->select('original.warehouse_id')
            ->where('original.source_type', StockAdjustment::class)
            ->whereColumn('original.source_id', 'stock_adjustment_lines.stock_adjustment_id')
            ->whereColumn('original.source_line_id', 'stock_adjustment_lines.id')
            ->whereColumn('original.item_id', 'stock_adjustment_lines.item_id')
            ->whereNull('original.reversal_of_movement_id')->limit(1);
    }

    public function getWarehouseIdAttribute(mixed $value): ?int
    {
        return $value ?? $this->attributes['original_site'] ?? null;
    }

    /**
     * @return BelongsTo<StockAdjustment, $this>
     */
    public function stockAdjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class);
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Classification, $this>
     */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'class_id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty_change' => 'decimal:4',
            'unit_cost_cents' => 'integer',
            'line_order' => 'integer',
        ];
    }
}
