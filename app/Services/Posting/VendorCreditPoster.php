<?php

namespace App\Services\Posting;

use App\Actions\Purchasing\PurchaseStock;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\VendorCreditStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\VendorCredit;
use App\Models\VendorCreditLine;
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
 * Posts a vendor credit to the GL — the reverse of a bill (and the AP mirror of a
 * customer credit memo).
 *   DR  Accounts Payable                       total
 *   CR    Expense (per-account, grouped)        line_subtotal
 *   CR    Tax Payable (per-agency, recoverable) line_tax     (reverses input tax credit)
 *
 * GL-netted: no per-bill application is recorded. Because the credit debits the AP
 * control account tagged to the vendor, the GL-driven AP aging and the BillReconciler
 * both pick it up automatically, lowering what the company owes that vendor.
 */
class VendorCreditPoster
{
    use Concerns\JoinsLineDescriptions;
    use Concerns\PlugsForeignRounding;
    use Concerns\SplitsLineTax;

    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected TaxPeriodLockGuard $taxLockGuard,
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected BillReconciler $billReconciler,
        protected InventoryCostingFactory $costingFactory,
    ) {}

    public function post(VendorCredit $credit): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($credit) {
            PostingGuard::lockDraft($credit);
            $credit->load('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'contact', 'company');
            PurchaseStock::preparePosting($credit);
            PurchaseStock::validateReturns($credit, posting: true);

            if ($credit->company->isLockedFor(CarbonImmutable::parse($credit->vendor_credit_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($credit->vendor_credit_date),
                    CarbonImmutable::parse($credit->company->lock_date),
                );
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $credit->company_id,
                $credit->lines->flatMap(fn ($line) => [$line->tax_code_id, $line->secondary_tax_code_id]),
                CarbonImmutable::parse($credit->vendor_credit_date),
            );

            $credit->recalculateTotals();

            if ($credit->lines->isEmpty() || $credit->total_cents <= 0) {
                throw new RuntimeException('Vendor credit has no lines or zero total; cannot post.');
            }

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($credit->company),
                'entry_date' => $credit->vendor_credit_date,
                'memo' => 'Vendor credit '.$credit->vendor_credit_no.' — '.$credit->contact->display_name,
                'source_type' => VendorCredit::class,
                'source_id' => $credit->id,
            ]);

            $issueCosts = $this->writeStockIssues($credit, $entry);
            $this->writeExpenseAndApLines($credit, $entry, 0, $issueCosts);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $credit->forceFill([
                'status' => VendorCreditStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            $credit->contact->recomputeApBalance();

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $credit->company_id,
                AuditAction::VendorCreditPosted,
                $credit,
                [
                    'vendor_credit_no' => $credit->vendor_credit_no,
                    'vendor_credit_date' => optional($credit->vendor_credit_date)->toDateString(),
                    'total_cents' => (int) $credit->total_cents,
                    'subtotal_cents' => (int) $credit->subtotal_cents,
                    'tax_cents' => (int) $credit->tax_cents,
                    'contact_id' => (int) $credit->contact_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    public function repost(VendorCredit $credit): JournalEntry
    {
        throw new PostedRecordLockedException;
    }

    /**
     * Void: write reversing JE, mark vendor credit voided.
     */
    public function void(VendorCredit $credit, ?CarbonImmutable $voidDate = null): void
    {
        DB::transaction(fn () => AuditMute::silence(function () use ($credit, $voidDate) {
            PostingGuard::lock($credit);
            PurchaseStock::guardCompany($credit);
            $credit->load('journalEntry', 'contact', 'company');

            if (! $credit->journal_entry_id) {
                throw new RuntimeException('Vendor credit is not posted.');
            }

            if ($credit->status === VendorCreditStatus::Void) {
                throw new RuntimeException('Vendor credit is already voided.');
            }

            $reversal = $this->journalPoster->void($credit->journalEntry, $voidDate, "Void of vendor credit {$credit->vendor_credit_no}");
            $this->reverseStockMovements($credit, $reversal);

            $credit->forceFill([
                'status' => VendorCreditStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            // Voiding restores the vendor's GL AP. If this credit had been applied to a
            // bill via "Close settled balance", release that reconciliation so the bill
            // re-opens instead of showing a stale, lower balance.
            if ($credit->contact_id !== null) {
                $this->billReconciler->releaseExcessReconciliation($credit->company, (int) $credit->contact_id);
            }

            $credit->contact->recomputeApBalance();

            $this->auditRecorder->record(
                (int) $credit->company_id,
                AuditAction::VendorCreditVoided,
                $credit,
                [
                    'vendor_credit_no' => $credit->vendor_credit_no,
                    'voided_at' => optional($credit->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $credit->journal_entry_id,
                ],
                $credit->journalEntry,
            );
        }));
    }

    /**
     * Write the expense + recoverable-tax credits and the AP debit (the reverse of a
     * bill), converting to home cents for a foreign credit and carrying the foreign
     * amount as a memo. Rounding between the converted legs and the converted total is
     * plugged onto the largest credit leg so the entry balances in home cents.
     *
     * @param  array<int, int>  $issueCosts  vendor credit line id => issued cost in home cents
     */
    protected function writeExpenseAndApLines(VendorCredit $credit, JournalEntry $entry, int $order, array $issueCosts = []): int
    {
        $isForeign = $credit->isForeignCurrency();
        $currency = $isForeign ? mb_strtoupper((string) $credit->currency_code) : null;
        $rate = $isForeign ? $this->lockRate($credit) : '1';

        $ap = $this->controlAccounts->resolve($credit->company, AccountSubtype::AccountsPayable, $credit->currency_code);

        $totalForeign = (int) $credit->total_cents;
        $apHome = Currency::toHomeCents($totalForeign, $rate);

        /** @var list<array{account_id: int, class_id: ?int, location_id: ?int, foreign: int, home: int, memo: ?string, debit?: bool}> $legs */
        $legs = [];

        foreach ($this->expenseByAccount($credit) as $expense) {
            $legs[] = [
                'account_id' => $expense['account_id'],
                'class_id' => $expense['class_id'],
                'location_id' => $expense['location_id'],
                'foreign' => $expense['cents'],
                'home' => Currency::toHomeCents($expense['cents'], $rate),
                'memo' => $this->descriptionMemo($expense['descriptions']),
            ];
        }

        $returns = [];
        foreach ($credit->lines as $line) {
            $item = $line->item;
            if (! $line->isStockReturn()) {
                continue;
            }

            $assetId = (int) ($item->inventory_asset_account_id ?? $credit->company->default_inventory_asset_account_id ?? 0);
            if ($assetId === 0) {
                throw new RuntimeException("Item '{$item->name}' is tracked but has no inventory asset account configured.");
            }

            $returns[count($legs)] = $line;
            $foreign = $this->purchaseCost($line);
            $legs[] = [
                'account_id' => $assetId,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'foreign' => $foreign,
                'home' => Currency::toHomeCents($foreign, $rate),
                'memo' => $line->description ?: $item->name,
            ];
        }

        foreach ($this->taxByAgencyPayableAccount($credit) as $payableAccountId => $foreignCents) {
            if ($foreignCents === 0) {
                continue;
            }

            // Tax payable is a system/aggregate leg — never dimension-tagged.
            $legs[] = ['account_id' => $payableAccountId, 'class_id' => null, 'location_id' => null, 'foreign' => $foreignCents, 'home' => Currency::toHomeCents($foreignCents, $rate), 'memo' => 'Input tax credit reversal'];
        }

        $this->applyRoundingPlug($legs, $apHome);

        // Split only after conversion and rounding: the asset must credit the
        // exact home cents issued, even when it was the largest (plugged) leg.
        foreach ($returns as $index => $line) {
            $cost = $issueCosts[$line->id];
            $variance = $legs[$index]['home'] - $cost;
            if ($variance === 0) {
                continue;
            }

            $item = $line->item;
            $cogsId = (int) ($item->cogs_account_id ?? $credit->company->default_cogs_account_id ?? 0);
            if ($cogsId === 0) {
                throw new RuntimeException("Item '{$item->name}' is tracked but has no cost of goods sold account configured.");
            }

            $foreignCost = Currency::toForeignCents($cost, $rate);
            $foreignVariance = $legs[$index]['foreign'] - $foreignCost;
            $legs[$index]['home'] = $cost;
            $legs[$index]['foreign'] = $foreignCost;
            $legs[] = [
                'account_id' => $cogsId,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'foreign' => $foreignVariance,
                'home' => $variance,
                'memo' => 'Purchase return cost difference',
            ];
        }

        // AP debit (what we no longer owe), tagged to the vendor.
        $entry->lines()->create([
            'account_id' => $ap->id,
            'debit_cents' => $apHome,
            'credit_cents' => 0,
            'memo' => 'AP — '.$credit->contact->display_name,
            'contact_id' => $credit->contact_id,
            'line_order' => $order++,
            ...Currency::lineMemo($currency, $rate, $totalForeign, 0),
        ]);

        foreach ($legs as $leg) {
            $debit = $leg['home'] < 0;
            $home = abs((int) $leg['home']);
            $foreign = $leg['foreign'];
            if ($home === 0 && $foreign === 0) {
                continue;
            }
            $entry->lines()->create([
                'account_id' => $leg['account_id'],
                'debit_cents' => $debit ? $home : 0,
                'credit_cents' => $debit ? 0 : $home,
                'memo' => $leg['memo'],
                'line_order' => $order++,
                'class_id' => $leg['class_id'],
                'location_id' => $leg['location_id'],
                ...Currency::lineMemo($currency, $rate, max(-$foreign, 0), max($foreign, 0)),
            ]);
        }

        if ($isForeign) {
            $credit->forceFill(['fx_rate' => $rate, 'home_total_cents' => $apHome])->save();
        }

        return $order;
    }

    /**
     * Lock the vendor credit's exchange rate, persisting it.
     */
    protected function lockRate(VendorCredit $credit): string
    {
        if ($credit->fx_rate !== null) {
            return (string) $credit->fx_rate;
        }

        $rate = $this->exchangeRates->rateFor(
            $credit->company,
            (string) $credit->currency_code,
            CarbonImmutable::parse($credit->vendor_credit_date),
        );

        $credit->forceFill(['fx_rate' => $rate])->save();

        return $rate;
    }

    /**
     * @return array<int, int>
     */
    protected function writeStockIssues(VendorCredit $credit, JournalEntry $entry): array
    {
        $costing = $this->costingFactory->for($credit->company);
        $costs = [];

        foreach ($credit->lines as $line) {
            $item = $line->item;
            if (! $line->isStockReturn()) {
                continue;
            }

            $result = $costing->recordIssue($item, (string) $line->quantity, MovementContext::for(
                $credit->vendor_credit_date,
                VendorCredit::class,
                $credit->id,
                $line->id,
                $entry->id,
                'Vendor credit '.$credit->vendor_credit_no,
                warehouseId: $line->warehouse_id,
            ));
            $costs[$line->id] = (int) $result['cost_cents'];
        }

        return $costs;
    }

    protected function reverseStockMovements(VendorCredit $credit, JournalEntry $reversal): void
    {
        $costing = $this->costingFactory->for($credit->company);

        $movements = StockMovement::query()
            ->where('company_id', $credit->company_id)
            ->where('source_type', VendorCredit::class)
            ->where('source_id', $credit->id)
            ->where('journal_entry_id', $credit->journal_entry_id)
            ->whereNull('reversal_of_movement_id')
            ->orderByDesc('id')
            ->get();

        foreach ($movements as $movement) {
            WarehouseAccess::resolve($credit->company_id, $movement->warehouse_id, 'receive');
            $costing->reverse($movement, MovementContext::for($reversal->entry_date, journalEntryId: $reversal->id));
        }
    }

    /**
     * Expense grouped by the composite (account, class, location); collapses to the
     * account when no dimensions are set. Each leg carries the descriptions of the
     * lines folded into it for its memo.
     *
     * @return list<array{account_id: int, class_id: ?int, location_id: ?int, cents: int, descriptions: list<?string>}>
     */
    protected function expenseByAccount(VendorCredit $credit): array
    {
        $grouped = [];

        foreach ($credit->lines as $line) {
            if ($line->isStockReturn()) {
                continue;
            }

            $key = $line->account_id.':'.($line->class_id ?? '').':'.($line->location_id ?? '');
            $grouped[$key] ??= [
                'account_id' => (int) $line->account_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'cents' => 0,
                'descriptions' => [],
            ];
            $grouped[$key]['cents'] += $this->purchaseCost($line);
            $grouped[$key]['descriptions'][] = $line->description;
        }

        return array_values($grouped);
    }

    private function purchaseCost(VendorCreditLine $line): int
    {
        return (int) $line->line_subtotal_cents + $this->nonRecoverableTax([
            [$line->taxCode, (int) $line->line_tax_cents],
            [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
        ]);
    }

    /**
     * @return array<int, int>
     */
    protected function taxByAgencyPayableAccount(VendorCredit $credit): array
    {
        $grouped = [];

        foreach ($credit->lines as $line) {
            $this->addTaxesByPayable($grouped, [
                [$line->taxCode, (int) $line->line_tax_cents],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ], recoverableOnly: true);
        }

        return $grouped;
    }
}
