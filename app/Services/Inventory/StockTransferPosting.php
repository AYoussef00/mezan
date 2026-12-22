<?php

namespace App\Services\Inventory;

use App\Enums\CostingMethod;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\StockShipmentLine;
use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Models\StockTransferLine;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Runs only inside the action's transaction, with the transfer, lines and items locked. */
final class StockTransferPosting
{
    public function __construct(
        private readonly InventoryCostingFactory $factory,
        private readonly StockTransferLedger $ledger,
    ) {}

    /**
     * @param  array<int, string>  $quantities  Base quantities keyed by item ID.
     * @return array{array, ?JournalEntry}
     */
    public function post(Company $company, StockTransfer $transfer, StockTransferEvent $event, array $quantities): array
    {
        $costing = $this->factory->for($company);
        $nets = $details = [];
        $direct = $event->action === 'direct';
        $dispatch = $direct || $event->action === 'ship';
        $transit = $event->action === 'ship' ? $this->ledger->transitAccount($company) : null;
        $shipmentId = $dispatch ? $event->id : $event->shipment_id;

        foreach ($transfer->lines as $line) {
            if (! isset($quantities[$line->item_id])) {
                continue;
            }
            $qty = $quantities[$line->item_id];
            $item = $line->item;
            $movements = [];

            if ($dispatch) {
                [$cents, $issueId] = $this->dispatch($company, $transfer, $event, $line, $costing, $qty, $transit);
                $movements[] = $issueId;
            }
            if ($event->action !== 'ship') {
                $parts = StockShipmentLine::where('company_id', $company->id)
                    ->where('shipment_id', $shipmentId)->where('stock_transfer_line_id', $line->id)
                    ->where('item_id', $item->id)->where('remaining_qty', '>', 0)
                    ->orderBy('id')->lockForUpdate()->get();
                $remaining = $qty;
                $cents = 0;
                foreach ($parts as $part) {
                    if (bccomp($remaining, '0', 4) === 0) {
                        break;
                    }
                    $take = bccomp($part->remaining_qty, $remaining, 4) < 0 ? $part->remaining_qty : $remaining;
                    $slice = $part->costFor($take);
                    $movementId = $this->allocate($transfer, $event, $line, $part, $costing, $take, $slice);
                    if ($movementId !== null) {
                        $movements[] = $movementId;
                    }
                    $remaining = bcsub($remaining, $take, 4);
                    $cents += $slice;
                    $transit = $part->transit_account_id;
                }
                if (bccomp($remaining, '0', 4) !== 0) {
                    throw ValidationException::withMessages(['lines' => __('stock_transfers.over_receipt', ['item' => $item->name])]);
                }
                $field = match ($event->action) {
                    'return' => 'returned',
                    'shortage' => 'shortage',
                    default => 'received',
                };
                $line->$field = bcadd($line->$field, $qty, 4);
            }

            $line->save();
            if (! $direct && $cents > 0) {
                [$debit, $credit] = $this->ledger->accounts($company, $item, $event->action, $transit);
                $nets[$debit] = ($nets[$debit] ?? 0) + $cents;
                $nets[$credit] = ($nets[$credit] ?? 0) - $cents;
            }
            $details[] = ['item_id' => $item->id, 'quantity' => $qty, 'cost_cents' => $cents, 'movement_ids' => $movements];
        }

        return [$details, $this->ledger->post($company, $transfer, $event, $nets)];
    }

    private function dispatch(
        Company $company, StockTransfer $transfer, StockTransferEvent $event, StockTransferLine $line,
        InventoryCostingService $costing, string $qty, ?int $transit,
    ): array {
        if (bccomp($qty, $line->reserved, 4) > 0) {
            throw ValidationException::withMessages(['lines' => __('stock_transfers.over_ship', ['item' => $line->item->name])]);
        }

        WarehouseStock::release($line->item, $transfer->from_warehouse_id, $qty);
        $result = $costing->recordIssue($line->item, $qty, MovementContext::for(
            $event->event_date, StockTransferEvent::class, $event->id, $line->id,
            notes: $transfer->transfer_no, warehouseId: $transfer->from_warehouse_id,
        ));
        $issue = $result['movement'];
        $portions = $company->costing_method === CostingMethod::Fifo
            ? $issue->consumed_layers
            : [['qty' => $qty, 'unit_cost_cents' => $issue->unit_cost_cents, 'cost_cents' => $result['cost_cents']]];

        $sum = '0';
        $total = 0;
        foreach ($portions ?? [] as $part) {
            if (bccomp((string) $part['qty'], '0', 4) <= 0 || $part['cost_cents'] < 0) {
                throw new LogicException('Invalid shipment layer quantity or cost.');
            }
            $sum = bcadd($sum, (string) $part['qty'], 4);
            $total += $part['cost_cents'];
            $event->shipmentLines()->create([
                'company_id' => $company->id, 'stock_transfer_line_id' => $line->id,
                'item_id' => $line->item_id, 'issue_movement_id' => $issue->id,
                'source_layer_id' => $part['layer_id'] ?? null, 'transit_account_id' => $transit,
                'quantity' => $part['qty'], 'remaining_qty' => $part['qty'],
                'unit_cost_cents' => $part['unit_cost_cents'],
                'cost_cents' => $part['cost_cents'], 'remaining_cents' => $part['cost_cents'],
            ]);
        }
        if (bccomp($sum, $qty, 4) !== 0 || $total !== $result['cost_cents']) {
            throw new LogicException('Shipment portions disagree with the stock issue.');
        }
        $line->reserved = bcsub($line->reserved, $qty, 4);
        $line->shipped = bcadd($line->shipped, $qty, 4);

        return [$total, $issue->id];
    }

    private function allocate(
        StockTransfer $transfer, StockTransferEvent $event, StockTransferLine $line,
        StockShipmentLine $part, InventoryCostingService $costing, string $qty, int $cents,
    ): ?int {
        $movement = null;
        if ($event->action !== 'shortage') {
            $warehouse = $event->action === 'return' ? $transfer->from_warehouse_id : $transfer->to_warehouse_id;
            $movement = $costing->recordReceipt($line->item, $qty, $part->unit_cost_cents, MovementContext::for(
                $event->event_date, StockTransferEvent::class, $event->id, $line->id,
                notes: $transfer->transfer_no, warehouseId: $warehouse, totalCostCents: $cents,
            ));
            if ($movement->total_cost_cents !== $cents) {
                throw new LogicException('Receipt value disagrees with the shipment allocation.');
            }
        }
        $part->allocations()->create([
            'company_id' => $transfer->company_id, 'stock_transfer_event_id' => $event->id,
            'receipt_movement_id' => $movement?->id, 'quantity' => $qty, 'cost_cents' => $cents,
        ]);
        $part->remaining_qty = bcsub($part->remaining_qty, $qty, 4);
        $part->remaining_cents -= $cents;
        $part->save();

        return $movement?->id;
    }
}
