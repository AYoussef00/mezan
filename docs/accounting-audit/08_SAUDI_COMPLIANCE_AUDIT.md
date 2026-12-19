# Saudi VAT and ZATCA audit

This assessment separates legal requirements from product features. It does not certify the product. ZATCA compliance depends on the taxpayer’s wave, the invoice type, onboarding, and the technical specifications in force. The code was inspected against those known requirements. No live Fatoora submission was made.

## What Saudi VAT-registered businesses generally need

- Charge 15% on standard-rated supplies, and identify zero-rated, exempt, and out-of-scope supplies.
- Keep input and output VAT records and prepare the VAT return.
- Issue tax invoices and simplified tax invoices with the required fields.
- Phase 1: generate and store electronic invoices, including a QR code.
- Phase 2, when the taxpayer is in an integration wave: onboard an e-invoicing solution, cryptographically stamp invoices, clear standard invoices before sharing them, and report simplified invoices.
- Credit notes and debit notes linked to the original invoice.
- Arabic invoice content is required for the tax invoice fields specified by ZATCA. Hijri dates are not universally mandatory on every field; Gregorian issue dates are used in the technical specifications. This audit does not treat missing Hijri display as a standalone legal failure.

## VAT configuration

Saudi defaults seed (`app/Support/Defaults/SaudiDefaults.php`):

| Code | Rate | Recoverable |
|---|---|---|
| VAT Standard VAT (15%) | 15% | Yes |
| ZR Zero-rated | 0% | Yes |
| EX Exempt | 0% | No |

Agency name is Zakat, Tax and Customs Authority. Account 2200 is VAT Payable. Home currency is SAR.

`TaxCalculator` computes exclusive tax on the discounted subtotal and adds it to the total. Inclusive tax exists on expenses through `amount_includes_tax`. Sales documents are exclusive.

**Missing VAT treatments**

- Reverse charge.
- Out-of-scope.
- VAT exemption reason codes required on e-invoices for zero, exempt, and out-of-scope lines.
- A Saudi VAT return. `JurisdictionCapability::VatReturn` is true only for the United Kingdom. `VatReturnBoxes` is the HMRC nine-box return.

Saudi companies can use the generic tax-return screens, which record collected tax, recoverable tax, net owing, and payment. The in-app tax-return documentation describes a Canadian GST/HST filing. That is a bookkeeping record of a filing, not a ZATCA VAT return.

The sales-tax report shows tax collected and input tax by agency. It is useful for review and is not a filed return.

## Books versus e-invoice tax category

The ledger can store the correct tax amount from `rate_basis_points`. The UBL builder does not read that field.

```97:98:app/Services/Zatca/UblInvoiceBuilder.php
            $lineRate = (float) ($line->taxCode?->rate ?? $rate);
            $this->append($dom, $classified, 'cbc:ID', $lineRate > 0 ? 'S' : 'Z');
```

`TaxCode` fillable fields and casts use `rate_basis_points`. There is no `rate` attribute or accessor. Eloquent therefore returns null for `taxCode->rate`.

`dominantTaxRateFromLines()` treats a missing rate as zero and, if no line has a positive rate, returns `15.0`. The line then falls back to that 15% rate. Category `E` and `O` are never written. A zero-rated invoice can carry `tax_cents = 0` in the totals and `Percent = 15.00` with category `S` in the XML.

This is a critical compliance defect. It affects invoices and credit notes, because both builders use the same rate lookup.

## ZATCA document types

Implemented types (`app/Enums/ZatcaDocumentType.php`):

- Simplified tax invoice, UBL 388, transaction code `0200000`
- Standard tax invoice, UBL 388, transaction code `0100000`
- Simplified credit note, UBL 381
- Standard credit note, UBL 381

Missing: debit note, UBL 383. Third-party, nominal, export, summary, and self-billed flags are fixed at zero in the transaction code.

