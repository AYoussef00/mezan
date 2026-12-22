<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable(['company_id', 'item_id', 'name', 'factor', 'is_base'])]
class ItemUnit extends Model
{
    use BelongsToCompany;

    public const DEFAULT_NAME = 'each';

    protected static function booted(): void
    {
        static::creating(function (self $unit): void {
            if (! Item::where('company_id', $unit->company_id)->whereKey($unit->item_id)->exists()) {
                throw ValidationException::withMessages(['item_id' => __('inventory_barcodes.invalid_item')]);
            }
        });

        // Posted quantities are in base units: never reinterpret an existing pack.
        static::updating(function (self $unit): void {
            if ($unit->isDirty(['company_id', 'item_id', 'name', 'factor', 'is_base'])) {
                throw ValidationException::withMessages(['units' => __('inventory_barcodes.immutable_unit')]);
            }
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ItemBarcode::class);
    }

    protected function casts(): array
    {
        return ['factor' => 'decimal:4', 'is_base' => 'boolean'];
    }
}
