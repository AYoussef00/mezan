# Module inventory

Status key: **Implemented** means the workflow posts or reports as designed in code. **Partial** means a screen and some logic exist, with a material control or accounting gap. **Missing** means no model, route, or posting path was found.

## 1. Chart of accounts

- **Purpose:** Classify ledger accounts.
- **Screens:** `/{company}/accounts`, template download.
- **Backend:** `SaveAccount`, `MergeAccounts`, `PostAccountOpeningBalance`.
- **Tables:** `accounts` with `parent_id`, `code`, `type`, `subtype`, `normal_balance`, `is_system`, `is_active`, `balance_cents`.
- **Operations:** create, edit, deactivate, merge, opening balance.
- **Accounting impact:** opening balances post to Opening Balance Equity.
- **Gap:** parent accounts are postable; no header-only flag.

## 2. Journals

- **Purpose:** Manual double-entry and the store for every posted document.
- **Screens:** journal list, create, show, edit, templates, recurring journals.
- **Backend:** `SaveJournalEntry`, `JournalPoster`, `ReverseJournalEntry`.
- **Tables:** `journal_entries`, `journal_lines`.
- **Accounting impact:** direct ledger posting.
- **Gap:** posted manual entries can be rewritten; filed tax periods do not block manual journals.

## 3. Customers and receivables

- **Purpose:** Customer master, statements, portal, collections.
- **Screens:** customers, statement, reminders, portal under `/pay/{company}`.
- **Backend:** `Contact` with `is_customer`, `PostCustomerOpeningBalance`, `CustomerStatementBuilder`.
- **Tables:** `contacts`, portal login links, payment reminders.
- **Gap:** credit limit is a warning; no customer categories; national address is billing-only.

## 4. Estimates

- **Purpose:** Quotations.
- **Screens:** estimates CRUD and print.
- **Backend:** `SaveEstimate`, `ConvertEstimateToInvoice`, `ConvertEstimateToSalesOrder`.
- **Accounting impact:** none until conversion is invoiced and posted.
- **Gap:** conversion is all-or-nothing; no approval workflow.

## 5. Sales orders

- **Purpose:** Customer orders and partial invoicing.
- **Screens:** sales orders CRUD and print.
- **Backend:** `SaveSalesOrder`, `FulfillSalesOrder`.
- **Accounting impact:** none. Fulfillment creates a draft invoice. Stock moves when the invoice posts.
- **Gap:** no reservation, no delivery note. Backorder is uninvoiced quantity.

## 6. Invoices and sales receipts

- **Purpose:** Credit sales and cash sales.
- **Screens:** invoices, sales receipts, print, public invoice token.
- **Backend:** `SaveInvoice`, `InvoicePoster`, `SaveSalesReceipt`, `SalesReceiptPoster`.
- **Accounting impact:** AR or cash, revenue, VAT, COGS, inventory.
- **Gap:** posted invoices can be reposted; sales receipts are outside ZATCA; no debit notes.

## 7. Credit memos and receipts

- **Purpose:** Sales returns and customer payments.
- **Backend:** `CreditMemoPoster`, `ReceiptPoster`, `RecordCustomerRefund`.
- **Accounting impact:** reverse revenue and VAT, credit AR; receipt debits bank or undeposited funds and credits AR.
- **Gap:** inventory return uses current cached unit cost.

## 8. Vendors and payables

- **Purpose:** Supplier master and statements.
- **Gap:** vendor credits appear as generic journal lines on the statement; expenses do not appear because they do not hit AP.

## 9. Purchase orders and bills

- **Purpose:** Ordering and supplier invoices.
- **Backend:** `SavePurchaseOrder`, `FulfillPurchaseOrder`, `SaveBill`, `BillPoster`.
- **Accounting impact:** bill post debits expense or inventory, debits recoverable VAT, credits AP, and receipts stock.
- **Gap:** no requisition, no goods receipt, no three-way match. “Receive” creates a draft bill.

## 10. Bill payments, expenses, reimbursements

