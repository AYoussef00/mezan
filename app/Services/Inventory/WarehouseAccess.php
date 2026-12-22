<?php

namespace App\Services\Inventory;

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMember;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WarehouseAccess
{
    /** System lookup only. Interactive callers must use resolve(). */
    public static function main(int $companyId): Warehouse
    {
        return self::systemWarehouse($companyId, 'MAIN', 'physical');
    }

    public static function transit(int $companyId): Warehouse
    {
        return self::systemWarehouse($companyId, 'TRANSIT', 'transit');
    }

    private static function systemWarehouse(int $companyId, string $code, string $kind): Warehouse
    {
        if (! self::inContext($companyId)) {
            throw new AuthorizationException;
        }

        $query = Warehouse::query()->where('company_id', $companyId)->where('code', $code)
            ->where('kind', $kind)->where('is_active', true);
        if ($warehouse = $query->first()) {
            return $warehouse;
        }

        // Companies created after the migration are provisioned on first inventory use.
        // Serialize competing first requests, not ordinary stock lookups.
        DB::transaction(function () use ($companyId) {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $main = Warehouse::firstOrCreate(['company_id' => $companyId, 'code' => 'MAIN'], [
                'name' => __('warehouses.main'), 'kind' => 'physical',
            ]);
            Warehouse::firstOrCreate(['company_id' => $companyId, 'code' => 'TRANSIT'], [
                'name' => __('warehouses.transit'), 'kind' => 'transit',
            ]);
            if ($company->default_warehouse_id === null) {
                $company->forceFill(['default_warehouse_id' => $main->id])->saveQuietly();
            }
        });

        return $query->firstOrFail();
    }

    /** @return Collection<int, Warehouse> */
    public static function visible(Company $company, ?User $user = null): Collection
    {
        return self::allowed($company, 'view', $user)?->orderBy('code')->get() ?? collect();
    }

    public static function can(Company $company, int $warehouseId, string $ability = 'view', ?User $user = null): bool
    {
        return self::allowed($company, $ability, $user)?->whereKey($warehouseId)->exists() ?? false;
    }

    public static function resolve(int $companyId, ?int $warehouseId = null, string $ability = 'view'): Warehouse
    {
        if (! self::inContext($companyId)) {
            throw new AuthorizationException;
        }

        $company = Company::findOrFail($companyId);
        $actor = auth()->user();
        if (app()->bound('current_api_key')) {
            $key = app('current_api_key');
            if ((int) $key->company_id !== $companyId) {
                throw new AuthorizationException;
            }
            $actor = $key->created_by_user_id === null ? null : ($key->createdByUser ?? throw new AuthorizationException);
        }

        // Legacy background posting and company API keys have no individual actor.
        // Preserve single-site stock posting only; never treat a guest request as a member.
        if (! $actor && app()->bound('current_company') && in_array($ability, ['issue', 'receive'], true)
            && (app()->bound('current_api_key') || (app()->runningInConsole() && ! request()->route()))) {
            $main = self::main($companyId);
            if (($warehouseId === null || $warehouseId === $main->id) && ! self::multipleSites($companyId)) {
                return $main;
            }

            throw new AuthorizationException;
        }

        $allowed = self::allowed($company, $ability, $actor);
        if (! $allowed) {
            throw new AuthorizationException;
        }

        if ($warehouseId === null) {
            // A restricted user seeing one site must still choose explicitly in a multi-site company.
            if (self::multipleSites($companyId)) {
                throw ValidationException::withMessages(['warehouse_id' => __('warehouses.required')]);
            }
            $allowed->where('code', 'MAIN');
        } else {
            $allowed->whereKey($warehouseId);
        }

        return $allowed->first() ?? throw new AuthorizationException(__('warehouses.denied'));
    }

    private static function multipleSites(int $companyId): bool
    {
        return Warehouse::query()->where('company_id', $companyId)->where('kind', 'physical')
            ->where('is_active', true)->where('code', '<>', 'MAIN')->exists();
    }

    /**
     * The master also needs to show deactivated sites for reactivation. Transit is never editable.
     *
     * @return Collection<int, Warehouse>
     */
    public static function manageable(Company $company): Collection
    {
        return self::allowed($company, 'manage', master: true)?->orderBy('code')->get() ?? collect();
    }

    public static function canCreate(Company $company): bool
    {
        $membership = auth()->user()?->companyMembership($company);

        return self::inContext($company->id) && $membership && ($membership->role === CompanyRole::Owner
            || ($membership->canAccessSection(Section::Inventory) && $membership->canAccessSection(Section::Settings)
                && ! self::grants($membership)->exists()));
    }

    /** @return Builder<Warehouse>|null */
    private static function allowed(Company $company, string $ability, ?User $user = null, bool $master = false): ?Builder
    {
        if (! self::inContext($company->id) || ! in_array($ability, WarehouseMember::ABILITIES, true)) {
            return null;
        }

        $membership = ($user ?? auth()->user())?->companyMembership($company);
        if (! $membership || ! self::sectionAllows($membership, $ability)) {
            return null;
        }

        if ($company->default_warehouse_id === null) {
            $company->default_warehouse_id = self::main($company->id)->id;
            $company->syncOriginalAttribute('default_warehouse_id');
        }

        $query = Warehouse::query()->where('company_id', $company->id);
        if ($master) {
            $query->whereIn('kind', ['physical', 'quarantine']);
        } else {
            $query->where('kind', 'physical')->where('is_active', true);
        }

        if ($membership->role === CompanyRole::Owner) {
            return $query;
        }

        // Any grant switches this member to an allowlist company-wide, even an
        // all-false row. Inactive sites still count, so disabling a site never broadens access.
        $grants = self::grants($membership);
        if ($grants->exists()) {
            return $query->whereIn('id', $grants->where('can_view', true)->where('can_'.$ability, true)->select('warehouse_id'));
        }

        if ($ability === 'manage' && ! $membership->canAccessSection(Section::Settings)) {
            return null;
        }

        return $query;
    }

    /** @return Builder<WarehouseMember> */
    private static function grants(Membership $membership): Builder
    {
        return WarehouseMember::query()->where('company_id', $membership->company_id)->where('user_id', $membership->user_id);
    }

    private static function sectionAllows(Membership $membership, string $ability): bool
    {
        if ($membership->role === CompanyRole::Owner || $membership->canAccessSection(Section::Inventory)) {
            return true;
        }

        // Keep sales, purchasing and reporting users able to use their own workflows.
        return match ($ability) {
            'view' => $membership->canAccessSection(Section::Customers) || $membership->canAccessSection(Section::Vendors)
                || $membership->canAccessSection(Section::Reports) || $membership->canAccessSection(Section::Lists),
            // Returns and voids move stock in the opposite direction to the original sale or purchase.
            'issue' => $membership->canAccessSection(Section::Customers) || $membership->canAccessSection(Section::Vendors),
            'receive' => $membership->canAccessSection(Section::Vendors) || $membership->canAccessSection(Section::Customers)
                || $membership->canAccessSection(Section::Lists),
            'cost' => $membership->canAccessSection(Section::Reports) || $membership->canAccessSection(Section::Lists),
            default => false,
        };
    }

    private static function inContext(int $companyId): bool
    {
        return ! app()->bound('current_company') || (int) app('current_company')->id === $companyId;
    }
}
