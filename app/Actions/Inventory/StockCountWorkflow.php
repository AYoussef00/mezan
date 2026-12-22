<?php

namespace App\Actions\Inventory;

use App\Enums\Section;
use App\Enums\StockAdjustmentReason;
use App\Models\Item;
use App\Models\StockCount;
use App\Models\User;
use App\Services\Inventory\StockAdjustmentAccess;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Inventory\WarehouseStock;
use App\Services\Posting\StockAdjustmentPoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class StockCountWorkflow
{
    public function __construct(
        private SaveStockAdjustment $saveAdjustment,
        private StockAdjustmentPoster $poster,
    ) {}

    // A personal API key represents its creator, not a distinct approver.
    public function actor(): User
    {
        $company = app('current_company');
        $actor = StockAdjustmentAccess::actor($company);
        if (! $actor?->companyMembership($company)?->canAccessSection(Section::Inventory)) {
            throw new AuthorizationException;
        }

        return $actor;
    }

    public function visible(): Builder
    {
        $company = app('current_company');
        $warehouses = WarehouseAccess::visible($company, $this->actor());

        return StockCount::query()->where('company_id', $company->id)
            ->whereIn('warehouse_id', $warehouses->pluck('id'));
    }

    public function canReview(StockCount $count): bool
    {
        $actor = $this->actor();

        return $count->status !== 'draft' && (int) $count->counted_by_user_id !== $actor->id
            && WarehouseAccess::can(app('current_company'), $count->warehouse_id, 'approve', $actor);
    }

    /** @param list<int> $itemIds */
    public function start(int $warehouseId, array $itemIds): StockCount
    {
        $actor = $this->actor();
        $company = app('current_company');
        if (! WarehouseAccess::can($company, $warehouseId, 'count', $actor)) {
            throw new AuthorizationException;
        }
        Validator::make(['item_ids' => $itemIds], [
            'item_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'item_ids.*' => ['integer', 'min:1', 'distinct'],
        ])->validate();

        return DB::transaction(function () use ($actor, $warehouseId, $itemIds) {
            $items = $this->items($itemIds);
            $count = StockCount::create([
                'warehouse_id' => $warehouseId,
                'counted_by_user_id' => $actor->id,
                'status' => 'draft',
                'revision' => 1,
            ]);
            foreach ($items as $item) {
                $balance = WarehouseStock::lock($item, $warehouseId);
                $count->lines()->create([
                    'item_id' => $item->id,
                    'snapshot_qty' => $balance->on_hand,
                    'snapshot_version' => $balance->version,
                ]);
            }

            return $count->load('lines');
        });
    }

    /** @param list<array{item_id: int, counted_qty: string|int|null}> $lines */
    public function record(int $id, int $revision, array $lines, bool $submit = false): StockCount
    {
        return DB::transaction(function () use ($id, $revision, $lines, $submit) {
            $count = $this->lock($id, $revision, ['draft']);
            Validator::make(compact('lines'), [
                'lines' => ['array', 'max:1000'],
                'lines.*.item_id' => ['required', 'integer', 'distinct'],
                'lines.*.counted_qty' => ['present', 'nullable', 'numeric', 'regex:/^\d{1,10}(\.\d{1,4})?$/D'],
            ])->validate();
            $byItem = $count->lines->keyBy('item_id');
            foreach ($lines as $input) {
                $line = $byItem->get((int) $input['item_id']) ?? $this->fail('invalid_items');
                $line->update(['counted_qty' => $input['counted_qty'] === '' ? null : $input['counted_qty']]);
            }
            if ($submit) {
                $this->checkBalances($count);
                $count->fill(['status' => 'submitted', 'submitted_at' => now()]);
            }
            $count->revision++;
            $count->save();

            return $count;
        });
    }

    public function recount(int $id, int $revision): StockCount
    {
        return DB::transaction(function () use ($id, $revision) {
            $count = $this->lock($id, $revision, ['draft', 'submitted']);
            $items = $this->items($count->lines->pluck('item_id')->all());
            foreach ($count->lines as $line) {
                $balance = WarehouseStock::lock($items[$line->item_id], $count->warehouse_id);
                $line->update([
                    'snapshot_qty' => $balance->on_hand,
                    'snapshot_version' => $balance->version,
                    'counted_qty' => null,
                ]);
            }
            $count->update(['status' => 'draft', 'submitted_at' => null, 'revision' => $revision + 1]);

            return $count;
        });
    }

    /** @param array<int, int|null> $unitCosts Optional surplus unit cost in cents, keyed by item ID. */
    public function approve(int $id, int $revision, ?string $reason = null, array $unitCosts = []): StockCount
    {
        return DB::transaction(function () use ($id, $revision, $reason, $unitCosts) {
            $count = $this->lock($id, $revision, ['submitted'], true);
            $company = app('current_company');
            Validator::make(compact('reason', 'unitCosts'), [
                'reason' => ['nullable', 'string', 'max:1000'],
                'unitCosts' => ['array', 'max:1000'],
                'unitCosts.*' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
            ])->validate();
            if ($unitCosts && ! WarehouseAccess::can($company, $count->warehouse_id, 'cost', $this->actor())) {
                throw new AuthorizationException;
            }

            $reason = trim((string) $reason);
            $balances = $this->checkBalances($count);
            $changes = [];
            foreach ($count->lines as $line) {
                $variance = $line->variance();
                $sign = bccomp($variance, '0', 4);
                if ($sign === 0) {
                    continue;
                }
                if ($reason === '') {
                    $this->fail('reason_required');
                }
                $balance = $balances[$line->item_id];
                if (bccomp($line->counted_qty, (string) $balance->reserved, 4) < 0) {
                    $this->fail('reserved');
                }
                $unitCost = 0;
                if ($sign > 0) {
                    $unitCost = $unitCosts[$line->item_id] ?? null;
                    if (! $unitCost && bccomp($balance->on_hand, '0', 4) > 0) {
                        $unitCost = (int) round($balance->value_cents / (float) $balance->on_hand);
                    }
                    if ($unitCost < 1) {
                        $this->fail('cost_required');
                    }
                }
                $changes[] = [
                    'item_id' => $line->item_id,
                    'warehouse_id' => $count->warehouse_id,
                    'qty_change' => $variance,
                    'unit_cost_cents' => $unitCost,
                ];
            }

            $adjustment = null;
            if ($changes) {
                $adjustment = $this->saveAdjustment->handle([
                    'adjustment_date' => $company->currentDateTime()->toDateString(),
                    'reason' => StockAdjustmentReason::Recount->value,
                    'notes' => __('stock_counts.reference', ['id' => $count->id]).': '.$reason,
                    'lines' => $changes,
                ]);
                $this->poster->post($adjustment);
            }
            $count->update([
                'status' => $adjustment ? 'posted' : 'completed',
                'approved_at' => now(),
                'approved_by_user_id' => $this->actor()->id,
                'stock_adjustment_id' => $adjustment?->id,
                'reason' => $reason !== '' ? $reason : null,
                'revision' => $revision + 1,
            ]);

            return $count;
        });
    }

    private function lock(int $id, int $revision, array $statuses, bool $approval = false): StockCount
    {
        $count = $this->visible()->lockForUpdate()->findOrFail($id);
        if ($approval) {
            if (! $this->canReview($count)) {
                throw new AuthorizationException(__('stock_counts.separate'));
            }
        } elseif ((int) $count->counted_by_user_id !== $this->actor()->id
            || ! WarehouseAccess::can(app('current_company'), $count->warehouse_id, 'count', $this->actor())) {
            throw new AuthorizationException;
        }
        if ($count->revision !== $revision || ! in_array($count->status, $statuses, true) || $count->approved_at) {
            throw ValidationException::withMessages(['count' => __('stock_counts.conflict')])->status(409);
        }
        $count->setRelation('lines', $count->lines()->lockForUpdate()->get());

        return $count;
    }

    private function items(array $ids): Collection
    {
        $items = Item::where('company_id', app('current_company')->id)
            ->where('is_active', true)->where('track_inventory', true)
            ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($items->isEmpty() || $items->count() !== count($ids)) {
            $this->fail('invalid_items');
        }

        return $items;
    }

    private function checkBalances(StockCount $count): array
    {
        $items = $this->items($count->lines->pluck('item_id')->all());
        $balances = [];
        foreach ($count->lines as $line) {
            if ($line->counted_qty === null) {
                $this->fail('missing');
            }
            $balance = WarehouseStock::lock($items[$line->item_id], $count->warehouse_id);
            if ($line->snapshot_version !== (int) $balance->version
                || bccomp($line->snapshot_qty, (string) $balance->on_hand, 4) !== 0) {
                $this->fail('stale');
            }
            $balances[$line->item_id] = $balance;
        }

        return $balances;
    }

    private function fail(string $key): never
    {
        throw ValidationException::withMessages(['count' => __('stock_counts.'.$key)]);
    }
}
