# Competitive benchmark

Competitor rows are classified as:

- **Verified available:** stated on an official product, help, or documentation page cited below.
- **Not verified:** not confirmed from an official source in this audit.
- **Not applicable:** outside the comparison for that product’s published scope.
- **Add-on or higher plan:** the official page says the capability depends on plan, edition, or module.

Vendor pages are marketing or documentation claims. They were not independently tested. LineLedger status is from this codebase audit.

## Sources

| Product | Official sources used |
|---|---|
| SMACC | https://smacc.com/sa/en/accounting-software , https://smacc.com/sa/en/ , https://smacc.com/sa/en/e-invoicing , https://smacc.com/ww/en/accounting-software/inventory-management-software |
| Qoyod | https://www.qoyod.com/en/ , https://www.qoyod.com/en/accounting-software/ , https://www.qoyod.com/en/accounting-software/core-accounting-for-business-owners/automated-tax-calculations/ , https://www.qoyod.com/en/sectors/accounting-software-for-retail/ , Qoyod inventory guide PDF linked from qoyod.com |
| Zoho Books Saudi | https://www.zoho.com/sa/books/accounting-software-features/ , https://www.zoho.com/sa/books/e-invoicing/ , https://www.zoho.com/sa/books/help/e-invoicing/phase-2.html , https://www.zoho.com/sa/books/pricing/ |
| QuickBooks Online | https://quickbooks.intuit.com/accounting/inventory/ , https://quickbooks.intuit.com/learn-support/en-us/help-article/inventory-management/set-track-inventory-quickbooks-online/L22FZLBGN_US_en_US , https://quickbooks.intuit.com/online/ |
| Xero | https://www.xero.com/us/accounting-software/all-features/ , https://www.xero.com/uk/accounting-software/manage-inventory/ , https://www.xero.com/us/accounting-software/reconcile-bank-transactions/ |
| Odoo | https://www.odoo.com/documentation/20.0/applications/finance/fiscal_localizations/saudi_arabia.html , https://www.odoo.com/documentation/20.0/applications/finance/accounting/customer_invoices/electronic_invoicing/saudi_arabia.html , https://www.odoo.com/app/accounting-features , https://www.odoo.com/app/inventory-features |

QuickBooks Online and Xero Saudi ZATCA support was **not verified** in this audit. Their rows cover published global accounting features only.

## Capability matrix

| Capability | LineLedger | SMACC | Qoyod | Zoho Books SA | QuickBooks Online | Xero | Odoo |
|---|---|---|---|---|---|---|---|
| Double-entry GL, TB, P&L, balance sheet | Verified in code | Verified available | Verified available | Verified available | Not verified in this pass beyond the product existing as accounting software; treat detailed statement set as not verified here | Verified available as accounting software; detailed statement list not re-verified page by page | Verified available |
| Multi-currency | Verified in code | Verified available | Verified available | Not verified on the pages fetched | Not verified | Not verified | Not verified on the pages fetched |
| VAT 15%, zero, exempt | Partial: codes exist; e-invoice mapping fails | Verified available | Verified available | Verified available | Not applicable as Saudi VAT; US sales tax is a different regime | Not verified for Saudi VAT | Verified available |
| Saudi VAT return | Missing | Verified available | Verified available | Verified available | Not verified | Not verified | Verified available |
| ZATCA Phase 2 | Partial and not compliant on code evidence | Verified available, including debit notes | Verified available on Pro and above; Basic is Phase 1 | Verified available from Standard plan; credit and debit notes | Not verified | Not verified | Verified available via `l10n_sa_edi` |
| Bilingual Arabic/English tax invoice | Partial Arabic PDF shaping; not a bilingual ZATCA invoice | Verified available | Not verified on the pages fetched | Verified available | Not verified | Not verified | Arabic invoice support stated in Odoo Saudi documentation |
| Quotes, invoices, credit notes | Verified in code | Verified available | Verified available | Verified available | Not verified in detail | Not verified in detail | Verified available |
| Debit notes | Missing | Verified available | Not verified | Verified available | Not verified | Not verified | Verified available |
| Purchase orders | Verified in code, no approval | Verified available as purchasing | Not verified in detail | Not verified | Verified available on inventory plans | Not verified | Verified available |
| Multi-warehouse inventory | Missing | Verified available | Verified available on Pro and Advanced, with location limits | Not verified | Not verified | Not verified | Verified available |
| Batch / serial | Missing | Verified available | Not verified | Not verified | Not verified | Not verified | Verified available in inventory documentation |
| Inventory costing | FIFO and weighted average in code; valuation report incomplete | Weighted average and FIFO stated on inventory page; same page also says weighted average and standard cost | Average cost stated | Not verified | Not verified | Average cost stated on UK inventory page | FIFO, AVCO, standard price |
| Bank reconciliation | Verified in code, file import | Not verified in detail | Verified available | Bank feeds stated on Standard plan | Not verified in this pass | Verified available, including feeds | Not verified in this pass |
| Fixed assets | Partial: register and straight-line drafts | Verified available | Verified available | Not verified | Not verified | Not verified | Not verified in this pass |
| Payroll with GOSI | Missing as ledger payroll | Verified available | Not verified | Not verified | Not verified | Not verified | Not verified |
| POS | Missing | Verified available | Verified available | Not verified | Not verified | Not verified | Verified available as a Saudi POS localization |
| Granular permissions | Partial: section roles | Not verified | Verified available as role-based permissions | Role-based access stated on e-invoicing page | Not verified | Not verified | Not verified |

## What the benchmark means

SMACC, Qoyod, Zoho Books, and Odoo publish Saudi VAT and ZATCA capabilities that a local buyer will treat as table stakes. LineLedger has a broader general ledger and banking core than a thin invoicing tool, and it already stores Saudi defaults. It does not yet match those published Saudi compliance and warehouse capabilities.

Qoyod’s own pages separate Phase 1 on Basic from Phase 2 on Pro and above, and separate inventory locations and bundles by plan. A fair comparison should not assume every competitor feature is on the entry plan.

QuickBooks Online inventory is published for Plus and Advanced. Xero publishes inventory tracking with average cost and a higher Inventory Plus tier. Neither product was verified here as a Saudi ZATCA solution.

## Positioning

LineLedger can compete later as a controlled, ledger-first accounting product if it closes ZATCA, VAT return, inventory integrity, and posted-document immutability. It cannot compete today with SMACC or Qoyod for a Saudi trading company that must issue compliant e-invoices and track stock by warehouse.
