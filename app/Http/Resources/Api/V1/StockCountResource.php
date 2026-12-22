<?php

namespace App\Http\Resources\Api\V1;

use App\Actions\Inventory\StockCountWorkflow;
use App\Models\StockCount;
use App\Models\StockCountLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockCount */
class StockCountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $review = $this->relationLoaded('lines') && app(StockCountWorkflow::class)->canReview($this->resource);

        return [
            'id' => $this->id,
            'warehouse_id' => $this->warehouse_id,
            'status' => $this->status,
            'revision' => $this->revision,
            'counted_by_user_id' => $this->counted_by_user_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_by_user_id' => $this->approved_by_user_id,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'stock_adjustment_id' => $this->stock_adjustment_id,
            'reason' => $this->reason,
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn (StockCountLine $line) => [
                'item_id' => $line->item_id,
                'counted_qty' => $line->counted_qty,
                ...($review ? [
                    'snapshot_qty' => $line->snapshot_qty,
                    'snapshot_version' => $line->snapshot_version,
                    'variance' => $line->variance(),
                ] : []),
            ])->all()),
        ];
    }
}
