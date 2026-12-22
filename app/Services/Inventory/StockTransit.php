<?php

namespace App\Services\Inventory;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class StockTransit
{
    /**
     * Company subledger: one positive open portion per issue layer. Reports must restrict
     * BOTH warehouse IDs to their authorized sites and gate remaining_cents on cost access.
     * The outer query exposes unqualified columns for grouping by item or shipment.
     */
    public static function query(int $companyId, ?string $asOf = null): Builder
    {
        if (app()->bound('current_company') && (int) app('current_company')->id !== $companyId) {
            throw new AuthorizationException;
        }
        $parts = DB::table('stock_shipment_lines as p')
            ->join('stock_transfer_events as s', 's.id', '=', 'p.shipment_id')
            ->join('stock_transfers as t', 't.id', '=', 's.stock_transfer_id')
            ->where('p.company_id', $companyId)->where('s.company_id', $companyId)->where('t.company_id', $companyId)
            ->where('s.action', 'ship')->whereNotNull('s.posted_at')
            ->select([
                'p.id', 'p.company_id', 'p.item_id', 'p.shipment_id', 'p.transit_account_id',
                's.stock_transfer_id', 's.event_date as shipped_on', 't.transfer_no', 't.from_warehouse_id', 't.to_warehouse_id',
            ]);

        if ($asOf === null) {
            $parts->addSelect('p.remaining_qty', 'p.remaining_cents');
        } else {
            $settled = DB::table('stock_shipment_allocations as a')
                ->join('stock_transfer_events as e', 'e.id', '=', 'a.stock_transfer_event_id')
                ->where('a.company_id', $companyId)->where('e.company_id', $companyId)
                ->whereNotNull('e.posted_at')->where('e.event_date', '<=', $asOf)
                ->groupBy('a.stock_shipment_line_id')
                ->selectRaw('a.stock_shipment_line_id, SUM(a.quantity) as qty, SUM(a.cost_cents) as cents');
            $parts->where('s.event_date', '<=', $asOf)
                ->leftJoinSub($settled, 'used', 'used.stock_shipment_line_id', '=', 'p.id')
                ->selectRaw('ROUND(p.quantity - COALESCE(used.qty, 0), 4) as remaining_qty')
                ->selectRaw('p.cost_cents - COALESCE(used.cents, 0) as remaining_cents');
        }

        return DB::query()->fromSub($parts, 'in_transit')->where('remaining_qty', '>', 0);
    }
}
