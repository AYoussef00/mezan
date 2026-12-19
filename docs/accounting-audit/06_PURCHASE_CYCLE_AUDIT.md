# Purchase cycle audit

Expected cycle: supplier → purchase request → purchase order → goods receipt → supplier invoice → match → payment → ledger.

Actual cycle: supplier → purchase order → draft bill → post bill (stock and ledger) → bill payment. There is no requisition and no goods-receipt note.

## Supplier management

Vendors are contacts with `is_vendor`. Payment terms, opening balances, and statements exist.

A positive vendor opening balance creates an opening bill: debit Opening Balance Equity, credit Accounts Payable (`PostVendorOpeningBalance`). A negative balance creates an opening vendor credit.

The vendor statement is built from AP journal lines tagged to the contact. Vendor credits are not labelled as vendor credits in the statement document map, so they can appear as journals. Pay-now expenses never hit AP and do not appear on that statement.

## Purchase requests

Missing. No requisition model or route was found.

## Purchase orders

`SavePurchaseOrder` stores a non-posting order. Statuses are open, partial, closed, and cancelled. Partial and closed are derived from billed quantity.

`FulfillPurchaseOrder` creates a draft bill for the quantities entered and refuses more than the outstanding quantity. The purchase-order screen calls this “receive”. Stock does not move until the bill is posted. Billed quantity counts draft bill lines as well as posted ones.

There is no purchase approval workflow and no purchase-price history table. The order price is copied to the bill and can be edited on the draft.

## Goods receipt

Missing as a separate document. Receiving and supplier invoicing are the same bill. A company cannot record goods received and not yet invoiced, so goods-received-not-invoiced accruals are not supported.

## Supplier bills

`BillPoster::post()`:

- Debits the inventory asset for a tracked item, otherwise the line expense account.
- Debits recoverable input VAT.
- Leaves non-recoverable tax on the debit.
- Credits Accounts Payable, or Employee Reimbursements Payable for a reimbursement.
- Receipts stock at `(line subtotal + non-recoverable tax) / quantity`, converted to home currency on a foreign bill.

This is the correct perpetual-inventory pattern for a bill that is also the receipt.

**Gaps**

- No comparison of bill quantity or price to the purchase order. `BillReconciler` settles bill balances already cleared in the ledger. It is not three-way matching.
- Duplicate supplier invoice numbers are a form warning against `vendor_reference`. The user can save anyway. `SaveBill` does not enforce the check.
- Posted bills can be reposted, replacing journal lines and, through the poster path, requiring stock to be reversed and rewritten by that repost implementation. The statutory issue is the same as invoices: posted history changes.

## Supplier payments

`BillPaymentPoster` debits AP for the full payment and credits the bank. Applications update bill paid amounts. An unapplied remainder still debits AP, so a supplier advance is an overpayment on the AP control account rather than a supplier-advance asset.

Batch pay creates one payment per vendor for the applied total.

Foreign payments post realized exchange gain or loss.

## Purchase returns

`VendorCreditPoster` posts the reverse of a bill on the ledger: debit AP, credit the line account, credit recoverable VAT.

The poster does not call the costing service. A search of `VendorCreditPoster.php` for `recordIssue`, `recordReceipt`, and `track_inventory` returns no matches. Returning goods to a supplier therefore:

- reduces AP;
- credits whatever account is on the line, which for a tracked item may be an expense account rather than inventory;
- leaves `qty_on_hand_cached` unchanged.

That breaks both the inventory subledger and, when the line account is not the inventory asset, the inventory control account.

## Expenses and reimbursements

Pay-now expenses debit expense and recoverable VAT and credit the payment account. They do not update inventory.

Employee reimbursements are bills of type reimbursement. If a reimbursement line uses a tracked item, bill posting still receipts stock, because the stock path keys off `track_inventory`.

## Scenario B trace: credit purchase

Expected entries:

1. Goods receipt: debit inventory, credit GRNI.
2. Supplier invoice: debit GRNI, debit input VAT, credit AP. Price difference to purchase-price variance if used.
3. Payment: debit AP, credit bank.

What the code does:

1. Purchase-order fulfillment creates a draft bill. No journal and no stock.
2. Bill post debits inventory, debits input VAT, credits AP, and increases stock.
3. Payment post debits AP and credits bank.

For a company that invoices and receives together, the bill journal is acceptable. The company cannot separate receipt date from invoice date, cannot accrue GRNI, and cannot prove a three-way match.

## Scenario D trace: purchase return

Expected entries: debit AP, credit inventory, reverse input VAT, and reduce quantity.

Actual entries: debit AP, credit the line account, reverse input VAT. Quantity stays on hand. Inventory valuation and the stock report will disagree with the warehouse.

## Purchase-cycle conclusion

Supplier bills, VAT, AP, and payments form a usable payables cycle. The cycle is not a professional procure-to-pay process, and purchase returns are an accounting defect until stock and the inventory asset are reversed together.
