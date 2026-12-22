<?php

namespace App\Services\Inventory;

use App\Enums\Section;
use App\Models\Company;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class StockTransferAccess
{
    /** Multi-site operations always require an attributable company member. */
    public static function actor(Company $company): User
    {
        $user = auth()->user();
        if (app()->bound('current_api_key')) {
            $key = app('current_api_key');
            $user = (int) $key->company_id === (int) $company->id ? $key->createdByUser : null;
        }
        if (! $user instanceof User || ! $user->companyMembership($company)?->canAccessSection(Section::Inventory)) {
            throw new AuthorizationException;
        }

        return $user;
    }

    public static function allows(Company $company, StockTransfer $transfer, string $action): bool
    {
        return self::permissions($company, $transfer, [$action])[$action];
    }

    public static function permissions(Company $company, StockTransfer $transfer, array $actions): array
    {
        $actor = self::actor($company);
        $checks = $result = [];
        $can = function (int $warehouse, string $ability) use ($company, $actor, &$checks): bool {
            return $checks[$warehouse][$ability] ??= WarehouseAccess::can($company, $warehouse, $ability, $actor);
        };
        $from = fn (string $ability) => $can($transfer->from_warehouse_id, $ability);
        $to = fn (string $ability) => $can($transfer->to_warehouse_id, $ability);
        foreach ($actions as $action) {
            $result[$action] = (int) $transfer->company_id === (int) $company->id && match ($action) {
                'create', 'update', 'ship' => $from('issue') && $to('view'),
                'approve', 'shortage' => $from('approve') && $to('view'),
                'cancel' => $from($transfer->status === 'draft' ? 'issue' : 'approve') && $to('view'),
                'direct' => $from('issue') && $to('receive') && ($transfer->status !== 'draft' || $from('approve')),
                'receive' => $from('view') && $to('receive'),
                'return' => $from('approve') && $from('receive') && $to('view'),
                'cost' => $from('cost') && $to('cost'),
                default => false,
            };
        }

        return $result;
    }
}
