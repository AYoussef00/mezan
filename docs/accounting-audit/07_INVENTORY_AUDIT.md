# Inventory and warehouse audit

## Verdict

The product has perpetual inventory for a single stock pool per company. FIFO and weighted average both update quantity and cost, and a sale posts COGS. It is not a warehouse system, and two accounting defects make the inventory figure unsafe: purchase returns do not move stock, and the valuation report ignores weighted-average balances.

## Product master

| Capability | Status | Evidence |
|---|---|---|
| Items, services, non-inventory, other charges | Implemented | `app/Enums/ItemType.php` |
| Categories | Implemented | `ItemCategory`, settings list |
| SKU | Implemented | `items.sku` |
| Inventory tracking flag, COGS account, inventory account, reorder point | Implemented | inventory columns on `items` |
| Bundles | Partial | `ItemType::Bundle` and `ItemComponent` are saved by `SaveItem`. The enum comment says a bundle is expanded on a sale. No invoice or posting code reads `ItemComponent`. |
| Barcodes, variants, images as an inventory attribute set | Missing | No barcode or variant model |
| Units of measure and conversion | Missing | `show_unit_column` only shows or hides unit price on invoices |

## Warehouses

Missing. `Location` is a reporting dimension with a name and active flag, the same shape as `Classification`. Stock movements and layers have no location, warehouse, or bin column. `InventoryReportBuilder` states that stock movements carry no class or location, so inventory by location is out of scope.

`Transfer` is a bank or account transfer (`from_account_id`, `to_account_id`). It is not a stock transfer.

## Costing

`CostingMethod` is weighted average or FIFO. The company method locks after the first stock movement (`Company` costing lock).

**FIFO:** a receipt writes a `stock_layers` row. An issue consumes the oldest layers.

**Weighted average:** a receipt recomputes

`new_avg = (qty * old_avg + receipt_qty * receipt_cost) / new_qty`

and stores the result on `unit_cost_cents_cached`. An issue costs `round(issue_qty * current_avg)`. Weighted average does not write layers (`WeightedAverageCostingService`).

Negative stock is blocked in both services with `InsufficientStockException`. There is no company setting to allow negative inventory.

## When quantity and the ledger move

| Event | Quantity | Ledger |
|---|---|---|
| Purchase-order fulfill | No change | No journal |
| Bill post | Receipt | Debit inventory, credit AP |
| Sales-order fulfill | No change | No journal |
| Invoice or sales-receipt post | Issue | Debit COGS, credit inventory |
| Credit memo post | Receipt at current cached unit cost | Debit inventory, credit COGS |
| Vendor credit post | No change | Credits the line account |
| Stock adjustment post | Receipt or issue | Inventory against opening equity or COGS |
| Expense | No change | Expense only |

Invoice posting checks stock before issuing. A draft invoice does not reserve stock, so two drafts can both be prepared against the same units. The second post fails if the first has already consumed the quantity.

## Sales returns

`CreditMemoPoster::writeInventoryReturns()` receives stock at the item’s current cached unit cost. Under FIFO, a new layer is created at that average, which is not the cost of the layers originally issued. Under weighted average, the return changes the average if the current cache differs from the cost at the time of sale. The correct return cost is the cost of the original issue, identified from the source invoice movement.

## Purchase returns

Vendor credits do not issue stock. See the purchase audit. After a return, quantity on hand is overstated and the inventory asset may not be credited.

## Adjustments and counts

Stock adjustments exist, with reasons including opening balance, shrinkage, damage, recount, and write-off. An increase debits inventory. A decrease credits inventory at issue cost and is blocked if stock is short. Void reverses the journal and the movements.

There is no stock-count document. A search of `app/` for stock count or physical count found no implementation. A recount is a manual adjustment, not a counted-versus-book worksheet with a freeze.

## Valuation reports

Stock status reads `qty_on_hand_cached` and is usable for both costing methods.

Valuation sums remaining `stock_layers`:

```56:63:app/Services/Reporting/InventoryReportBuilder.php
    public function valuationSummary(Company $company): array
    {
        $layers = DB::table('stock_layers')
            ->where('company_id', $company->id)
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(qty_remaining) as qty, SUM(qty_remaining * unit_cost_cents) as value')
```

The class comment calls layers “the authoritative current inventory value.” That is true only for FIFO. A weighted-average company can show zero valuation quantity and value while items have on-hand quantity and the inventory asset has a balance.

Historical valuation is explicitly deferred. There is no inventory-to-GL reconciliation report that compares the valuation total with the inventory asset account.

## Scenario F: inventory adjustment

A quantity decrease posts debit COGS or the chosen counter account and credit inventory, and reduces stock. That pattern is acceptable for shrinkage. A physical count process, variance approval, and warehouse-level count are missing.

## Inventory conclusion

A single-location trader using FIFO, with no purchase returns, can keep quantity and COGS in the ledger. A Saudi trading company using weighted average, returns, or more than one warehouse cannot treat the inventory reports as reliable without manual reconciliation to the inventory asset account.
