<?php

namespace App\Http\Resources\Api\V1;

use App\Models\StockAdjustment;
use App\Services\Inventory\StockAdjustmentAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockAdjustment
 */
class StockAdjustmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costSites = $request->attributes->get('adjustment_cost_sites');
        if ($costSites === null) {
            $costSites = StockAdjustmentAccess::warehouses(app('current_company'), 'cost')->pluck('id');
            $request->attributes->set('adjustment_cost_sites', $costSites);
        }

        return [
            'id' => $this->id,
            'adjustment_no' => $this->adjustment_no,
            'adjustment_date' => optional($this->adjustment_date)->toDateString(),
            'reason' => $this->reason->value,
            'notes' => $this->notes,
            'journal_entry_id' => $this->journal_entry_id,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'voided_at' => optional($this->voided_at)->toIso8601String(),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($line) => [
                'id' => $line->id,
                'warehouse_id' => $line->warehouse_id,
                'item_id' => $line->item_id,
                'qty_change' => (string) $line->qty_change,
                'unit_cost_cents' => $this->when($costSites->contains($line->warehouse_id), (int) $line->unit_cost_cents),
                'notes' => $line->notes,
            ])->all()),
        ];
    }
}
