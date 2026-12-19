# Security and SaaS audit

This is an architecture and control review of the accounting SaaS. It is not a penetration test. Secrets and environment values were not copied into this report.

## Authentication

- Session authentication uses Laravel Fortify.
- Two-factor authentication is available. `EnforceTwoFactor` forces enrolment for owners and admins only when the company requires it.
- Login devices and new-device notification exist.
- Site-admin impersonation exists and can be stopped from a dedicated route.
- Disabled accounts are signed out by middleware.

## Tenant isolation

Tenant pages require membership. `EnsureCompanyMembership` binds the current company. Models using `BelongsToCompany` receive `CompanyScope`.

Residual risks:

- Scope is inactive when the company is not bound.
- Line tables are not independently scoped.
- Some company-owned records intentionally omit the scope, including security logs and invitations. Those paths need explicit authorization, which this audit did not exhaustively retest.
- Jobs that call `withoutGlobalScopes()` must continue to key off the record’s company.

No cross-tenant read was demonstrated in this audit. The design is fail-open for unscoped console and job queries, which is the main isolation weakness.

## Authorization

Roles are owner, admin, accountant, and custom. Owner and admin reach every section. Accountant reaches every section except settings. Custom roles store a section list. `CompanyPermission` covers company update, delete, and invitations only.

There is no separate permission for posting, voiding, locking a period, or completing a bank reconciliation. An accountant who can open invoices can reach the posting actions exposed by that section, subject to page-level checks that were not all re-read.

Only three Laravel policies exist. Most authorization is middleware and page guards.

Opening balances and the accounting audit-log report are restricted to the owner.

## API

`/api/v1` uses company API keys, hashed at rest, with ability scopes and optional expiry. Write routes respect edit locks. The OpenAPI document is public and does not include secrets.

Passport is installed for MCP OAuth, not as the v1 accounting API.

There is no general `Idempotency-Key` middleware. A retried create can duplicate a draft unless the client checks first. Posting the same document twice is rejected after the first post.

## Audit and monitoring

- Accounting audit log is append-only and hash-chained.
- Security log records authentication events and is scanned hourly.
- Failed jobs and scheduler failures alert operators.
- Nightly ledger integrity check emails operators on failure.

The accounting snapshot omits foreign-currency and dimension fields, and in-place edits weaken the evidentiary value of the trail.

## Sensitive data

ZATCA private keys and CSIDs are company settings. This audit did not verify encryption at rest for those fields. The CSR generator writes key material during onboarding. Production handling must keep private keys encrypted and out of logs. No key values were inspected.

Attachments are downloaded only after company and section checks. Safe types can be opened inline with `nosniff`.

## SaaS operations

| Capability | Status |
|---|---|
| Company onboarding wizard | Implemented |
| Company switching | Implemented |
| Invitations | Implemented |
| Subscription plans and expiry gate | Implemented, per user rather than per company |
| Feature flags by jurisdiction | Implemented |
| Plan-based feature restriction for ZATCA | Not found |
| Backup and restore | Implemented |
| Notifications and queued jobs | Implemented |
| Customer portal | Implemented |

Subscription expiry is stored on the user. A company with several users can have inconsistent access if one user’s subscription ends. Confirm the commercial model before launch.

## Financial-transaction security

The important financial risks are control risks more than login risks:

- Posted documents can be edited by a user who can open the form.
- Period lock can warn instead of block.
- Credit limits do not block.
- Duplicate supplier invoices do not block.
- ZATCA submission is asynchronous and does not freeze the invoice.

## Security conclusion

Authentication, membership checks, API key hashing, audit logging, and operational monitoring are a reasonable SaaS baseline. The platform is not ready for paying customers while financial history is mutable and accountant access is effectively full operational access. Tenant isolation should be made fail-closed for unbound company context before a multi-customer production launch.