- **Purpose:** Pay suppliers, record pay-now spend, reimburse employees.
- **Backend:** `BillPaymentPoster`, `ExpensePoster`, reimbursement bills.
- **Gap:** unapplied supplier payment sits as an AP debit, not a supplier-advance asset. Duplicate vendor reference is a warning only.

## 11. Vendor credits

- **Purpose:** Purchase returns and supplier credits.
- **Backend:** `VendorCreditPoster`.
- **Accounting impact:** debit AP, credit expense or the line account, reverse recoverable VAT.
- **Gap:** no stock issue and no switch of a tracked item to the inventory asset.

## 12. Inventory

- **Purpose:** Quantity and cost of tracked items.
- **Screens:** inventory index, adjustments, item history, valuation and stock-status reports.
- **Backend:** `FifoCostingService`, `WeightedAverageCostingService`, `StockAdjustmentPoster`.
- **Tables:** `items`, `stock_movements`, `stock_layers`, `stock_adjustments`.
- **Gap:** no warehouse, bin, batch, serial, expiry, unit conversion, or stock transfer. Bundles are stored and not exploded on sale. Valuation reads FIFO layers only.

## 13. Banking

- **Purpose:** Cash, cheques, deposits, transfers, reconciliation.
- **Screens:** register, reconcile, import, review, rules.
- **Backend:** cheque, deposit, and transfer posters; `BankReconciliationService`.
- **Gap:** no live bank feed. Cheque workflow remains visible for Saudi companies.

## 14. Tax

- **Purpose:** Tax codes, agencies, returns, payments.
- **Screens:** tax codes, tax returns, sales-tax report, UK VAT return route.
- **Backend:** `TaxCalculator`, `TaxReturnBuilder`, `VatReturnCalculator`.
- **Gap:** UK VAT return is not available to Saudi companies. No reverse charge. No ZATCA return layout.

## 15. ZATCA

- **Purpose:** Saudi e-invoicing.
- **Screens:** `settings/zatca`, QR on invoice PDF.
- **Backend:** `app/Services/Zatca`, submission jobs.
- **Gap:** see `08_SAUDI_COMPLIANCE_AUDIT.md`. Not production-complete.

## 16. Reports

- **Implemented:** trial balance, general ledger, balance sheet, income statement, cash flow, AR/AP aging, sales and purchase analyses, inventory stock status, budget vs actual, audit log, drill-down transactions.
- **Partial:** cash flow is indirect and bank-based; inventory valuation; financial ratios feed insights.
- **Jurisdiction-specific:** GIFI, T2125, T5013, T3010, UK statutory accounts, statement of changes in net assets for non-profits.
- **Missing for a Saudi company:** IFRS / SOCPA statement pack and statement of changes in equity.

## 17. Fixed assets

- **Purpose:** Asset register and depreciation.
- **Backend:** `DepreciationSchedule` is straight-line monthly; `DepreciationGenerator` writes draft journals.
- **Gap:** one depreciation method; drafts are not posted automatically.

## 18. Budgets and dimensions

- **Purpose:** Monthly account budgets; class, location, and fund on journal lines.
- **Gap:** location is not a warehouse. No project profitability module beyond these dimensions.

## 19. Payroll and HR

- **Saudi HR:** employees, contracts, leave, attendance, custody, pay-run calculation (`app/Hr`).
- **Accounting impact:** none. `CalculatePayRun` sets `net_cents = gross` and empty deductions. `FinalizePayRun` changes status only.
- **Legacy Canadian payroll models** remain in `app/Models` while `JurisdictionCapability::Payroll` is false.

## 20. Opening balances, migration, backup

- Opening-balance workspace is owner-only.
- QuickBooks import exists.
- Company backup and restore jobs exist.

## 21. SaaS operations

- Company picker, setup wizard, invitations, subscriptions, support tickets, site admin, API keys, inbound email inbox, document repository.
- Subscription end date is on the user, not the company.

## 22. Modules present in routes but outside the Saudi core

Fundraising, members, donations, grants, GIFI, and CRA forms remain in the application. They are gated for some jurisdictions and still increase product surface and support burden.
