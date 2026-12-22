<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable(['company_id', 'code', 'name', 'kind', 'is_active', 'location_id', 'address'])]
class Warehouse extends Model
{
    use BelongsToCompany;

    protected $attributes = ['kind' => 'physical', 'is_active' => true];

    protected static function booted(): void
    {
        static::creating(self::validateLocation(...));
        static::updating(self::validateLocation(...));

        static::updating(function (Warehouse $warehouse) {
            if ($warehouse->isDirty(['company_id', 'kind'])
                || ($warehouse->isDirty('code') && in_array($warehouse->getOriginal('code'), ['MAIN', 'TRANSIT'], true))) {
                throw ValidationException::withMessages(['code' => __('warehouses.fixed')]);
            }

            if ($warehouse->isDirty('is_active') && ! $warehouse->is_active) {
                if (in_array($warehouse->getOriginal('code'), ['MAIN', 'TRANSIT'], true)) {
                    throw ValidationException::withMessages(['active' => __('warehouses.fixed')]);
                }

                if ($warehouse->hasStockActivity()) {
                    throw ValidationException::withMessages(['active' => __('warehouses.in_use')]);
                }
            }
        });
    }

    private static function validateLocation(Warehouse $warehouse): void
    {
        if ($warehouse->isDirty('location_id') && $warehouse->location_id !== null
            && ! Location::query()->where('company_id', $warehouse->company_id)
                ->where('is_active', true)->whereKey($warehouse->location_id)->exists()) {
            throw ValidationException::withMessages(['locationId' => __('warehouses.invalid_location')]);
        }
    }

    private function hasStockActivity(): bool
    {
        return DB::table('stock_balances')->where('warehouse_id', $this->id)
            ->where(fn ($query) => $query->where('on_hand', '<>', 0)
                ->orWhere('reserved', '<>', 0)->orWhere('value_cents', '<>', 0))->exists()
            || DB::table('stock_movements')->where('warehouse_id', $this->id)->exists()
            || DB::table('stock_adjustment_lines')->where('warehouse_id', $this->id)->exists()
            || DB::table('stock_counts')->where('warehouse_id', $this->id)->exists()
            || DB::table('stock_transfers')->where('from_warehouse_id', $this->id)
                ->orWhere('to_warehouse_id', $this->id)->exists();
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return HasMany<WarehouseMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(WarehouseMember::class);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
