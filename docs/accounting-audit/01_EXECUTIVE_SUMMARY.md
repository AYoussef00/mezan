# Executive summary

**Product under audit:** LineLedger, presented in the Saudi deployment as MEZAN.  
**Audit date:** 19 December 2026  
**Nature of the product:** A Laravel 13 / Livewire 4 multi-company double-entry accounting application. The README describes it as open-source accounting originally aimed at Canadian small businesses and non-profits. The codebase also contains United States, United Kingdom, and Saudi Arabia jurisdictions, including a ZATCA module.

This is an evidence-based functional and accounting audit. A screen or menu item was not treated as proof that a workflow is complete.

## Overall maturity

The general ledger is real. Posting documents create journal entries in integer cents. `JournalPoster::post()` refuses an unbalanced or already-posted entry, checks the company lock date, and checks that every line uses an account of the same company. Voids write reversing entries. Trial balance, general ledger, balance sheet, income statement, AR aging, and AP aging read from the ledger.

The product is **not ready** to accept paying Saudi companies as a statutory book of record.

Three facts drive that conclusion:

1. Posted invoices, bills, receipts, and manual journals can be rewritten in place. `InvoicePoster::repost()` deletes and rebuilds the existing journal lines. The journal form’s `saveChanges()` does the same for posted manual entries.
2. ZATCA XML reads `$line->taxCode?->rate`. `TaxCode` stores `rate_basis_points` and has no `rate` attribute. `dominantTaxRateFromLines()` therefore falls through to a hardcoded `15.0`, and every invoice line is stamped as standard-rated 15% even when the books recorded zero-rated or exempt tax.
3. Inventory accounting is incomplete for a trading company. Purchase returns do not reverse stock. Weighted-average valuation reads FIFO layers that weighted-average costing never writes. Sales returns restock at the current cached average, not the original issue cost. There are no warehouses, goods-receipt notes, or delivery notes.

## Scoring methodology

Seventy-two essential capabilities were scored from the checklist in the appendix of this document. Each item is **Implemented**, **Partial**, or **Missing**. Percentages are counts divided by 72. A weighted coverage figure counts Implemented as 1 and Partial as 0.5.

| Status | Count | Percentage |
|---|---:|---:|
| Implemented | 31 | 43.1% |
| Partial | 25 | 34.7% |
| Missing | 16 | 22.2% |
| Weighted coverage | 43.5 / 72 | 60.4% |

These percentages describe essential accounting-platform capability. They are not a claim that 43% of the source code is finished. Banking, invoicing, and the ledger are substantially built. Saudi statutory compliance, warehouse operations, and ledger immutability are not.

The appendix counts are: accounting 9 implemented / 5 partial / 2 missing; sales 7 / 3 / 2; purchases 3 / 4 / 3; inventory 3 / 3 / 4; banking 4 / 0 / 1; tax 2 / 3 / 3; SaaS 1 / 5 / 0; other modules 2 / 2 / 1.

## Current strengths

- Double-entry posting chokepoint with balance, lock-date, and same-company account checks (`app/Services/Posting/JournalPoster.php`).
- Document posters for invoices, sales receipts, receipts, credit memos, bills, bill payments, expenses, cheques, deposits, transfers, vendor credits, and stock adjustments.
- Integer-cent money and half-up tax from basis points (`app/Models/TaxCode.php`, `app/Services/Posting/TaxCalculator.php`).
- FIFO and weighted-average costing services, with a hard block on negative stock.
- Opening-balance workspace for trial balance, receivables, payables, cheques, and deposits.
- Bank reconciliation, statement import (CSV, XLSX, OFX, QFX, QBO, PDF), and bank rules.
- Customer portal, recurring documents, budgets, class/location/fund dimensions, fixed-asset register, and straight-line depreciation drafts.
- Hash-chained accounting audit log and a nightly `integrity:check` that proves the posted ledger nets to zero.
- Saudi company defaults: SAR, Asia/Riyadh, 15% VAT, zero-rated, exempt, VAT payable, mada (`app/Support/Defaults/SaudiDefaults.php`).
- A ZATCA code path exists: UBL builder, TLV QR, XAdES signer, reporting and clearance HTTP calls.

## Major weaknesses

