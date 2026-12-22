<?php

namespace App\Services\Posting;

use App\Actions\Sales\ReleaseEstimateFromInvoice;
use App\Actions\Sales\SalesOrderReservations;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\CreditMemoStatus;
use App\Enums\InvoiceStatus;
use App\Enums\JurisdictionCapability;
use App\Enums\ReceiptStatus;
use App\Enums\ZatcaSubmissionStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Jobs\Zatca\SubmitZatcaInvoiceJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ReceiptApplication;
use App\Models\StockMovement;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts an invoice to the GL.
 *   DR  Accounts Receivable                total
 *   CR    Income (per-account, grouped)    line_subtotal
 *   CR    Tax Payable (per-agency, grouped) line_tax
 */
class InvoicePoster
{
    use Concerns\PlugsForeignRounding;
    use Concerns\SplitsLineTax;

    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected TaxPeriodLockGuard $taxLockGuard,
        protected InventoryCostingFactory $costingFactory,
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected ReleaseEstimateFromInvoice $releaseEstimates,
    ) {}

    public function post(Invoice $invoice): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($invoice) {
            PostingGuard::lockDraft($invoice);
            $invoice->load('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'company', 'contact');

            if ($invoice->company->isLockedFor(CarbonImmutable::parse($invoice->invoice_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($invoice->invoice_date),
                    CarbonImmutable::parse($invoice->company->lock_date),
                );
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $invoice->company_id,
                $invoice->lines->flatMap(fn ($line) => [$line->tax_code_id, $line->secondary_tax_code_id]),
                CarbonImmutable::parse($invoice->invoice_date),
            );

            $invoice->recalculateTotals();

            if ($invoice->lines->isEmpty() || $invoice->total_cents <= 0) {
                throw new RuntimeException('Invoice has no lines or zero total; cannot post.');
            }

            SalesOrderReservations::validateInvoice($invoice);

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($invoice->company),
                'entry_date' => $invoice->invoice_date,
                'memo' => 'Invoice '.$invoice->invoice_no.' — '.$invoice->contact->display_name,
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
            ]);

            $order = $this->writeArAndRevenueLines($invoice, $entry, 0);

            $order = $this->writeCogsAndIssues($invoice, $entry, $order);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $invoice->forceFill([
                'status' => InvoiceStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            if ($invoice->company->auto_apply_customer_credits && ! $invoice->is_opening_balance) {
                $this->autoApplyCustomerCredits($invoice);
            }

            $invoice->contact->recomputeArBalance();

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $invoice->company_id,
                AuditAction::InvoicePosted,
                $invoice,
                [
                    'invoice_no' => $invoice->invoice_no,
                    'invoice_date' => optional($invoice->invoice_date)->toDateString(),
                    'total_cents' => (int) $invoice->total_cents,
                    'subtotal_cents' => (int) $invoice->subtotal_cents,
                    'tax_cents' => (int) $invoice->tax_cents,
                    'contact_id' => (int) $invoice->contact_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            $this->queueZatcaSubmission($invoice);

            return $entry;
        }));
    }

    /**
     * After a successful post, queue ZATCA preparation for Saudi companies:
     * document-type resolution, TLV QR, optional XAdES, then Reporting (B2C)
     * or Clearance (B2B) when the company has onboarded its own CSID.
     */
    protected function queueZatcaSubmission(Invoice $invoice): void
    {
        $company = $invoice->company;
        if (! $company?->supports(JurisdictionCapability::ZatcaEInvoicing)) {
            return;
        }

        if (! config('zatca.enabled')) {
            return;
        }

        $invoice->forceFill([
            'zatca_status' => ZatcaSubmissionStatus::Queued,
        ])->save();

        SubmitZatcaInvoiceJob::dispatch((int) $invoice->id);
    }

    public function repost(Invoice $invoice): JournalEntry
    {
        throw new PostedRecordLockedException;
    }

    /**
     * Void: write reversing JE, mark invoice voided, drop applied receipts.
     */
    public function void(Invoice $invoice, ?CarbonImmutable $voidDate = null): void
    {
        DB::transaction(fn () => AuditMute::silence(function () use ($invoice, $voidDate) {
            PostingGuard::lock($invoice);
            $invoice->load('journalEntry', 'company', 'lines');

            if (! $invoice->journal_entry_id) {
                throw new RuntimeException('Invoice is not posted.');
            }

            if ($invoice->status === InvoiceStatus::Void) {
                throw new RuntimeException('Invoice is already voided.');
            }

            if ($invoice->amount_paid_cents > 0) {
                throw new RuntimeException('Cannot void an invoice with applied payments. Unapply receipts first.');
            }

            if (CreditMemo::query()->where('source_invoice_id', $invoice->id)
                ->where('status', CreditMemoStatus::Posted->value)->lockForUpdate()->first()) {
                throw new PostingValidationException(__('sales_stock.void_credits_first'));
            }

            $reversal = $this->journalPoster->void($invoice->journalEntry, $voidDate, "Void of invoice {$invoice->invoice_no}");
            $this->reverseStockMovementsForInvoice($invoice, $reversal);
            SalesOrderReservations::restore($invoice);

            $invoice->forceFill([
                'status' => InvoiceStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            $this->releaseEstimates->handle($invoice);

            $invoice->contact->recomputeArBalance();

            $this->auditRecorder->record(
                (int) $invoice->company_id,
                AuditAction::InvoiceVoided,
                $invoice,
                [
                    'invoice_no' => $invoice->invoice_no,
                    'voided_at' => optional($invoice->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $invoice->journal_entry_id,
                ],
                $invoice->journalEntry,
            );
        }));
    }

    /**
     * Write the AR debit and the revenue + tax credits, converting to home cents
     * for foreign invoices and carrying the original foreign amount as a memo.
     *
     * For the home currency the rate is "1", so every conversion is a no-op and
     * this produces byte-identical lines to the pre-multicurrency poster. For a
     * foreign invoice the AR debit is the converted total and the credits are the
     * converted legs; any ±1¢ rounding between the two is plugged onto the
     * largest credit leg so the entry balances exactly in home cents.
     */
    protected function writeArAndRevenueLines(Invoice $invoice, JournalEntry $entry, int $order): int
    {
        $isForeign = $invoice->isForeignCurrency();
        $currency = $isForeign ? mb_strtoupper((string) $invoice->currency_code) : null;
        $rate = $isForeign ? $this->lockRate($invoice) : '1';

        $ar = $this->controlAccounts->resolve($invoice->company, AccountSubtype::AccountsReceivable, $invoice->currency_code);

        $totalForeign = (int) $invoice->total_cents;
        $arHome = Currency::toHomeCents($totalForeign, $rate);

        $entry->lines()->create([
            'account_id' => $ar->id,
            'debit_cents' => $arHome,
            'credit_cents' => 0,
            'memo' => 'AR — '.$invoice->contact->display_name,
            'contact_id' => $invoice->contact_id,
            'line_order' => $order++,
            ...Currency::lineMemo($currency, $rate, $totalForeign, 0),
        ]);

        // A document-level discount posts as its own debit to a "Sales Discounts"
        // contra-revenue account, so gross income stays visible on the P&L.
        $discountForeign = (int) $invoice->document_discount_cents;
        $discountHome = $discountForeign > 0 ? Currency::toHomeCents($discountForeign, $rate) : 0;

        if ($discountForeign > 0) {
            $entry->lines()->create([
                'account_id' => $this->salesDiscountsAccount($invoice->company)->id,
                'debit_cents' => $discountHome,
                'credit_cents' => 0,
                'memo' => 'Sales discount',
                'line_order' => $order++,
                ...Currency::lineMemo($currency, $rate, $discountForeign, 0),
            ]);
        }

        /** @var list<array{account_id: int, class_id: ?int, location_id: ?int, foreign: int, home: int, memo: ?string}> $legs */
        $legs = [];

        foreach ($this->incomeByAccount($invoice) as $income) {
            $legs[] = ['account_id' => $income['account_id'], 'class_id' => $income['class_id'], 'location_id' => $income['location_id'], 'foreign' => $income['cents'], 'home' => Currency::toHomeCents($income['cents'], $rate), 'memo' => null];
        }

        foreach ($this->taxByAgencyPayableAccount($invoice) as $payableAccountId => $foreignCents) {
            if ($foreignCents === 0) {
                continue;
            }

            // Tax payable is a system/aggregate leg — never dimension-tagged.
            $legs[] = ['account_id' => $payableAccountId, 'class_id' => null, 'location_id' => null, 'foreign' => $foreignCents, 'home' => Currency::toHomeCents($foreignCents, $rate), 'memo' => 'Sales tax'];
        }

        // Credits must balance the AR debit plus the discount debit.
        $this->applyRoundingPlug($legs, $arHome + $discountHome);

        foreach ($legs as $leg) {
            // A leg that nets negative (a discount or credit line on a
            // contra-revenue account) is a DEBIT to that account, never a
            // negative credit.
            $isDebit = $leg['home'] < 0;

            $entry->lines()->create([
                'account_id' => $leg['account_id'],
                'debit_cents' => $isDebit ? -$leg['home'] : 0,
                'credit_cents' => $isDebit ? 0 : $leg['home'],
                'memo' => $leg['memo'],
                'line_order' => $order++,
                'class_id' => $leg['class_id'],
                'location_id' => $leg['location_id'],
                ...($isDebit
                    ? Currency::lineMemo($currency, $rate, -$leg['foreign'], 0)
                    : Currency::lineMemo($currency, $rate, 0, $leg['foreign'])),
            ]);
        }

        if ($isForeign) {
            $invoice->forceFill(['fx_rate' => $rate, 'home_total_cents' => $arHome])->save();
        }

        return $order;
    }

    /**
     * Lock the invoice's exchange rate: reuse the stored rate if present; otherwise
     * resolve it for the invoice date and
     * persist it on the invoice.
     */
    protected function lockRate(Invoice $invoice): string
    {
        if ($invoice->fx_rate !== null) {
            return (string) $invoice->fx_rate;
        }

        $rate = $this->exchangeRates->rateFor(
            $invoice->company,
            (string) $invoice->currency_code,
            CarbonImmutable::parse($invoice->invoice_date),
        );

        $invoice->forceFill(['fx_rate' => $rate])->save();

        return $rate;
    }

    /**
     * Revenue grouped by the composite (account, class, location) so two lines on
     * the same income account but different dimensions post as separate GL legs.
     * With no dimensions every key collapses to the account, reproducing the
     * pre-dimension grouping byte-for-byte.
     *
     * @return list<array{account_id: int, class_id: ?int, location_id: ?int, cents: int}>
     */
    protected function incomeByAccount(Invoice $invoice): array
    {
        $grouped = [];

        foreach ($invoice->lines as $line) {
            $key = $line->account_id.':'.($line->class_id ?? '').':'.($line->location_id ?? '');
            $grouped[$key] ??= [
                'account_id' => (int) $line->account_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'cents' => 0,
            ];
            $grouped[$key]['cents'] += (int) $line->line_subtotal_cents;
        }

        return array_values($grouped);
    }

    /**
     * @return array<int, int>
     */
    protected function taxByAgencyPayableAccount(Invoice $invoice): array
    {
        $grouped = [];

        // Each line's primary and secondary taxes (e.g. GST + PST) credit their
        // own agency's payable account, shown separately rather than merged.
        foreach ($invoice->lines as $line) {
            $this->addTaxesByPayable($grouped, [
                [$line->taxCode, (int) $line->line_tax_cents],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ]);
        }

        return $grouped;
    }

    protected function recomputeStatus(Invoice $invoice): void
    {
        if ($invoice->balanceCents() <= 0 && $invoice->settledCents() > 0) {
            $invoice->status = InvoiceStatus::Paid;
        } elseif ($invoice->settledCents() > 0) {
            $invoice->status = InvoiceStatus::Partial;
        } else {
            $invoice->status = InvoiceStatus::Posted;
        }

        $invoice->save();
    }

    /**
     * Consume oldest unapplied customer receipts to pay down this invoice.
     *
     * Creates ReceiptApplication rows and updates the invoice's amount_paid /
     * status. The GL is already correct — receipts originally credited AR — so
     * this only retroactively attaches the credit to a specific invoice.
     *
     * A payment's credit is what it neither applied nor refunded: credit paid
     * back to the customer is gone and must not pay this invoice too. Refund
     * receipts carry no credit of their own and are skipped. The receipt rows
     * are locked so a refund being recorded at the same moment can't spend the
     * same credit.
     */
    protected function autoApplyCustomerCredits(Invoice $invoice): void
    {
        $balance = (int) $invoice->total_cents - (int) $invoice->amount_paid_cents;
        if ($balance <= 0) {
            return;
        }

        $receipts = CustomerReceipt::query()
            ->where('contact_id', $invoice->contact_id)
            ->where('status', ReceiptStatus::Posted->value)
            ->where('receipt_date', '<=', $invoice->invoice_date)
            ->where('amount_cents', '>', 0)
            ->whereNull('credit_memo_id')
            ->whereNull('refunded_receipt_id')
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'amount_cents']);

        if ($receipts->isEmpty()) {
            return;
        }

        $appliedSumByReceipt = ReceiptApplication::query()
            ->whereIn('customer_receipt_id', $receipts->pluck('id'))
            ->groupBy('customer_receipt_id')
            ->selectRaw('customer_receipt_id, SUM(amount_cents) AS applied_cents')
            ->pluck('applied_cents', 'customer_receipt_id');

        $refundedByReceipt = CustomerReceipt::refundedCentsByReceipt($receipts->pluck('id')->all());

        $newlyApplied = 0;

        foreach ($receipts as $receipt) {
            if ($balance <= 0) {
                break;
            }

            $unapplied = (int) $receipt->amount_cents
                - (int) ($appliedSumByReceipt[$receipt->id] ?? 0)
                - ($refundedByReceipt[$receipt->id] ?? 0);
            if ($unapplied <= 0) {
                continue;
            }

            $apply = min($unapplied, $balance);

            ReceiptApplication::create([
                'customer_receipt_id' => $receipt->id,
                'invoice_id' => $invoice->id,
                'amount_cents' => $apply,
            ]);

            $balance -= $apply;
            $newlyApplied += $apply;
        }

        if ($newlyApplied === 0) {
            return;
        }

        $invoice->forceFill([
            'amount_paid_cents' => min(
                (int) $invoice->amount_paid_cents + $newlyApplied,
                (int) $invoice->total_cents,
            ),
        ])->save();

        $this->recomputeStatus($invoice);
    }

    /**
     * For each tracked-inventory line: record a stock issue (consuming layers / avg
     * cost) and accumulate the cost grouped by (cogs_account, inventory_account)
     * pair. Then write the COGS/Inventory journal lines. Returns the next line_order.
     */
    protected function writeCogsAndIssues(Invoice $invoice, JournalEntry $entry, int $order): int
    {
        $costing = $this->costingFactory->for($invoice->company);
        $byPair = [];

        foreach ($invoice->lines as $line) {
            $item = $line->item;
            if (! $item?->track_inventory) {
                continue;
            }
            if ((float) $line->quantity <= 0) {
                continue;
            }

            $cogsAccountId = (int) ($item->cogs_account_id ?? $invoice->company->default_cogs_account_id ?? 0);
            $invAccountId = (int) ($item->inventory_asset_account_id ?? $invoice->company->default_inventory_asset_account_id ?? 0);

            if (! $cogsAccountId || ! $invAccountId) {
                throw new RuntimeException("Item '{$item->name}' is tracked but missing COGS or Inventory account configuration.");
            }

            $warehouse = WarehouseAccess::resolve($invoice->company_id, $line->warehouse_id, 'issue');
            if (! $line->warehouse_id) {
                $line->update(['warehouse_id' => $warehouse->id]);
            }
            $ctx = MovementContext::for(
                $invoice->invoice_date,
                Invoice::class,
                $invoice->id,
                $line->id,
                $entry->id,
                "Invoice {$invoice->invoice_no}",
                warehouseId: $warehouse->id,
            );

            // The costing engine checks free stock under the balance lock.
            // A failed issue rolls this release back with the rest of the post.
            if ($line->sales_order_line_id) {
                SalesOrderReservations::release($line->salesOrderLine, $line->quantity);
            }
            $result = $costing->recordIssue($item, (string) $line->quantity, $ctx);

            $key = $cogsAccountId.':'.$invAccountId.':'.($line->class_id ?? '').':'.($line->location_id ?? '');
            $byPair[$key] ??= ['cogs' => $cogsAccountId, 'inv' => $invAccountId, 'class_id' => $line->class_id, 'location_id' => $line->location_id, 'cost' => 0];
            $byPair[$key]['cost'] += (int) $result['cost_cents'];
        }

        foreach ($byPair as $pair) {
            if ($pair['cost'] === 0) {
                continue;
            }

            $entry->lines()->create([
                'account_id' => $pair['cogs'],
                'debit_cents' => $pair['cost'],
                'credit_cents' => 0,
                'memo' => 'COGS',
                'line_order' => $order++,
                'class_id' => $pair['class_id'],
                'location_id' => $pair['location_id'],
            ]);
            $entry->lines()->create([
                'account_id' => $pair['inv'],
                'debit_cents' => 0,
                'credit_cents' => $pair['cost'],
                'memo' => 'Inventory consumed',
                'line_order' => $order++,
                'class_id' => $pair['class_id'],
                'location_id' => $pair['location_id'],
            ]);
        }

        return $order;
    }

    protected function reverseStockMovementsForInvoice(Invoice $invoice, JournalEntry $reversal): void
    {
        $costing = $this->costingFactory->for($invoice->company);

        $movements = StockMovement::query()
            ->where('company_id', $invoice->company_id)
            ->where('journal_entry_id', $invoice->journal_entry_id)
            ->whereNull('reversal_of_movement_id')
            ->orderByDesc('id')
            ->get();

        foreach ($movements as $movement) {
            WarehouseAccess::resolve($invoice->company_id, $movement->warehouse_id, 'receive');
            $costing->reverse($movement, MovementContext::for($reversal->entry_date, journalEntryId: $reversal->id));
        }
    }

    /**
     * The company's "Sales Discounts" contra-revenue account, created on first use
     * if it doesn't exist (an Income-type account that carries a debit balance).
     */
    protected function salesDiscountsAccount(Company $company): Account
    {
        $existing = Account::query()
            ->where('company_id', $company->id)
            ->where('subtype', AccountSubtype::Income->value)
            ->where('name', 'Sales Discounts')
            ->first();

        if ($existing) {
            return $existing;
        }

        return Account::create([
            'company_id' => $company->id,
            'code' => $this->freeAccountCode($company, '4990'),
            'name' => 'Sales Discounts',
            'subtype' => AccountSubtype::Income,
            'type' => AccountSubtype::Income->type(),
            'normal_balance' => AccountSubtype::Income->type()->normalBalance(),
            'is_active' => true,
        ]);
    }

    /**
     * First account code at or after $preferred that this company isn't already using.
     */
    protected function freeAccountCode(Company $company, string $preferred): string
    {
        $code = $preferred;
        $bump = 0;

        while (Account::query()->where('company_id', $company->id)->where('code', $code)->exists()) {
            $code = (string) ((int) $preferred + (++$bump));
        }

        return $code;
    }
}
