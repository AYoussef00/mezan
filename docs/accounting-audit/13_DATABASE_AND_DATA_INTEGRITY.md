# Database and data integrity

## Money and precision

Ledger amounts are integer cents (`debit_cents`, `credit_cents`, document totals). Tax rates are basis points. `Money` parsing is limited to two decimal places. That is correct for SAR, which has two minor units. FX rates use decimal precision on journal lines. Exchange-rate storage uses a floating rate and should be treated carefully in any future reconciliation work.

There is no database check that a journal balances. Integrity depends on `JournalPoster` and the nightly check that posted lines net to zero.

## Keys and relationships

- Accounts are unique by company and code.
- Documents carry `company_id` and a company-scoped number.
- Journal entries store `source_type` and `source_id` for document traceability.
- Invoices use soft deletes and a unique `(company_id, invoice_no)`. A soft-deleted number cannot be reused.
- Posted documents with a journal are protected from deletion by `GuardsPostedDeletion` and must be voided. Credit memos use soft deletes and do not all share that same guard; confirm each document type before relying on deletion behaviour.
- Journal entries and journal lines are not soft-deleted. Drafts are hard-deleted. Voids keep the original and add a reversal.

## Tenancy columns

Parent documents are company-scoped. Line tables generally have no `company_id`. Referential integrity to the parent is the tenant boundary. `JournalPoster::ensureLineAccountsInCompany()` additionally checks that journal-line accounts belong to the entry’s company.

`CompanyScope` does not apply when `current_company` is unbound. Jobs that load by id must constrain company themselves. The ZATCA invoice job loads by id without the global scope and then uses the invoice company, which is acceptable only because the id came from a posting that already belonged to that company.

## Cached balances

`accounts.balance_cents`, item quantity and cost caches, and invoice `amount_paid_cents` are denormalized. Reports are intended to read the ledger, not the account cache. `integrity:check` recomputes caches and can repair them with `--fix`. A cache drift is a symptom; the ledger lines are the record, except when repost has already replaced those lines.

## Inventory integrity

FIFO value lives in `stock_layers`. Weighted-average value lives in item caches and movements. The valuation report reads layers only, so the database can be internally consistent for weighted average while the report is wrong.

Stock movements reference source type and source id. Vendor credits do not create movements, so the movement table will not show a purchase return that the warehouse performed.

Negative quantity is prevented in the costing services, not by a database constraint.

## Concurrency

Posting uses database transactions. Edit locks exist for interactive editing. ZATCA ICV increment has no unique lock described in the submission service. Currency revaluation’s once-per-date guard is not backed by a unique constraint.

Invoice posting checks stock at post time. Two concurrent posts of the same item can race unless the costing transaction locks the item row. The costing services refresh the item inside a transaction; a full lock analysis was not instrumented in this audit. Treat concurrent invoice posting of the same SKU as a test that must be added before launch.

## Soft deletion and numbering

Soft-deleted invoices keep their numbers. That protects audit history and can surprise users who expect to reuse a number. Posted documents should remain non-deletable.

## Backup and restore

Company backup and restore jobs exist, and backup tables include inventory components. Restore correctness depends on `APP_KEY` for encrypted columns. This audit did not run a restore.

## Integrity controls that already exist

- Balanced post
- Same-company account check
- Period lock
- Reconciliation lock on void and edit
- Hash-chained audit log
- Nightly ledger integrity command
- Unique external ids for some imports

## Integrity controls that are missing

- Immutable posted lines
- Database balance constraint or equivalent deferred check
- Unique ZATCA ICV per company enforced in the database
- Unique supplier invoice reference
- Inventory valuation that matches the costing method
- Stock movement on purchase return
- Foreign-key tenant id on journal lines, or a mandatory join policy

## Data-integrity conclusion

The schema can support a reliable ledger. The application currently allows posted lines to be replaced, and two inventory paths leave the subledger inconsistent with the warehouse or the report. Those are application-integrity failures, not merely missing screens.
