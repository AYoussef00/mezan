# STEP 01 — Posted financial transaction immutability

**19 December 2026 · Implemented · Core immutability gate green on `lineledger_test`**

GAP-001 is closed for application and database enforcement on MariaDB/MySQL. Opening balances and QuickBooks full-history imports no longer treat the live ledger as an editable workspace after posting. Corrections remain void/reversal, settlement projections, reconciliation clearing, and ZATCA/compliance metadata.

**Production books were not migrated or rewritten** during this work (verified: 141 posted journals; account balance sum 253082300 cents; zero posted-immutability triggers on live `lineledger`).

## What shipped

### Shared lock
- `App\Services\Posting\PostingGuard::lock()` / `lockDraft()` — reload under `lockForUpdate`, reject any non-draft posted indicator.
- `App\Exceptions\Posting\PostedRecordLockedException` — client-safe, HTTP **409** on `api/*` (with `AlreadyPostedException`).

### Initial post
- `JournalPoster::post()` locks the draft entry before balance/period checks.
- Document posters that previously used `repost()` now throw `PostedRecordLockedException`.
- Expense / transfer / stock adjustment / tax-return-payment posters and save actions lock drafts the same way.

### Model guards
- `PostedRecordObserver` on journals, journal lines, financial headers and child lines.
- Persisted row state is authoritative (stale in-memory draft resets cannot unpost).
- Allowed after post: void stamps, settlement (`amount_paid_cents` / `reconciled_cents` / paid status), bank clearing columns, reminders/public token, ZATCA fields, Stripe ids.

### Database (non-destructive)
- Migration `2026_12_19_020000_protect_posted_financial_records.php` installs BEFORE INSERT/UPDATE/DELETE triggers on journal and document tables when the driver is `mysql`.
- No history rewrite, no balance recompute, no data backfill.
- Initial posting remains legal: draft headers/lines, then seal; journal lines may flip `is_posted`/`entry_date` only while the parent is already posted and financial amounts are unchanged.
- Session flag `@lineledger_posted_guard_bypass` exists for restore/test staging only; application code never sets it.

### Lifecycle dependencies
- Opening balances: draft targets/details; atomic finalize posts once; sealed/legacy workspaces are read-only.
- QuickBooks: run-scoped staging; abandon drops staging only; finalize posts then discards staging.
- Merges/purge: `PostedHistory` refuses merges or purges that would touch posted history.
- Restore: stage draft financial rows, deferred FKs, then seal.
- Bank memo / foreign-memo maintenance: report posted gaps; do not rewrite posted lines.

### UX / API
- Posted edit routes redirect to read-only detail.
- API update/post/destroy on posted drafts conflict with 409; DELETE does not auto-void.

## Migrations

| File | Effect on existing data |
|------|-------------------------|
| `2026_12_19_010000_create_opening_balance_details_table.php` | Creates empty staging table |
| `2026_12_19_020000_protect_posted_financial_records.php` | Triggers only; no row updates |

Apply against an isolated database first (`lineledger_test` / dedicated upgrade DB). Do **not** run against production until the targeted suite below is green on that environment.

## Verification (isolated `lineledger_test`)

Passed on this branch (representative counts):

| Suite | Result |
|-------|--------|
| Posted invoice immutability | 19 passed |
| Repost / journal posting / journal edit-delete / reconciliation edit / line ownership | 42 passed |
| Opening balances + upgrade + integrity + bank/FX memo maintenance | 86 passed |
| Migration full-history + API invoice/journal lifecycle + posted deletion + bill payments | 54 passed |
| Restore round-trip + cheque/deposit/expense/transfer + edit posted cheque | 36 passed |

Unrelated restore coverage gaps still failing (not introduced by the immutability triggers): `invoices.public_token` unique handling, `credit_memos.source_invoice_id` FK map, missing `EmployeePayrollProfileFactory`.

Production snapshot (live `lineledger`, never migrated by this work): **141** posted journals; balance sum **253082300** cents; **0** posted-immutability triggers.

## Remaining follow-ups (non-blocking for the invariant)

- Apply `2026_12_19_*` migrations to production only after a dedicated upgrade window; triggers are additive and do not rewrite rows.
- Legacy posted bank memos / missing foreign reversal memos are **reported**, not auto-healed.
- Fix restore unique/FK coverage for `public_token` and `credit_memos.source_invoice_id` separately.
