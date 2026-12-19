# Gap register

Severity: CRITICAL, HIGH, MEDIUM, LOW.  
Priority: P0 immediate, P1 before commercial launch, P2 competitive maturity, P3 later.

## GAP-001 — Posted documents and journals can be rewritten

- **Module:** Accounting core
- **Current:** `InvoicePoster::repost()` and the other document `repost()` methods delete journal lines and rebuild them. The journal form `saveChanges()` rewrites a posted manual entry.
- **Expected:** A posted entry is immutable. Correction is a reversal, credit note, or adjusting entry.
- **Gap:** Historical amounts can change after posting.
- **Business impact:** Issued invoices and management reports can change after the customer or auditor has relied on them.
- **Accounting impact:** The ledger ceases to be a chronological record.
- **Regulatory impact:** ZATCA requires issued e-invoices to remain unaltered. Tax records must be reproducible.
- **Technical impact:** Audit snapshots do not preserve prior line identity.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `app/Services/Posting/InvoicePoster.php` (`repost`), `resources/views/pages/journal/⚡form.blade.php` (`saveChanges`), `resources/views/pages/invoices/⚡form.blade.php` (posted save calls `repost`).
- **Solution:** Remove in-place repost. Allow draft edit only. After post, require void-and-reissue or a credit/debit note. Keep the original journal lines.
- **Dependencies:** ZATCA lifecycle, payment applications, stock reversals.
- **Complexity:** High

## GAP-002 — ZATCA XML tax rate ignores the tax code

- **Module:** ZATCA
- **Current:** UBL reads `taxCode?->rate`. `TaxCode` has `rate_basis_points` only. The builder defaults to 15% and category S or Z.
- **Expected:** Each line carries the actual rate and category S, Z, E, or O, with an exemption reason where required.
- **Gap:** Zero-rated and exempt invoices can be encoded as standard 15%.
- **Business impact:** Rejected or non-compliant e-invoices; customer invoices that disagree with the XML.
- **Accounting impact:** Books and tax document diverge.
- **Regulatory impact:** Incorrect tax invoice content.
- **Technical impact:** Header tax amount and line percent can disagree.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `app/Services/Zatca/UblInvoiceBuilder.php` lines 97–98 and 323–337; `app/Models/TaxCode.php`.
- **Solution:** Map `ratePercent()` and an explicit tax category on `TaxCode`. Reject XML generation when category and amount disagree. Add tests for VAT, ZR, and EX.
- **Dependencies:** Tax-code master data.
- **Complexity:** Medium

## GAP-003 — Vendor credit does not reverse inventory

- **Module:** Purchases / inventory
- **Current:** `VendorCreditPoster` posts AP, expense or line account, and VAT. It never calls costing services.
- **Expected:** A goods return issues stock and credits the inventory asset at the return cost.
- **Gap:** Quantity and inventory value stay on the books after goods leave.
- **Business impact:** Stock reports overstate quantity.
- **Accounting impact:** Inventory asset and COGS or purchases are misstated.
- **Regulatory impact:** Inventory records used for financial statements are wrong.
- **Technical impact:** Subledger and GL diverge.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `app/Services/Posting/VendorCreditPoster.php` class header and absence of inventory calls.
- **Solution:** On post, for tracked items, issue stock and credit the inventory asset. Link the credit to the original bill where possible.
- **Dependencies:** Costing services, vendor-credit form item lines.
- **Complexity:** Medium

## GAP-004 — Weighted-average valuation reads FIFO layers

