# Recommended roadmap

This roadmap is the implementation sequence implied by the gap register. It does not authorize code changes by itself.

## P0 — Before any paying Saudi customer

1. Make posted journals, invoices, bills, receipts, credit memos, and vendor credits immutable. Remove in-place repost.
2. Fix ZATCA tax category and rate mapping, and add tests for standard, zero-rated, and exempt lines.
3. Stop sales-receipt cash sales from bypassing e-invoicing, or disable sales receipts for Saudi VAT companies.
4. Block customer delivery of a standard invoice until clearance succeeds, once Phase 2 is enabled.
5. Repair ZATCA onboarding: compliant CSR, compliance checks, production CSID, idempotent hash chain, real retries.
6. Reverse stock and inventory on vendor credits.
7. Make inventory valuation follow FIFO or weighted average, and add a reconciliation to the inventory asset.
8. Correct sales-return cost to the original issue cost.
9. Publish a limitation statement: no warehouses, no debit notes, no Saudi VAT return, payroll not posted, until those items ship.

## P1 — Required for a credible Saudi commercial launch

1. Debit notes with VAT and ZATCA submission.
2. National address on company, customer, and UBL.
3. Saudi VAT return with drill-down.
4. Year-end close and retained-earnings posting.
5. Leaf-only posting and parent roll-up.
6. Filed-period lock on manual journals.
7. Hard duplicate supplier-invoice control.
8. Action-level permissions for post, void, lock, and reconciliation.
9. Decide payroll: either post it with GOSI, or remove it from the Saudi offer.
10. Goods receipt and delivery, or a documented services-only launch segment.
11. Explode bundles or hide the bundle type.
12. QR timestamp correction and Arabic tax-invoice field completeness.

## P2 — Competitive maturity against SMACC and Qoyod

1. Warehouses, stock transfers, and counts by location.
2. Three-way match and purchase-price variance.
3. Credit-limit enforcement.
4. Supplier advances as an asset.
5. Reverse charge.
6. Statement of changes in equity.
7. Approval workflows.
8. Fixed-asset post, disposal, and transfer.
9. Hide Canadian and UK filing screens from Saudi companies.
10. Units of measure, barcodes, and batch or serial tracking where the target industry needs them.

## P3 — Later

- Partial quotation conversion.
- Live bank feeds, only after Saudi bank coverage is verified.
- POS, only if the product strategy includes retail tills.
- Additional depreciation methods.
- Financial-ratio pack on the statements themselves.

## Twenty most important missing or broken features

1. Immutable posted ledger
2. Correct ZATCA tax categories
3. Production ZATCA onboarding and clearance
4. Sales-receipt e-invoicing
5. Purchase-return inventory reversal
6. Costing-method valuation report
7. Original-cost sales returns
8. Debit notes
9. Saudi VAT return
10. National address on e-invoices
11. Year-end close
12. Goods receipt and GRNI
13. Delivery notes
14. Warehouses and transfers
15. Three-way match
16. Ledger payroll with GOSI
17. Action-level financial permissions
18. Bundle explosion
19. Physical stock counts
20. Statement of changes in equity

## Highest competitive advantage

The existing ledger, banking, and document posters are the asset. The advantage comes from putting a correct Saudi e-invoice and VAT return on that ledger, and making warehouse quantity agree with the inventory asset. POS, feeds, and manufacturing are secondary until those controls are true.

## Suggested release gates

| Gate | Condition |
|---|---|
| Internal pilot | P0 items 1, 2, 6, and 7 fixed; ZATCA left off |
| Saudi VAT pilot without claiming Phase 2 | P0 complete except production onboarding; Phase 2 disabled; limitation statement signed |
| Paid Saudi launch | All P0 and the P1 compliance items: debit notes, national address, VAT return, clearance |
| Competitive launch | P2 warehouses, match, and permissions |
