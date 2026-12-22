<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Item
 */
class ItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $quantity = $this->resource->visible_qty ?? null;
        $value = $this->resource->visible_value_cents ?? null;
        $reserved = $this->resource->visible_reserved ?? null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'sku' => $this->sku,
            'base_unit' => $this->baseUnitName(),
            'units' => $this->units->map(fn ($unit) => [
                'id' => $unit->id, 'name' => $unit->name, 'factor' => $unit->factor, 'is_base' => $unit->is_base,
            ]),
            'barcodes' => $this->barcodes->map(fn ($barcode) => [
                'id' => $barcode->id, 'code' => $barcode->code, 'type' => $barcode->type,
                'unit' => $barcode->unit->name, 'quantity' => $barcode->unit->factor, 'is_active' => $barcode->is_active,
            ]),
            'description' => $this->description,
            'income_account_id' => $this->income_account_id,
            'expense_account_id' => $this->expense_account_id,
            'default_tax_code_id' => $this->default_tax_code_id,
            'default_secondary_tax_code_id' => $this->default_secondary_tax_code_id,
            'default_price_cents' => (int) $this->default_price_cents,
            'track_inventory' => (bool) $this->track_inventory,
            'inventory_asset_account_id' => $this->inventory_asset_account_id,
            'cogs_account_id' => $this->cogs_account_id,
            'reorder_point' => $this->reorder_point !== null ? (string) $this->reorder_point : null,
            'qty_on_hand' => $quantity === null ? null : number_format((float) $quantity, 4, '.', ''),
            'qty_reserved' => $reserved === null ? null : number_format((float) $reserved, 4, '.', ''),
            'unit_cost_cents' => $value === null ? null : ((float) $quantity === 0.0 ? 0 : (int) round($value / $quantity)),
            'is_active' => (bool) $this->is_active,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