- **Module:** Inventory reports
- **Current:** `InventoryReportBuilder::valuationSummary()` sums `stock_layers` for every company.
- **Expected:** Valuation follows the company costing method and reconciles to the inventory asset.
- **Gap:** Weighted-average companies can show zero quantity and value.
- **Business impact:** Management cannot use the valuation report.
- **Accounting impact:** Inventory cannot be agreed to the balance sheet from the report.
- **Regulatory impact:** Financial-statement support is incomplete.
- **Technical impact:** Report comment incorrectly treats layers as authoritative for all companies.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `app/Services/Reporting/InventoryReportBuilder.php`; `app/Services/Inventory/WeightedAverageCostingService.php`.
- **Solution:** For weighted average, value `qty_on_hand_cached * unit_cost_cents_cached`, or replay movements. Add an inventory-to-GL reconciliation.
- **Dependencies:** None.
- **Complexity:** Low

## GAP-005 — ZATCA onboarding is not production-complete

- **Module:** ZATCA
- **Current:** CSR lacks ZATCA extensions. Compliance CSID is stored as the reporting credential. No compliance-invoice or production-CSID API.
- **Expected:** Compliant CSR, compliance checks, production CSID, renewal.
- **Gap:** A company cannot complete the official onboarding sequence with this code alone.
- **Business impact:** Phase 2 cannot be switched on reliably.
- **Accounting impact:** None directly.
- **Regulatory impact:** Integration-phase taxpayers cannot rely on the product.
- **Technical impact:** Settings can mark reporting ready with a compliance certificate.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `app/Services/Zatca/CsrGenerator.php`; `resources/views/pages/settings/⚡zatca.blade.php`; `app/Services/Zatca/FatooraClient.php`.
- **Solution:** Generate a ZATCA-compliant CSR, implement compliance invoice submission and production CSID, and separate compliance and production credentials.
- **Dependencies:** Secure key storage, which already exists in outline.
- **Complexity:** High

## GAP-006 — ZATCA hash chain advances before acceptance, and retry is ineffective

- **Module:** ZATCA
- **Current:** ICV and PIH advance before the API result. Failures are stored and the job succeeds. Reprocessing allocates a new ICV.
- **Expected:** Idempotent submission. A failed attempt retries the same UUID, ICV, and hash, or the chain advances only under a documented rule that preserves sequence integrity.
- **Gap:** Counters and hashes can skip or duplicate relative to what ZATCA accepted.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `app/Services/Zatca/ZatcaSubmissionService.php`; `app/Jobs/Zatca/SubmitZatcaInvoiceJob.php`.
- **Solution:** Lock the company chain, persist the attempt before calling Fatoora, retry the same payload, and advance only according to the ZATCA sequence rules. Make the job fail so queue retries occur.
- **Dependencies:** GAP-005.
- **Complexity:** High

## GAP-007 — Standard invoices are not held for clearance

- **Module:** ZATCA / sales
- **Current:** Posting queues submission. The invoice is posted and printable immediately.
- **Expected:** A standard tax invoice is cleared before it is shared with the buyer, when Phase 2 applies.
- **Gap:** Customer delivery is not blocked on clearance.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `InvoicePoster::queueZatcaSubmission`; `ZatcaSubmissionService` class comment versus post-then-queue flow.
- **Solution:** For standard invoices, separate “ready to clear” from “cleared and issued”. Block PDF, email, and portal delivery until clearance succeeds.
- **Dependencies:** GAP-001, GAP-005, GAP-006.
- **Complexity:** Medium

## GAP-008 — Sales-return cost is the current average, not the original issue cost

- **Module:** Inventory
- **Current:** Credit memos restock at `unit_cost_cents_cached`.
- **Expected:** Reverse the cost of the original issue.
- **Gap:** COGS reversal and inventory value can be wrong after a return.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `app/Services/Posting/CreditMemoPoster.php` `writeInventoryReturns`.
- **Solution:** Require a source invoice for goods returns and restore the original movement cost. Under FIFO, restore the consumed layers or an equivalent cost layer.
- **Dependencies:** Source-invoice link, which is currently optional.
- **Complexity:** Medium

## GAP-009 — Sales receipts are outside ZATCA