- Posted financial documents are mutable.
- No year-end close posts profit to retained earnings. Reports add prior-year profit to equity dynamically (`app/Services/Reporting/ReportCalculator.php`).
- Parent accounts can be posted to. `Account::isLeaf()` is unused by posting.
- Order-to-cash stops at sales order → draft invoice. Delivery notes, reservations, and debit notes are absent.
- Procure-to-pay stops at purchase order → draft bill. Requisitions, goods receipts, and three-way match are absent.
- Vendor credits reverse the ledger and leave quantity on hand unchanged.
- Sales receipts, the cash-sale document, have no ZATCA submission.
- Editing a posted invoice calls `repost()` and does not queue a new ZATCA submission.
- Saudi companies have no ZATCA VAT return. The nine-box VAT return is gated to the United Kingdom.
- Saudi HR payroll calculates gross pay and does not post to the ledger or deduct GOSI.
- Roles are section-level. An accountant can reach every section except settings.

## Critical risks

| ID | Risk | Why it matters |
|---|---|---|
| GAP-001 | Posted journals and invoices can be rewritten | Statutory books and ZATCA records can diverge from what was issued |
| GAP-002 | ZATCA XML tax category ignores the tax code | Zero-rated and exempt invoices can be submitted as 15% standard |
| GAP-003 | Vendor credit does not reverse inventory | Stock quantity and inventory asset diverge after a purchase return |
| GAP-004 | Weighted-average valuation report reads FIFO layers | Inventory value on the report can show zero while the ledger holds stock |
| GAP-005 | ZATCA CSR lacks required extensions; production CSID flow is absent | Phase 2 onboarding cannot be treated as production-ready |
| GAP-006 | Hash chain advances before Fatoora accepts the invoice | A failed submission can consume ICV/PIH and a retry allocates a new counter |
| GAP-007 | Standard invoice can be posted and printed before clearance | Phase 2 clearance is a legal precondition for issuing a standard tax invoice |
| GAP-008 | Sales returns restock at current average cost | COGS reversal can differ from the cost originally issued |

## Readiness

**Commercial use as a general bookkeeping tool for a controlled pilot:** possible only if the operator accepts mutable posted documents, report-only retained earnings, and no Saudi e-invoicing reliance.

**Saudi market readiness:** not ready. VAT calculation on the books can be correct while the e-invoice XML is wrong. Phase 2 onboarding, national-address XML, debit notes, sales-receipt e-invoicing, and a ZATCA VAT return are incomplete. The product must not be described as ZATCA Phase 2 compliant on the evidence in this repository.

**Competitive position versus SMACC and Qoyod:** the ledger, banking, and document set are a credible accounting core. The Saudi products publish multi-warehouse inventory, ZATCA Phase 2, VAT returns, bilingual invoices, and, for SMACC, payroll with GOSI. Those published capabilities are the gap a Saudi buyer will compare first.

## Recommendations

1. Freeze posted documents. Corrections must be credit notes, debit notes, or reversing journals.
2. Fix ZATCA tax-category mapping from `rate_basis_points`, and emit S, Z, E, and O correctly.
3. Complete Phase 2 onboarding: compliant CSR, compliance invoices, production CSID, idempotent submission, and clearance before customer delivery.
4. Make purchase returns and sales returns reverse quantity and original cost.
5. Make the valuation report follow the company’s costing method.
6. Add a Saudi VAT return from the same tax codes used on documents.
7. Separate goods receipt and delivery from the invoice and bill, or document clearly that invoice/bill posting is the stock event and close the control gaps that creates.
8. Post payroll, or keep payroll outside the books and say so. Do not present a calculated pay run as accounting payroll.

## Final strategic answers

