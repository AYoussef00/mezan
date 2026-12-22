<?php

namespace App\Services\Reporting;

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** Resolve once per report, never once per item, movement or shipment. */
final readonly class InventoryReportScope
{
    /**
     * @param  Collection<int, Warehouse>  $warehouses  All visible sites, keyed by ID.
     * @param  list<int>  $costIds
     */
    private function __construct(
        public Company $company,
        public Collection $warehouses,
        public array $costIds,
        public ?int $warehouseId,
        public bool $singleSite,
        public bool $canReconcile,
    ) {}

    public static function for(Company $company, ?int $warehouseId = null): self
    {
        if (app()->bound('current_company') && (int) app('current_company')->id !== $company->id) {
            throw new AuthorizationException;
        }

        $actor = auth()->user() ?? Auth::guard('api')->user();
        $key = app()->bound('current_api_key') ? app('current_api_key') : null;
        if ($key) {
            if ((int) $key->company_id !== $company->id || ! $key->hasAbility('inventory:read')) {
                throw new AuthorizationException;
            }
            $actor = $key->created_by_user_id === null ? null : ($key->createdByUser ?? throw new AuthorizationException);
        }

        $sites = Warehouse::query()->where('company_id', $company->id)
            ->where('kind', 'physical')->where('is_active', true);
        $canReport = false;
        if ($actor) {
            $visible = WarehouseAccess::visible($company, $actor)->keyBy('id');
            $membership = $actor->companyMembership($company);
            $canReport = ! $key && $membership?->canAccessSection(Section::Reports);

            // Explicit grants vary by site. Check the section ceiling through
            // WarehouseAccess on a candidate, then intersect the same grants in bulk.
            $candidates = $visible->keys();
            if ($membership && $membership->role !== CompanyRole::Owner) {
                $grants = WarehouseMember::where('company_id', $company->id)->where('user_id', $actor->id)
                    ->pluck('can_cost', 'warehouse_id');
                if ($grants->isNotEmpty()) {
                    $candidates = $candidates->intersect($grants->filter()->keys());
                }
            }
            $costIds = $candidates->isNotEmpty() && WarehouseAccess::can($company, $candidates->first(), 'cost', $actor)
                ? $candidates->values()->all() : [];
        } elseif (app()->bound('current_company') && ($key || (app()->runningInConsole() && ! request()->route()))) {
            // Unattributed company keys and legacy console reports are single-site only.
            $main = WarehouseAccess::main($company->id);
            $visible = (clone $sites)->where('id', '<>', $main->id)->exists() ? collect() : collect([$main->id => $main]);
            $costIds = $visible->keys()->all();
        } else {
            $visible = collect();
            $costIds = [];
        }

        if ($warehouseId !== null && ! $visible->has($warehouseId)) {
            throw new AuthorizationException(__('warehouses.denied'));
        }

        $count = $visible->isEmpty() ? 0 : $sites->count();

        return new self(
            $company, $visible, $costIds, $warehouseId,
            $count === 1 && $visible->first()->code === 'MAIN',
            $canReport && $warehouseId === null && $count > 0 && count($costIds) === $count,
        );
    }

    /** @return list<int> */
    public function ids(): array
    {
        return $this->warehouseId === null ? $this->warehouses->keys()->all() : [$this->warehouseId];
    }

    public function canCost(): bool
    {
        return $this->costIds !== [] && array_diff($this->ids(), $this->costIds) === [];
    }
}