- **Module:** Sales / ZATCA
- **Current:** `SalesReceiptPoster` has no ZATCA submission.
- **Expected:** A simplified tax invoice issued as a cash sale follows the same e-invoice rules.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** No `zatca` reference in `app/Services/Posting/SalesReceiptPoster.php`.
- **Solution:** Either submit sales receipts as simplified invoices or prohibit sales receipts for Saudi VAT-registered companies and require invoices.
- **Dependencies:** GAP-002, GAP-006.
- **Complexity:** Medium

## GAP-010 — Posted invoice edit does not refresh the e-invoice

- **Module:** Sales / ZATCA
- **Current:** `repost()` does not queue ZATCA. Combined with GAP-001, the PDF and XML can describe different invoices.
- **Severity:** CRITICAL
- **Priority:** P0
- **Evidence:** `InvoicePoster::post()` queues submission; `repost()` does not.
- **Solution:** Closed by GAP-001. Until then, block edit of any invoice that has a ZATCA UUID.
- **Dependencies:** GAP-001.
- **Complexity:** Low as an interim block; high as the full immutability change.

## GAP-011 — No year-end close

- **Module:** Accounting core
- **Current:** Reports add prior profit to retained earnings. No closing journal is posted.
- **Expected:** Year-end close transfers income and expense to retained earnings, with a lock.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `app/Services/Reporting/ReportCalculator.php` comment on prior retained earnings.
- **Solution:** Add a close process that posts the closing entry, locks the year, and leaves the retained-earnings account equal to the balance sheet.
- **Dependencies:** Period lock.
- **Complexity:** Medium

## GAP-012 — Parent accounts are postable

- **Module:** Chart of accounts
- **Current:** No posting block for accounts with children.
- **Expected:** Header accounts roll up children and reject postings.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `Account::isLeaf()` unused by `JournalPoster` and the journal form.
- **Solution:** Add a postable flag or enforce leaf-only posting, and roll children into parent report lines.
- **Dependencies:** Chart templates.
- **Complexity:** Medium

## GAP-013 — No Saudi VAT return

- **Module:** Tax
- **Current:** UK nine-box return is gated to the UK. Generic tax returns are collected-versus-recoverable.
- **Expected:** A Saudi VAT return with standard, zero, exempt, imports, adjustments, and credit notes.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `JurisdictionProfile.php`; `VatReturnBoxes.php`.
- **Solution:** Build a Saudi VAT return from posted tax lines, with drill-down, after tax categories are reliable.
- **Dependencies:** GAP-002, reverse charge if offered.
- **Complexity:** High

## GAP-014 — National address is not used on the e-invoice

- **Module:** ZATCA
- **Current:** XML hardcodes building number `0000` and does not read contact national-address fields.
- **Expected:** Seller and buyer addresses required for the invoice type.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `UblInvoiceBuilder::supplierParty` and `customerParty`; contact migration `2026_12_11_090000_add_national_address_and_credit_fields_to_contacts.php`.
- **Solution:** Store company national address and map both parties into UBL. Block standard invoices when required address fields are missing.
- **Dependencies:** Company settings.
- **Complexity:** Medium

## GAP-015 — No debit notes

- **Module:** Sales / ZATCA
- **Current:** No debit-note document or UBL 383.
- **Expected:** Debit notes linked to the original invoice, posted and submitted.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `ZatcaDocumentType.php`.
- **Solution:** Add debit notes as the upward correction document, with VAT and ZATCA submission.
- **Dependencies:** GAP-001.
- **Complexity:** High

## GAP-016 — No goods receipt or delivery note

- **Module:** Sales and purchases
- **Current:** Stock moves on invoice and bill post.
- **Expected:** Optional but professionally expected separation of receipt/delivery from invoice, including GRNI.
- **Severity:** HIGH
- **Priority:** P1 for trading companies; P2 if the launch segment is services only.
- **Evidence:** `FulfillSalesOrder`, `FulfillPurchaseOrder`; no delivery or GRN models.
- **Solution:** Add goods receipt and delivery documents, or explicitly limit the product to invoice-timed stock and document that limitation.
- **Dependencies:** Inventory, period cut-off.
- **Complexity:** High

