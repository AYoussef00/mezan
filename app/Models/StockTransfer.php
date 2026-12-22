<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Services\Inventory\StockTransferAccess;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['company_id', 'transfer_no', 'transfer_date', 'from_warehouse_id', 'to_warehouse_id', 'notes'])]
class StockTransfer extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['draft', 'approved', 'partially_shipped', 'in_transit', 'partially_received', 'completed', 'closed', 'cancelled'];

    public static function visible(Company $company): Builder
    {
        $ids = WarehouseAccess::visible($company, StockTransferAccess::actor($company))->pluck('id');

        return static::query()->where('company_id', $company->id)
            ->whereIn('from_warehouse_id', $ids)->whereIn('to_warehouse_id', $ids);
    }

    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferLine::class)->orderBy('item_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(StockTransferEvent::class)->orderBy('id');
    }

    public function hasReserved(): bool
    {
        return $this->lines->contains(fn ($line) => bccomp($line->reserved, '0', 4) > 0);
    }

    public function progress(): string
    {
        $any = fn (string $field) => $this->lines->contains(fn ($line) => bccomp($line->$field, '0', 4) > 0);

        if (! $any('shipped')) {
            return $this->hasReserved() ? 'approved' : 'cancelled';
        }
        if ($this->hasReserved()) {
            return 'partially_shipped';
        }
        if ($this->lines->contains(fn ($line) => bccomp($line->inTransit(), '0', 4) > 0)) {
            return $any('received') ? 'partially_received' : 'in_transit';
        }

        return $any('cancelled') || $any('returned') || $any('shortage') ? 'closed' : 'completed';
    }

    protected function casts(): array
    {
        return ['transfer_date' => 'date:Y-m-d', 'version' => 'integer'];
    }
}
