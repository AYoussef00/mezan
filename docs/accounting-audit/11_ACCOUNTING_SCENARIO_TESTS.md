# Accounting scenario tests

These scenarios were traced through the posting code. They were not executed against a live company database in this audit. “Actual” means the journal and stock effect the code is written to produce.

Amounts below are illustrative. SAR uses two decimal places, which matches the integer-cent design.

## Scenario A — Credit sale

**Steps:** customer, quotation, sales order, delivery, tax invoice, partial payment, final payment, customer reconciliation.

**Expected entries** for a standard-rated sale of 10 units at SAR 100, VAT 15%, cost SAR 60:

| Step | Debit | Credit |
|---|---|---|
| Invoice | AR 1,150 | Sales 1,000; VAT payable 150 |
| Invoice, inventory | COGS 600 | Inventory 600 |
| Partial receipt 500 | Bank 500 | AR 500 |
| Final receipt 650 | Bank 650 | AR 650 |

**Actual**

- Quotation and sales order post nothing.
- There is no delivery step. Fulfillment creates a draft invoice.
- Invoice post produces the AR, sales, VAT, COGS, and inventory entries, and reduces stock. Insufficient stock blocks the post.
- Receipts produce the bank and AR entries. A partial receipt sets the invoice to partial; the remainder sets it to paid.
- Customer balance is AR activity tagged to the contact.

**Result:** accounting pattern is correct if invoice date equals delivery date. The cycle cannot record delivery before invoice. A posted invoice can later be edited, which changes the entries above. ZATCA XML may stamp 15% even when the line tax code is not standard-rated.

## Scenario B — Credit purchase

**Expected** when receipt and invoice are separate:

| Step | Debit | Credit |
|---|---|---|
| Receipt | Inventory 600 | GRNI 600 |
| Invoice | GRNI 600; Input VAT 90 | AP 690 |
| Payment | AP 690 | Bank 690 |

**Actual**

- Purchase-order fulfillment creates a draft bill. No GRNI.
- Bill post: debit Inventory 600, debit Input VAT 90, credit AP 690, and increase stock.
- Payment: debit AP, credit Bank.

**Result:** acceptable only when the bill is also the receipt. Receipt date and invoice date cannot differ. No three-way match.

## Scenario C — Sales return

**Expected:** debit Sales, debit VAT payable, credit AR; debit Inventory at original cost, credit COGS; quantity returns.

**Actual:** credit memo post reverses revenue, VAT, and AR. Tracked goods are received at the current cached unit cost, and COGS is reversed at that cost. Quantity increases.

**Result:** revenue and VAT reverse. Inventory cost can differ from the original issue. A cash refund is a separate negative receipt or cheque.

## Scenario D — Purchase return

**Expected:** debit AP, credit Inventory, reverse input VAT, reduce quantity.

**Actual:** debit AP, credit the line account, reverse recoverable VAT. Quantity does not change. `VendorCreditPoster` has no stock call.

**Result:** fail. Stock and the inventory asset can both be wrong after the return.

## Scenario E — Bank reconciliation

**Expected:** import a statement, match lines to receipts, payments, and transfers, post bank charges, and complete only when the reconciled balance agrees.

**Actual:** statement import supports CSV, XLSX, OFX, QFX, QBO, and PDF. Reconciliation sessions, matching, rules, and service-charge or interest journals exist. Completion is blocked from silently changing reconciled lines later, because void and edit check reconciled lines.

**Result:** the reconciliation workflow exists. It was not executed on a sample statement in this audit. There is no live bank feed. Scenario E is operationally supported by code, subject to import-format quality.

## Scenario F — Inventory adjustment

**Expected:** count stock, compare with book quantity, approve the difference, post shrinkage or surplus.

**Actual:** there is no count document. A stock adjustment can decrease quantity and post debit COGS, credit Inventory, at issue cost. An increase posts debit Inventory at the entered unit cost.

**Result:** the adjusting journal exists. The count, freeze, and approval workflow does not.

## Scenario G — Period closing

**Expected:** lock the month, prevent back-dated posting, and at year end close income and expense to retained earnings.

**Actual:** `lock_date` blocks posting on or before that date, with warn mode or an interactive override. Filed tax returns lock document dates for the tax codes on those documents. Manual journals are not covered by the tax-period lock. No closing journal is posted. Reports add prior profit to retained earnings.

**Result:** month-end lock is partial. Year-end close is missing.

## Cross-scenario control results

| Check | Result |
|---|---|
| Debits equal credits on normal post | Pass, enforced by `JournalPoster` |
| Stock and COGS on a normal sale | Pass for FIFO and weighted average, if stock is available |
| Stock and inventory on a normal purchase bill | Pass |
| Purchase return | Fail |
| Sales return cost | Fail or unreliable |
| Weighted-average valuation report | Fail |
| Issued invoice immutability | Fail |
| ZATCA tax category | Fail |
| Customer balance after full payment | Pass, if no later repost |
| Year-end retained earnings account | Fail, report-only |