## GAP-017 — No three-way match or hard duplicate supplier invoice check

- **Module:** Purchases
- **Current:** Bill can differ from the PO. Duplicate vendor reference is a warning.
- **Expected:** Match order, receipt, and invoice; block duplicate supplier invoice numbers.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `SaveBill.php`; bill form duplicate warning.
- **Solution:** Enforce unique `(company_id, vendor_id, vendor_reference)` and match quantity and price before post, with an approved variance.
- **Dependencies:** GAP-016 if receipt is separate.
- **Complexity:** Medium

## GAP-018 — Credit limit is not enforced

- **Module:** Sales
- **Current:** Invoice form warns.
- **Expected:** Block or require approval when the limit is exceeded.
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** `resources/views/pages/invoices/⚡form.blade.php`.
- **Solution:** Enforce the limit in `SaveInvoice` and on post, with an owner override.
- **Dependencies:** Customer master.
- **Complexity:** Low

## GAP-019 — Bundles are not exploded

- **Module:** Inventory
- **Current:** Components are stored. Sales do not issue component stock.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `ItemType.php`; `SaveItem.php`; no sales reader of `ItemComponent`.
- **Solution:** Explode bundles on invoice lines or hide the bundle type until implemented.
- **Dependencies:** Costing.
- **Complexity:** Medium

## GAP-020 — No warehouses, transfers, batches, serials, or units

- **Module:** Inventory
- **Current:** One quantity per item per company.
- **Expected:** For a Saudi trading ERP comparable to SMACC or Qoyod: locations, transfers, and optionally batch/serial and unit conversion.
- **Severity:** HIGH
- **Priority:** P2
- **Evidence:** `Location` model; stock movement migration; inventory report comment.
- **Solution:** Introduce warehouses as stock dimensions, then transfers and counts by warehouse.
- **Dependencies:** Valuation and costing redesign.
- **Complexity:** High

## GAP-021 — No physical stock count

- **Module:** Inventory
- **Current:** Manual stock adjustments only.
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** No stock-count model in `app/`.
- **Solution:** Count sheet, variance, approval, and adjustment posting.
- **Dependencies:** GAP-020 if counts are by warehouse.
- **Complexity:** Medium

## GAP-022 — Payroll does not post and omits GOSI

- **Module:** HR / payroll
- **Current:** Pay run calculates allowances and sets net equal to gross. Finalize changes status only.
- **Expected:** If payroll is in scope: earnings, GOSI, deductions, net pay, and journals. If out of scope: no payroll claim.
- **Severity:** HIGH
- **Priority:** P1 if payroll is marketed; otherwise remove it from the Saudi sales story.
- **Evidence:** `app/Hr/Actions/CalculatePayRun.php`; `FinalizePayRun.php`.
- **Solution:** Post payroll or clearly exclude it. Add GOSI and WPS only with a full calculation design.
- **Dependencies:** Chart accounts for salaries, GOSI payable, and payroll payable.
- **Complexity:** High

## GAP-023 — Manual journals bypass filed tax-period lock

- **Module:** Tax / journals
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `TaxPeriodLockGuard` is not used by `JournalPoster`.
- **Solution:** Block manual journals that touch tax accounts in a filed period, or require a tax adjustment document.
- **Dependencies:** Tax returns.
- **Complexity:** Low

## GAP-024 — Section-level authorization

- **Module:** Security
- **Current:** Accountant reaches every section except settings. Custom roles are section lists.
- **Expected:** Separate view, create, post, void, and report permissions for financial documents.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `app/Enums/CompanyRole.php`; only three policies.
- **Solution:** Action-level permissions, especially post, void, period lock, and bank reconciliation.
- **Dependencies:** Membership model.
- **Complexity:** High

## GAP-025 — Company scope is inactive when current company is unbound

