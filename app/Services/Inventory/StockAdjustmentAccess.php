<?php

namespace App\Services\Inventory;

use App\Enums\Section;
use App\Models\Company;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentLine;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class StockAdjustmentAccess
{
    public static function actor(Company $company): ?User
    {
        if (! app()->bound('current_api_key')) {
            return auth()->user();
        }

        $key = app('current_api_key');
        if ((int) $key->company_id !== (int) $company->id) {
            throw new AuthorizationException;
        }

        if ($key->created_by_user_id === null) {
            return null;
        }

        $user = $key->createdByUser;
        if (! $user?->companyMembership($company)?->canAccessSection(Section::Inventory)) {
            throw new AuthorizationException;
        }

        return $user;
    }

    /** @return Collection<int, Warehouse> */
    public static function warehouses(Company $company, string $ability = 'view'): Collection
    {
        $actor = self::actor($company);
        if ($actor) {
            $visible = WarehouseAccess::visible($company, $actor);

            return $ability === 'view' ? $visible : $visible->filter(
                fn (Warehouse $warehouse) => WarehouseAccess::can($company, $warehouse->id, $ability, $actor)
            );
        }

        // Legacy imports and non-personal API keys have no member to authorize.
        // Keep their single-site behavior but never grant them multi-site access.
        try {
            return collect([WarehouseAccess::resolve($company->id, null, 'receive')]);
        } catch (AuthorizationException) {
            return collect();
        }
    }

    public static function resolve(Company $company, ?int $id, string $ability = 'approve'): int
    {
        return WarehouseAccess::resolve($company->id, $id, self::actor($company) ? $ability : 'receive')->id;
    }

    public static function filterSites(Builder $lines, array $ids, bool $exclude = false): Builder
    {
        $original = StockAdjustmentLine::originalSite();
        // Zero is not a warehouse: fail closed when a legacy line has no corresponding movement.
        $site = 'COALESCE(stock_adjustment_lines.warehouse_id, ('.$original->toSql().'), 0)';
        $params = implode(',', array_fill(0, count($ids), '?')) ?: '0';
        if (! $ids) {
            return $lines->whereRaw($exclude ? '1 = 1' : '1 = 0');
        }

        return $lines->whereRaw($site.($exclude ? ' NOT IN ' : ' IN ')."($params)", [...$original->getBindings(), ...$ids]);
    }

    /** A single inaccessible line hides the whole document, including header and totals. */
    public static function visible(Company $company): Builder
    {
        $ids = self::warehouses($company)->pluck('id');

        return StockAdjustment::query()->where('company_id', $company->id)
            ->whereHas('lines')
            ->whereDoesntHave('lines', fn ($lines) => self::filterSites($lines, $ids->all(), exclude: true));
    }

    public static function authorize(StockAdjustment $adjustment, string $ability = 'approve'): void
    {
        $company = app()->bound('current_company') ? app('current_company') : $adjustment->company;
        if ($adjustment->trashed() || (int) $adjustment->company_id !== (int) $company->id) {
            throw new AuthorizationException;
        }

        foreach ($adjustment->lines->pluck('warehouse_id')->uniqueStrict() as $id) {
            self::resolve($company, $id, $ability);
        }
    }
}