1. **Essential functionality implemented:** 43.1% (31 of 72).
2. **Partially implemented:** 34.7% (25 of 72).
3. **Completely missing:** 22.2% (16 of 72).
4. **Is the accounting engine professionally reliable?** It is a working double-entry engine for management books. It is not professionally reliable as a statutory ledger while posted entries can be rewritten and year-end profit is never closed.
5. **Can it safely handle real company financial transactions?** Not without the P0 controls in the roadmap. A careful bookkeeper can record sales, purchases, and bank activity, but the audit trail and issued tax documents can be changed after posting.
6. **Are sales and purchase workflows complete?** They are complete enough for quote → order → invoice → receipt and purchase order → bill → payment. They are not complete ERP cycles: no delivery note, no goods receipt, no three-way match, no debit note, and purchase returns do not move stock.
7. **Is inventory accounting correct?** Perpetual costing on bill post and invoice post is implemented for FIFO and weighted average, and negative stock is blocked. It is not correct end to end: purchase returns, sales-return cost, weighted-average valuation, bundles, and warehouses fail the professional test.
8. **Is the system ready for Saudi businesses?** No.
9. **What prevents competition with SMACC and Qoyod?** Incomplete ZATCA Phase 2, no Saudi VAT return, no multi-warehouse inventory, no bilingual statutory invoice, no GOSI payroll posting, and a ledger that allows posted documents to be edited.
10. **Twenty most important missing features:** see `12_RECOMMENDED_ROADMAP.md`.
11. **Ten most dangerous problems:** GAP-001 through GAP-008, plus sales receipts omitted from ZATCA, and credit-limit warnings that do not block invoicing.
12. **Must fix before paying customers:** immutability of posted documents, ZATCA tax mapping, inventory return and valuation defects, clearance-before-issue, and a documented statement of what the product does not yet do.
13. **Highest competitive advantage if built well:** a correct Saudi e-invoice and VAT return sitting on the existing double-entry ledger, plus warehouse stock that agrees with the inventory asset.

## Appendix: scoring checklist

Implemented = 1, Partial = 0.5, Missing = 0. The status of each item is justified in the module audits.

### Accounting core

| Item | Status |
|---|---|
| Hierarchical chart with codes | Partial |
| Unique account codes and types | Implemented |
| AR, AP, bank, VAT, inventory, COGS, retained earnings accounts | Implemented |
| Opening balances | Implemented |
| Balanced atomic posting | Implemented |
| Posted-entry immutability | Partial |
| Reversals and voids | Implemented |
| Period lock | Partial |
| General ledger | Implemented |
| Trial balance | Implemented |
| Balance sheet | Partial |
| Income statement | Implemented |
| Cash flow statement | Partial |
| Statement of changes in equity | Missing |
| AR and AP aging | Implemented |
| Year-end close | Missing |

### Sales

| Item | Status |
|---|---|
| Customer master | Implemented |
| Credit-limit control | Partial |
| Quotations | Partial |
| Sales orders | Partial |
| Delivery notes | Missing |
| Tax invoices with VAT and posting | Implemented |
| Credit notes | Implemented |
| Debit notes | Missing |
| Customer receipts and allocation | Implemented |
| Advances and unallocated receipts | Implemented |
| Customer refunds | Implemented |
| Customer portal | Implemented |

### Purchases

| Item | Status |
|---|---|
| Vendor master | Implemented |
| Purchase requisitions | Missing |
| Purchase orders | Partial |
| Goods receipt notes | Missing |
| Supplier bills with VAT and posting | Implemented |
| Three-way match | Missing |
| Purchase returns | Partial |
| Supplier payments | Implemented |
| Duplicate supplier-invoice control | Partial |
| Vendor statements | Partial |

### Inventory

| Item | Status |
|---|---|
| Item master and categories | Implemented |
| FIFO costing | Implemented |
| Weighted-average costing | Partial |
| COGS on sale | Implemented |
| Warehouses | Missing |
| Stock transfers | Missing |
| Stock adjustments | Partial |
| Batch, serial, expiry | Missing |
| Units of measure and conversion | Missing |
| Inventory valuation report | Partial |

### Banking

| Item | Status |
|---|---|
| Bank and cash accounts | Implemented |
| Bank reconciliation | Implemented |
| Statement import | Implemented |
| Account transfers | Implemented |
| Live bank feeds | Missing |

### Tax and Saudi compliance

| Item | Status |
|---|---|
| 15% VAT calculation on documents | Implemented |
| Zero-rated and exempt treatment through to e-invoice | Partial |
| Reverse charge | Missing |
| Saudi VAT return | Missing |
| ZATCA Phase 1 QR | Partial |
| ZATCA Phase 2 integration | Partial |
| National address on the e-invoice | Missing |
| SAR home currency | Implemented |

### SaaS and controls

| Item | Status |
|---|---|
| Company data isolation | Partial |
| Role and permission model | Partial |
| Accounting audit trail | Partial |
| Subscriptions | Partial |
| Backup and restore | Implemented |
| Two-factor authentication | Partial |

### Other modules

| Item | Status |
|---|---|
| Fixed assets | Partial |
| Expenses | Implemented |
| Budgets | Implemented |
| Cost centers / dimensions | Partial |
| Payroll posting to the ledger | Missing |

Counts: Implemented 31, Partial 25, Missing 16. Total 72.
