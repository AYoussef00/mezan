<?php

namespace App\Support\Mcp;

use App\Enums\Section;
use App\Mcp\Resources\ItemsResource;
use App\Mcp\Tools\ItemsCatalogTool;
use App\Models\Company;
use App\Models\Item;
use App\Services\Inventory\InventoryLookup;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Renders a company's items/products catalog as plain text for the MCP server.
 * Shared by {@see ItemsResource} and its companion {@see ItemsCatalogTool}.
 * Each line carries the name, SKU, default price, inventory state, and the
 * numeric API id (see {@see ApiIdNote}).
 */
class ItemsPresenter
{
    public function render(Company $company): string
    {
        // The MCP section middleware checks OAuth users; also check the
        // creator of a personal key before disclosing the catalogue.
        if (app()->bound('current_api_key')) {
            $key = app('current_api_key');
            $actor = $key->createdByUser;
            if ((int) $key->company_id !== $company->id || ! $key->hasAbility('inventory:read')
                || ($key->created_by_user_id !== null && ! $actor?->canAccessSection($company, Section::Lists)
                    && ! $actor?->canAccessSection($company, Section::Inventory))) {
                return 'You do not have access to the items catalogue.';
            }
        }
        $items = Item::query()->where('company_id', $company->id)->orderBy('name')->get();

        if ($items->isEmpty()) {
            return "{$company->name} has no items.";
        }

        $quantities = null;
        try {
            $lookup = InventoryLookup::forMcp($company);
            if ($lookup->warehouses->isNotEmpty()) {
                $quantities = $lookup->onHandByItem();
            }
        } catch (AuthorizationException) {
            // Lists-only readers may use the catalogue, not the inventory figures.
        }

        $lines = [
            "Items / products for {$company->name} ({$items->count()}):",
            ApiIdNote::for('item_id'),
            '',
        ];

        foreach ($items as $item) {
            $sku = filled($item->sku) ? " [{$item->sku}]" : '';
            $price = Money::fromCents((int) $item->default_price_cents, $company->currency_code)->format();
            $inactive = $item->is_active ? '' : ' (inactive)';

            $line = "• {$item->name}{$sku}: {$price}{$inactive}";

            if ($item->track_inventory) {
                $line .= ' — inventory-tracked';
                if ($quantities !== null) {
                    $line .= ', '.(float) $quantities->get($item->id, 0).' on hand across visible warehouses';
                }
            }

            $lines[] = $line." (API id {$item->id})";
        }

        return implode("\n", $lines);
    }
}