- **Module:** SaaS
- **Current:** `CompanyScope` applies only when `current_company` is bound.
- **Expected:** Tenant queries fail closed outside a company context, except explicit platform jobs.
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `app/Scopes/CompanyScope.php`.
- **Solution:** Require an explicit unscoped query in jobs, and keep job queries constrained by the record’s company id. Review every `withoutGlobalScopes()` call.
- **Dependencies:** Queue jobs.
- **Complexity:** Medium

## GAP-026 — No statement of changes in equity for Saudi companies

- **Module:** Reports
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** Equity roll-forward exists for non-profits and UK statutory accounts only.
- **Solution:** Add a for-profit statement of changes in equity after year-end close exists.
- **Dependencies:** GAP-011.
- **Complexity:** Medium

## GAP-027 — Reverse charge and out-of-scope VAT missing

- **Module:** Tax
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** `SaudiDefaults::taxCodes()`.
- **Solution:** Add tax categories and posting for reverse-charge purchases.
- **Dependencies:** VAT return.
- **Complexity:** Medium

## GAP-028 — Supplier advance is an AP overpayment

- **Module:** Purchases
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** `BillPaymentPoster` debits AP for the full payment.
- **Solution:** Post unapplied supplier payments to a supplier-advance asset, then allocate.
- **Dependencies:** Payment allocation.
- **Complexity:** Medium

## GAP-029 — Fixed-asset depreciation stays in draft

- **Module:** Assets
- **Current:** Straight-line monthly drafts are generated and not posted automatically.
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** `DepreciationGenerator.php`; `DepreciationSchedule.php`.
- **Solution:** Review-and-post workflow, disposal, and additional methods if required by policy.
- **Dependencies:** Period lock.
- **Complexity:** Medium

## GAP-030 — QR timestamp labels local time as UTC

- **Module:** ZATCA
- **Severity:** HIGH
- **Priority:** P1
- **Evidence:** `ZatcaSubmissionService.php` timestamp formatting.
- **Solution:** Emit the timestamp required by the ZATCA specification, with the correct offset or UTC conversion.
- **Dependencies:** None.
- **Complexity:** Low

## GAP-031 — Opening-balance equity resolved by English name

- **Module:** Accounting
- **Severity:** MEDIUM
- **Priority:** P2
- **Evidence:** `OpeningBalanceAccountResolver.php`.
- **Solution:** Resolve by system role or subtype, not display name.
- **Dependencies:** Chart defaults.
- **Complexity:** Low

## GAP-032 — Estimate and order conversion is not partial

- **Module:** Sales
- **Severity:** LOW
- **Priority:** P3
- **Evidence:** `ConvertEstimateToInvoice.php`.
- **Solution:** Allow partial quantity conversion and keep the remainder open.
- **Dependencies:** None.
- **Complexity:** Medium

## GAP-033 — Purchase requisitions and approval workflows missing

- **Module:** Purchases / sales
- **Severity:** MEDIUM
- **Priority:** P2
- **Solution:** Add approvals for purchase requests, purchase orders, and invoices if the target customer is a controlled company.
- **Dependencies:** Permissions.
- **Complexity:** High

## GAP-034 — Live bank feeds missing

- **Module:** Banking
- **Current:** File import and reconciliation exist.
- **Severity:** LOW
- **Priority:** P3
- **Solution:** Add feeds only after core ledger controls are fixed. Saudi bank coverage must be verified before promising it.
- **Dependencies:** Bank integrations.
- **Complexity:** High

## GAP-035 — Canadian and UK features remain in the Saudi product surface

- **Module:** Product
- **Severity:** LOW
- **Priority:** P2
- **Evidence:** GIFI, T2125, cheques, CRA tax-return copy, UK VAT route gating.
- **Solution:** Hide non-Saudi filings and rename cheque workflows where the Saudi market does not use them.
- **Dependencies:** Jurisdiction profile.
- **Complexity:** Medium
