# Sales cycle audit

Expected cycle: customer → quotation → sales order → delivery → tax invoice → payment → reconciliation → ledger.

Actual cycle: customer → estimate → sales order → draft invoice → post invoice (stock and ledger) → receipt. Delivery is not a document. Stock leaves when the invoice or sales receipt posts.

## Customer management

Customers are `Contact` rows with `is_customer`.

| Capability | Status | Evidence |
|---|---|---|
| Profile, billing and shipping address | Implemented | `app/Models/Contact.php` |
| Payment terms | Implemented | `default_terms_id` |
| Credit limit | Partial | `credit_limit_cents` is stored. The invoice form warns and still allows the invoice (`resources/views/pages/invoices/⚡form.blade.php`). |
| National address | Partial | Billing district, street, building number, and additional number exist. Shipping address does not carry the same fields. ZATCA XML does not read them. |
| Opening balance | Implemented | `PostCustomerOpeningBalance` posts a draft opening invoice: debit AR, credit Opening Balance Equity. |
| Statement and history | Implemented | Customer statement routes and `CustomerStatementBuilder`. |
| Attachments | Implemented | Morph attachments on the contact. |
| Portal | Implemented | Magic-link portal: dashboard, statement, pay, invoice PDF. |
| Categories | Missing | No customer category table. |
| Sub-customers | Implemented | `parent_id` on contacts. |

## Quotations

`Estimate` statuses are pending, accepted, rejected, converted, and expired. Expiry is computed from `expires_on` while the estimate is pending.

Accept and reject are status changes. That is not an approval workflow.

`ConvertEstimateToInvoice` and `ConvertEstimateToSalesOrder` copy every line and mark the estimate converted. Partial conversion is not implemented. PDF print exists. Estimates do not post journals.

## Sales orders

Statuses are open, partial, closed, and cancelled. Partial and closed are derived from linked invoices.

`FulfillSalesOrder` creates one draft invoice for the requested quantities, up to the uninvoiced quantity. It does not post and does not move stock. `SalesOrderLine::qtyBackordered()` is ordered minus invoiced. There is no stock reservation.

Cancellation is a status change. Ship date, ship via, FOB, and tracking number are header text, not a goods issue.

## Delivery notes

Missing. No delivery-note model, route, or poster was found. Inventory is issued in `InvoicePoster::writeCogsAndIssues` and `SalesReceiptPoster`.

## Invoices

Draft invoices are numbered with prefix `INV`. Posting is a separate action.

**Journal on post** (`InvoicePoster`):

- Debit Accounts Receivable for the home-currency total.
- Debit Sales Discounts when a document discount exists.
- Credit income accounts for line amounts.
- Credit VAT payable by tax agency.
- For tracked items: debit COGS and credit Inventory at the costing method’s issue cost.
- Insufficient stock blocks the post.

Statuses after post are posted, partial, paid, or void. Void refuses an invoice that still has payments and reverses the journal.

Also implemented: line discounts, document discounts, recurring invoices, multi-currency with a locked rate, public invoice link, PDF, and payment reminders.

**Control gaps**

- A posted invoice can be edited and reposted. The journal lines are replaced. `repost()` does not call `queueZatcaSubmission()`.
- Credit limit does not block posting.
- No invoice approval workflow.
- No debit note.
- ZATCA is queued after post for Saudi invoices when the global ZATCA flag is on. The company-level enabled flag is not checked at queue time; the submission service decides later.

## Sales receipts

Cash sales debit the deposit account, credit income and VAT, and issue stock. They do not use AR.

`SalesReceiptPoster` contains no ZATCA call. A Saudi cash sale recorded as a sales receipt does not receive a UUID, QR submission, reporting, or clearance.

## Customer payments

`ReceiptPoster` posts:

- Positive receipt: debit deposit account, credit AR.
- Negative refund: the opposite.

Applied amounts update invoice `amount_paid_cents`. An amount greater than the applications remains an AR credit on the customer. Auto-apply can consume that credit on a later invoice without a second journal, because the cash was already credited to AR.

Foreign receipts clear each invoice at that invoice’s locked rate and post the residual to exchange gain or loss.

Refunds use `RecordCustomerRefund`: a negative receipt, or a draft cheque that the user posts later.

## Credit memos

Posting debits income and VAT payable and credits AR. Tracked items are received back into stock at `unit_cost_cents_cached`, and COGS is credited for that amount. The original issue cost is not retrieved from the source invoice’s stock movement.

A source invoice link is optional. ZATCA credit-note XML adds a billing reference only when that link exists.

Cash refund of a credit memo is a separate refund document.

## Debit notes

Missing. `ZatcaDocumentType` covers tax invoices (388) and credit notes (381) only.

## Scenario A trace: credit sale

Expected professional entries for a VAT-exclusive credit sale of tracked goods:

1. Delivery: optional, depending on policy. If delivery precedes invoice, debit a goods-issued clearing account and credit inventory, or reserve stock.
2. Invoice: debit AR, credit revenue, credit output VAT; debit COGS, credit inventory.
3. Partial receipt: debit bank, credit AR.
4. Final receipt: debit bank, credit AR.

What the code does:

1. Sales-order fulfillment creates a draft invoice. No stock movement.
2. Invoice post performs step 2, including COGS, and blocks if stock is short.
3. Receipt post performs steps 3 and 4.
4. Customer balance is the AR control activity tagged to the contact.

The revenue, VAT, AR, and cash entries are the correct pattern. The missing delivery document means stock and revenue are recognized together at invoice post. That is acceptable for a simple trading company only if invoice date and delivery date are the same. It is not acceptable where goods leave before invoicing.

## Sales-cycle conclusion

The commercial documents needed to invoice and collect are present, and the invoice journal pattern is correct. The cycle is not complete for warehouse businesses, ZATCA debit notes, enforced credit control, or immutable issued invoices.
