<?php

namespace App\Mcp\Tools;

use App\Enums\Section;
use App\Mcp\Concerns\AnswersBusinessQuestions;
use App\Models\Item;
use App\Services\Inventory\InventoryLookup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class InventoryStatusTool extends Tool
{
    use AnswersBusinessQuestions;

    protected string $title = 'Inventory status';

    protected string $description = 'Read stock by visible warehouse: on hand, reserved, available, incoming in transit, and reorder point. Set low_only for available quantities at or below reorder point. In-transit quantities require visibility of both sites and are not available stock.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAbility('inventory:read')) {
            return $denied;
        }

        if ($denied = $this->requireSection(Section::Inventory)) {
            return $denied;
        }

        $lowOnly = (bool) $request->get('low_only', false);

        $warehouse = $request->get('warehouse_id');
        $search = $request->get('search', '');
        if (($warehouse !== null && (! is_int($warehouse) || $warehouse < 1)) || ! is_string($search) || mb_strlen($search) > 120) {
            return Response::error('Provide a positive integer warehouse_id and a search of at most 120 characters.');
        }
        try {
            $lookup = InventoryLookup::forMcp($this->company());
            if ($lookup->warehouses->isEmpty()) {
                throw new AuthorizationException;
            }
            $items = $lookup->balances($warehouse, trim($search))->orderBy('site.code')->orderBy('items.name')->get()
                ->map(fn (Item $row) => $lookup->describe($row, includeCost: true));
        } catch (AuthorizationException) {
            return Response::error('You do not have access to inventory for this warehouse.');
        }

        $lowCount = $items->where('below_reorder', true)->count();

        if ($lowOnly) {
            $items = $items->where('below_reorder', true)->values();
        }

        if ($items->isEmpty()) {
            $message = $lowOnly
                ? "No inventory-tracked items are at or below their reorder point for {$this->company()->name}."
                : "{$this->company()->name} has no inventory-tracked items matching this selection.";

            return Response::text($message);
        }

        $heading = $lowOnly
            ? "Inventory items at or below their reorder point for {$this->company()->name} ({$items->count()}):"
            : "Inventory status for {$this->company()->name} ({$lowCount} of {$items->count()} item(s) at or below reorder point):";

        $lines = [$heading, ''];

        foreach ($items as $item) {
            $qty = (float) $item['on_hand'];
            $reorder = $item['reorder_point'];
            $sku = $item['sku'] !== null && $item['sku'] !== '' ? " [{$item['sku']}]" : '';

            $reorderLabel = $reorder !== null
                ? 'reorder at '.(float) $reorder
                : 'no reorder point';

            $flag = $item['below_reorder'] ? ' — REORDER' : '';

            $cost = isset($item['value_cents']) ? ', stock value '.$this->money($item['value_cents']) : '';
            $lines[] = "• {$item['warehouse_name']} [{$item['warehouse_code']}, warehouse_id {$item['warehouse_id']}] — "
                ."{$item['name']}{$sku}: {$qty} on hand, {$item['reserved']} reserved, {$item['available']} available, "
                ."{$item['in_transit']} incoming in transit, {$reorderLabel}{$cost}{$flag}";
        }

        if (! $lowOnly && $lowCount === 0) {
            $lines[] = '';
            $lines[] = 'No restock alerts for this selection.';
        }

        return Response::text(implode("\n", $lines));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'warehouse_id' => $schema->integer()->description('Limit to one visible warehouse by its numeric ID.'),
            'search' => $schema->string()->description('Item name, SKU, exact barcode, warehouse name or code.'),
            'low_only' => $schema->boolean()
                ->description('When true, list only items at or below their reorder point (default false, which lists every inventory-tracked item).'),
        ];
    }
}
