# Project architecture

## Identity

| Item | Evidence |
|---|---|
| Application name in README | LineLedger |
| Local environment name | `.env.example` sets `APP_NAME=mezan` |
| Framework | Laravel `^13.7`, PHP `^8.5` (`composer.json`) |
| UI | Livewire 4, Flux, Blade, Tailwind |
| PDF | `barryvdh/laravel-dompdf`, TCPDF, FPDI |
| API auth | Company API keys on `/api/v1`; Laravel Passport is installed for MCP OAuth |
| License | AGPL-3.0-or-later |
| Database default in config | `sqlite` unless `DB_CONNECTION` is set (`config/database.php`). Production guidance in the README specifies MySQL 8. |

The README states the general ledger is the source of truth: posting documents write balanced journal entries, and reports read the ledger.

## Runtime shape

```
Browser
  -> routes/web.php  (Livewire pages under /{company}/...)
  -> EnsureCompanyMembership binds current_company
  -> CompanyScope filters company_id when that binding exists
  -> Actions save drafts
  -> Posters write journal lines and call JournalPoster
  -> Reports read posted journal lines

API client
  -> routes/api.php  (/api/v1, auth.api_key, ability scopes)
  -> same posters

Queue
  -> ZATCA submission, recurring documents, depreciation drafts,
     bank-statement import, backups, restores, reminders, insights
```

Company routes require `auth`, `verified`, `EnsureCompanyMembership`, `EnsureSectionEnabled`, `EnsureSectionAccess`, and `EnforceTwoFactor` (`routes/web.php`).

## Directory map

| Path | Role |
|---|---|
| `app/Models` | Eloquent entities: accounts, journals, documents, contacts, stock, tax, banking, assets |
| `app/Actions` | Draft save, convert, fulfill, opening balances |
| `app/Services/Posting` | Journal and document posters, tax calculator, period-lock override |
| `app/Services/Inventory` | FIFO and weighted-average costing |
| `app/Services/Reporting` | Trial balance, statements, aging, inventory reports, PDF |
| `app/Services/Zatca` | UBL, hash, QR, CSR, XAdES, Fatoora client |
| `app/Services/Tax` | Tax returns, UK VAT boxes, period lock after filing |
| `app/Services/OpeningBalances` | Opening trial balance synchronizer |
| `app/Hr` | Saudi HR and payroll calculation, separate from the older Canadian payroll models |
| `app/Enums/Country.php` | CA, US, GB, SA |
| `app/Support/Jurisdiction/JurisdictionProfile.php` | Feature gates by country |
| `resources/views/pages` | Livewire screens |
| `database/migrations` | Schema, including later Saudi fields (national address, ZATCA columns) |
| `routes/web.php`, `api.php`, `admin.php`, `hr.php`, `console.php` | HTTP and schedule |

## Tenancy model

Each organization is a `Company`. Users belong through `Membership`. `CompanyScope` adds `company_id = current_company` only when `current_company` is bound (`app/Scopes/CompanyScope.php`). Console commands, jobs, and seeders that do not bind the company must scope queries themselves. ZATCA jobs load invoices with `withoutGlobalScopes()` and then use the invoice’s own company.

Document lines and journal lines have no `company_id`. They inherit tenancy from the parent document. A direct query on `journal_lines` without joining the entry or the account is not tenant-scoped.

## Accounting architecture

`JournalPoster` is the posting chokepoint. Document posters:

1. Open a database transaction.
2. Build a `JournalEntry` and lines.
3. Call `JournalPoster::post()`.
4. Update document status and cached balances.
5. For inventory documents, call the costing service.

Money on the ledger is integer cents. Foreign documents store a locked `fx_rate` and foreign cents on journal lines.

Corrections have two paths:

- Void: `JournalPoster::void()` posts a reversing entry and stamps `voided_at`.
- Repost: several posters, including `InvoicePoster::repost()`, delete the posted journal’s lines and rebuild them.

The second path is the principal statutory-control weakness. See `04_ACCOUNTING_CORE_AUDIT.md`.

## Jurisdiction architecture

`Country` selects currency, timezone, chart defaults, and tax codes. `JurisdictionProfile::supports()` gates capabilities:

- ZATCA e-invoicing: Saudi Arabia only.
- UK VAT return and UK statutory accounts: United Kingdom only.
- GIFI, T2125, T5013, T3010, CRA filing: Canada, by filing profile.
- Canadian payroll capabilities: hard-coded false.

Saudi defaults seed a short chart, VAT codes, and payment methods including mada and cheque (`SaudiDefaults.php`).

## Frontend

The authenticated application is Livewire page components under `resources/views/pages`. Print routes are controllers. A customer portal lives under `/pay/{company}` with a passwordless customer guard. Site administration lives under `/admin` and is registered before the `{company}` prefix.

## Background processing

`routes/console.php` schedules recurring generation, depreciation drafts, report emails, payment reminders, FX fetch, backup prune, ledger integrity, insights, security monitoring, and failed-job monitoring. ZATCA submission is queued from invoice and credit-memo posting.

## What the architecture does well

The separation between draft actions and posters is clear. Reports are ledger-driven. Company membership is checked on tenant routes. Audit recording and nightly integrity checks show an intent to keep the books provable.

## Architectural limits

- Posted-document repost mutates history.
- Inventory quantity is company-wide. `Location` is a reporting dimension, not a warehouse.
- ZATCA is attached after GL posting, so the books and the tax authority can disagree.
- Jurisdiction features were added onto a Canadian product. Saudi screens still sit beside GIFI, T2125, cheques, and CRA-oriented tax-return copy.
- Authorization is mostly section middleware. Only three policy classes exist: `CompanyPolicy`, `DocumentFolderPolicy`, `ReportGroupPolicy`.
