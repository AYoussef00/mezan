<?php

namespace App\Http\Resources\Api\V1;

use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Models\StockTransferLine;
use App\Services\Inventory\StockTransferAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/** @mixin StockTransfer */
final class StockTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'transfer_no' => $this->transfer_no,
            'transfer_date' => $this->transfer_date->toDateString(),
            'from_warehouse_id' => $this->from_warehouse_id,
            'to_warehouse_id' => $this->to_warehouse_id,
            'status' => $this->status, 'version' => $this->version, 'notes' => $this->notes,
            'lines' => $this->lines->map(fn (StockTransferLine $line) => [
                ...$line->only(['id', 'item_id', 'quantity', 'reserved', 'shipped', 'received', 'returned', 'shortage', 'cancelled']),
                'in_transit' => $line->inTransit(),
            ]),
            'events' => $this->whenLoaded('events', function () {
                $cost = StockTransferAccess::allows(app('current_company'), $this->resource, 'cost');

                return $this->events->map(fn (StockTransferEvent $event) => [
                    'id' => $event->id, 'action' => $event->action, 'event_date' => $event->event_date->toDateString(),
                    'posted_at' => $event->posted_at?->toISOString(), 'user_id' => $event->user_id,
                    'shipment_id' => $event->action === 'ship' ? $event->id : $event->shipment_id,
                    'notes' => $event->notes,
                    'lines' => array_map(fn ($detail) => $cost ? $detail : Arr::only($detail, ['item_id', 'quantity']), $event->details),
                    'outstanding' => (object) $event->outstanding(),
                    ...($cost ? ['journal_entry_id' => $event->journal_entry_id] : []),
                ]);
            }),
        ];
    }
}
