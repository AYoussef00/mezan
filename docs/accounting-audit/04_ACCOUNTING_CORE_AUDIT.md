# Accounting core audit

## Verdict

The ledger records balanced double-entry journals in integer cents and can produce a trial balance, general ledger, balance sheet, and income statement. It does not yet meet the control standard of a statutory accounting system, because posted history can be rewritten and profit is closed only inside reports.

## Chart of accounts

**Implemented**

- Five account types: asset, liability, equity, income, expense (`app/Enums/AccountType.php`).
- Hierarchy via `parent_id`, unique `code` per company, subtypes, normal balance, system flag, active flag (`database/migrations/2026_05_20_020336_create_accounts_table.php`).
- Saudi starter chart includes bank, AR, undeposited funds, inventory, AP, VAT payable, retained earnings, sales, and COGS (`app/Support/Defaults/SaudiDefaults.php`).
- System account type, subtype, and normal balance are frozen after use (`app/Actions/Accounting/SaveAccount.php`).
- Opening balance posts a two-line journal against Opening Balance Equity (`app/Actions/Accounting/PostAccountOpeningBalance.php`).

**Gaps**

- `Account::isLeaf()` exists and is not used by journal posting (`app/Models/Account.php`). The journal form loads active accounts, including parents.
- There is no `is_postable` column. A parent with children can receive postings, and reports show parent and child as separate lines with only their own activity.
- Control accounts are `is_system` rows resolved by subtype (`app/Services/Posting/ControlAccountResolver.php`). Manual journals can still post to retained earnings. The MCP proposal tool is stricter than the journal form.
- The Saudi chart is a renamed small-business chart. It is not a SOCPA or IFRS chart, and equity still includes owner contributions and owner draws.

## Double-entry rules

`JournalEntry::isBalanced()` requires equal debit and credit cents and a positive total.

```145:148:app/Models/JournalEntry.php
    public function isBalanced(): bool
    {
        return $this->totalDebitsCents() === $this->totalCreditsCents()
            && $this->totalDebitsCents() > 0;
    }
```

`JournalPoster::post()` runs in a transaction, rejects an already posted entry, rejects an unbalanced entry, rejects a locked date, and rejects a line whose account belongs to another company (`app/Services/Posting/JournalPoster.php`).

`JournalPoster::void()` creates a reversing entry dated on the void date, posts it, and marks the original voided. The original lines remain.

**Immutability failure**

The poster comment says a posted entry is immutable. The journal form contradicts that:

```1012:1060:resources/views/pages/journal/⚡form.blade.php
     * Save edits to an already-posted entry in place. The entry stays posted, so it
     * must remain balanced, out of any locked period and free of reconciled lines;
     ...
        $this->persist(post: false);
        ...
        $poster->recomputeAccounts($affectedAccountIds);
```

`SaveJournalEntry` deletes every line and recreates them. `InvoicePoster::repost()` documents the same design for invoices: “Mutates the existing journal entry: deletes its lines, rebuilds them.” The invoice form calls `repost()` when the invoice was already posted (`resources/views/pages/invoices/⚡form.blade.php`). The same repost pattern exists on bills, receipts, credit memos, vendor credits, sales receipts, cheques, deposits, and bill payments.

A professional ledger allows a posted entry to be reversed or supplemented. It does not allow the original lines to be deleted.

**Other journal gaps**

- Balance is enforced in application code. There is no database constraint that an entry balances.
- A journal line is not rejected by `JournalPoster` if both debit and credit are populated, provided the entry totals still match.
- `SaveJournalEntry` refuses to edit a source-linked entry, which protects document journals from the manual journal screen. Document screens have their own repost path.
- Duplicate posting of the same draft is rejected with `AlreadyPostedException`. There is no HTTP idempotency key.

## Period control

`Company::isLockedFor()` treats a date on or before `lock_date` as closed, unless an interactive override is active (`app/Models/Company.php`). `PeriodLockMode` can block or warn.

`TaxPeriodLockGuard` blocks documents dated in a filed tax period. It is used by invoice, bill, and similar posters. It is not called from `JournalPoster` or `SaveJournalEntry`. A manual journal can move VAT payable inside a filed period.

There is no year-end close. `ReportCalculator` states that LineLedger posts no closing entries and adds prior-year profit to retained earnings on reports.

## General ledger and statements

| Report | Status | Notes |
|---|---|---|
| Trial balance | Implemented | Built from posted lines. Prior-year profit is rolled into retained earnings on the report. |
| General ledger | Implemented | Date filters and running activity. P&L opening resets at fiscal-year start. |
| Balance sheet | Partial | Accrual statement with comparative column. Retained earnings is a report figure until someone journals the close. |
| Income statement | Implemented | Accrual and cash basis. Class, location, and fund filters. |
| Cash flow | Partial | Indirect method. Cash is bank accounts. The report checks that beginning cash plus change equals ending cash. |
| Statement of changes in equity | Missing for a Saudi company | Non-profit net-asset roll-forward and UK statutory equity statement exist. No for-profit Saudi SOCE. |
| AR aging / AP aging | Implemented | Current, 1–30, 31–60, 61–90, 90+. Unattributed control-account amounts can be shown. |
| Drill-down | Implemented | Reports link to `reports/transactions`. |
| Financial ratios | Partial | Current ratio, quick ratio, margins, DSO, DPO, cash runway, used by insights. |

Canadian GIFI and UK FRS 102 statements are implemented for those jurisdictions. No IFRS primary-statement pack was found.

## Opening balances

The opening-balance workspace maintains one journal that nets accounts to the as-of balance. AR, AP, and inventory are excluded and entered through opening documents and stock. Finalizing blocks further edits. The equity plug is found by English account name (`OpeningBalanceAccountResolver`), which is fragile if the account is renamed.

## Multi-currency

Foreign invoices, bills, receipts, and payments lock a rate and post home-currency cents. Realized gain or loss is posted on settlement. `CurrencyRevaluationService` revalues foreign bank, card, AR, and AP and reverses the next day. Other foreign monetary balances are not revalued. The once-per-date check is an application query; the revaluation table index is not unique.

## Audit trail

`AccountingAuditRecorder` appends a hash-chained row. `AccountingAuditLog` rejects update and delete. The nightly integrity command checks the chain and that posted lines net to zero (`app/Console/Commands/CheckLedgerIntegrity.php`).

The journal snapshot stores home cents, memo, contact, and tax code. It omits currency, FX rate, foreign cents, class, location, and fund. An in-place edit records the new snapshot. Because lines are deleted and reinserted, prior line identity is not preserved.

## Accounting-principle findings

1. **Double-entry arithmetic at post time:** sound, if the poster is the only writer.
2. **Historical integrity:** not sound, because repost and posted-journal edit replace lines.
3. **Matching and cut-off:** period lock exists. Warn mode and owner override weaken it. Filed VAT periods do not bind manual journals.
4. **Going-concern presentation:** balance sheet can balance by report logic while the retained-earnings account does not contain prior profit.
5. **Traceability:** source type and source id exist on journal entries. Repost keeps the journal id and replaces the economic content, so the link remains while the amounts change.
6. **Inventory and ledger agreement:** depends on costing services. See the inventory audit. Weighted-average valuation does not currently prove that agreement.

## What a controller can rely on today

A controller can rely on draft-to-post balance checks, void reversals, lock dates in block mode, and ledger reports, provided users do not edit posted documents and the period is locked after review. A controller cannot rely on the issued invoice, the journal, and the ZATCA XML remaining the same record after posting.