Buyer type is inferred from a 15-digit contact tax number (`ZatcaDocumentTypeResolver`). There is no user override. A B2B customer without a stored VAT number can be classified as simplified.

## Phase 1

Implemented in part:

- Seller name, VAT number, timestamp, totals, and TLV tags 1–5 (`TlvQrEncoder`).
- QR printed on the invoice PDF when a payload exists.
- UUID stored on the invoice.

Defects:

- The QR timestamp is formatted in the company timezone and then suffixed with `Z`, which labels local time as UTC (`ZatcaSubmissionService`).
- Sales receipts are not processed.
- Phase 1 generation is skipped when the company has no 15-digit VAT number or seller name.

## Phase 2 components present in code

- UBL 2.1 invoice and credit-note builders.
- ICV and previous-invoice hash references.
- SHA-256 invoice hash after canonicalization.
- XAdES signing with the company certificate.
- QR tags 6–8 when hash, signature, and public key exist. Tag 9 is not implemented.
- Reporting endpoint for simplified documents and clearance endpoint for standard documents (`FatooraClient`).
- Compliance CSID request using CSR and OTP.
- Simulation and production base URLs in configuration.

## Phase 2 gaps that block a compliance claim

**CSR.** `CsrGenerator` creates an EC P-256 key and a CSR with a basic distinguished name. The class comment states that the PHP OpenSSL API cannot set the ZATCA template OID or subject alternative name. VAT, EGS serial, and solution name are written as PEM comments, then stripped before base64 encoding. A Fatoora OTP onboarding against this CSR should be expected to fail until a compliant CSR is produced.

**Onboarding sequence.** The client can request a compliance CSID. There is no compliance-invoice check call and no production CSID request. The settings page stores the compliance CSID into the credential fields used for reporting. `isReadyForReporting()` treats whatever is stored as the live credential.

**Clearance before delivery.** The submission service comment says a standard invoice requires clearance before customer delivery. Posting queues the job and does not wait. The invoice is already posted, and the PDF can be printed while status is queued or failed.

**Immutability.** ZATCA requires that an issued invoice not be altered. Posted invoices can be reposted. Repost does not regenerate or resubmit the e-invoice.

**Hash chain.** ICV and previous hash are advanced after local XML storage and before the API result is known. A failure still consumes the chain. Reprocessing allocates a new ICV. There is no lock around `nextIcv`.

**Retry.** Jobs declare `$tries = 3`, but `processPostedInvoice` catches signing and HTTP failures and stores `failed` or `local_only`. The job then completes successfully, so the queue does not retry.

**Addresses.** Supplier building number is hardcoded `0000`. Street is `address_line1` or `NA`. District reuses the city. Buyer national-address columns on the contact are not read. Company national-address fields were not found on `Company`.

**Language.** Invoice PDFs can shape Arabic for DomPDF. The UBL item name is the line description. There is no enforced Arabic item name or bilingual tax-invoice layout matching the ZATCA field set.

**Sales receipts and edits.** Cash sales and post-issue edits sit outside the e-invoice lifecycle.

## Other Saudi presentation items

| Item | Status |
|---|---|
| SAR | Implemented for Saudi companies |
| Asia/Riyadh default timezone | Implemented |
| mada payment method | Seeded |
| Company tax number | Stored on `companies.tax_number` |
| Arabic UI | Locale support exists; this audit did not certify every screen |
| Hijri dates | No Hijri date handling found in `app/` |
| Cheques | Still seeded and labelled for Saudi companies |

## Compliance conclusion

The books can calculate 15% VAT. The e-invoicing module is a partial implementation with a tax-category defect, incomplete onboarding, and no debit notes. The product is not ready to be offered as ZATCA Phase 1 or Phase 2 compliant. A Saudi VAT-registered customer would still need a compliant e-invoicing process outside this system until the defects in `10_GAP_REGISTER.md` are closed and independently tested against the Fatoora sandbox.
