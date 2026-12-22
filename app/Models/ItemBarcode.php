<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['company_id', 'item_id', 'item_unit_id', 'code', 'type', 'is_active'])]
class ItemBarcode extends Model
{
    use BelongsToCompany;

    protected static function booted(): void
    {
        static::updating(function (self $barcode): void {
            if ($barcode->isDirty(['company_id', 'item_id', 'item_unit_id', 'code', 'type'])) {
                throw ValidationException::withMessages(['barcode' => __('inventory_barcodes.in_use')]);
            }
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
