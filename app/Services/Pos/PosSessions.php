<?php

namespace App\Services\Pos;

use App\Enums\PosSessionStatus;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PosCashMovement;
use App\Models\PosRegister;
use App\Models\PosSession;
use App\Models\SalesReceipt;
use App\Models\User;
use App\Services\Audit\AuditMute;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash sessions. The drawer account's posted balance is the book cash: every
 * posted sale, refund and drawer movement of this register is already in it.
 * Expected cash is the counted float plus the shift's change in that balance,
 * and closing posts the drawer to what was counted. Callers hold the register lock.
 */
final class PosSessions
{
    public function __construct(
        private readonly EntryNumberGenerator $numbers,
        private readonly JournalPoster $poster,
    ) {}

    public function open(PosRegister $register, User $user, string $clientUuid, CarbonImmutable $openedAt, int $floatCents): PosSession
    {
        if ($existing = PosSession::query()->where('company_id', $register->company_id)->where('client_uuid', $clientUuid)->first()) {
            return $existing;
        }

        if ($register->openSession()->exists()) {
            throw ValidationException::withMessages(['session' => __('pos.errors.session_open')]);
        }

        return PosSession::create([
            'company_id' => $register->company_id,
            'pos_register_id' => $register->id,
            'client_uuid' => $clientUuid,
            'status' => PosSessionStatus::Open,
            'opened_by_user_id' => $user->id,
            'opened_at' => $openedAt,
            'opening_float_cents' => max(0, $floatCents),
            'opening_book_cents' => self::bookCash($register),
        ]);
    }

    /** @param array{client_uuid: string, direction: string, amount_cents: int, account_id: int, reason: string, occurred_at: CarbonImmutable} $data */
    public function moveCash(PosSession $session, User $user, array $data): PosCashMovement
    {
        if ($existing = PosCashMovement::query()->where('company_id', $session->company_id)->where('client_uuid', $data['client_uuid'])->first()) {
            return $existing;
        }

        $this->assertOpen($session);
        $register = $session->register;
        $account = $this->counterAccount($register, (int) $data['account_id']);
        $amount = (int) $data['amount_cents'];
        if ($amount <= 0 || ! in_array($data['direction'], ['in', 'out'], true)) {
            throw ValidationException::withMessages(['amount' => __('pos.errors.cash_amount')]);
        }

        $movement = PosCashMovement::create([
            'company_id' => $session->company_id,
            'pos_session_id' => $session->id,
            'client_uuid' => $data['client_uuid'],
            'direction' => $data['direction'],
            'amount_cents' => $amount,
            'account_id' => $account->id,
            'reason' => $data['reason'],
            'user_id' => $user->id,
            'occurred_at' => $data['occurred_at'],
        ]);

        $drawer = $data['direction'] === 'in' ? $amount : -$amount;
        $entry = $this->post($session->company, $data['occurred_at'], $register->code.' · '.$data['reason'], PosCashMovement::class, $movement->id, [
            (int) $register->cash_account_id => $drawer,
            (int) $account->id => -$drawer,
        ]);
        $movement->forceFill(['journal_entry_id' => $entry?->id])->save();

        return $movement;
    }

    /** @param array{counted_cents: int, breakdown: ?array, transfer_account_id: ?int, transfer_cents: int, closed_at: CarbonImmutable, notes: ?string} $data */
    public function close(PosSession $session, User $user, array $data): PosSession
    {
        if (! $session->isOpen()) {
            return $session;
        }

        $pending = SalesReceipt::query()->where('pos_session_id', $session->id)
            ->where('status', SalesReceiptStatus::Draft->value)->count();
        if ($pending > 0) {
            throw ValidationException::withMessages(['session' => __('pos.errors.close_pending', ['count' => $pending])]);
        }

        $register = $session->register;
        $book = self::bookCash($register);
        $expected = self::expectedCash($session, $book);
        $counted = max(0, (int) $data['counted_cents']);
        $difference = $counted - $expected;
        $transfer = max(0, (int) ($data['transfer_cents'] ?? 0));
        if ($transfer > $counted) {
            throw ValidationException::withMessages(['transfer' => __('pos.errors.transfer_exceeds')]);
        }

        // The ledger is brought to the counted cash. That also absorbs a float
        // that was counted at opening but never funded in the books.
        $nets = [];
        $drawer = (int) $register->cash_account_id;
        $adjustment = $counted - $book;
        if ($adjustment !== 0) {
            $overShort = PosAccounts::overShort($session->company);
            $nets[$drawer] = $adjustment;
            $nets[$overShort] = -$adjustment;
        }
        if ($transfer > 0) {
            $target = $this->counterAccount($register, (int) $data['transfer_account_id']);
            $nets[$drawer] = ($nets[$drawer] ?? 0) - $transfer;
            $nets[$target->id] = ($nets[$target->id] ?? 0) + $transfer;
        }

        $entry = $this->post($session->company, $data['closed_at'], $register->code.' · '.__('pos.z_report'), PosSession::class, $session->id, $nets);

        $session->forceFill([
            'status' => PosSessionStatus::Closed,
            'closed_by_user_id' => $user->id,
            'closed_at' => $data['closed_at'],
            'expected_cash_cents' => $expected,
            'counted_cash_cents' => $counted,
            'difference_cents' => $difference,
            'counted_breakdown' => $data['breakdown'] ?? null,
            'transfer_account_id' => $transfer > 0 ? $data['transfer_account_id'] : null,
            'transfer_cents' => $transfer,
            'closing_journal_entry_id' => $entry?->id,
            'notes' => $data['notes'] ?? null,
        ])->save();

        return $session;
    }

    /** What the cashier should hold: the counted float plus the shift's posted cash movement. */
    public static function expectedCash(PosSession $session, ?int $book = null): int
    {
        $book ??= self::bookCash($session->register);

        return (int) $session->opening_float_cents + $book - (int) $session->opening_book_cents;
    }

    /** Posted balance of the register's drawer, in cents. */
    public static function bookCash(PosRegister $register): int
    {
        return (int) DB::table('journal_lines')
            ->where('account_id', $register->cash_account_id)
            ->where('is_posted', true)
            ->sum(DB::raw('debit_cents - credit_cents'));
    }

    /** @return array<string, mixed> */
    public static function summary(PosSession $session): array
    {
        return [
            'id' => $session->id,
            'client_uuid' => $session->client_uuid,
            'status' => $session->status->value,
            'opened_at' => $session->opened_at?->toIso8601String(),
            'opening_float_cents' => (int) $session->opening_float_cents,
            'opening_book_cents' => (int) $session->opening_book_cents,
        ];
    }

    /**
     * X (open) or Z (closed) report: sales, refunds and tenders of the session.
     *
     * @return array<string, mixed>
     */
    public static function report(PosSession $session): array
    {
        $receipts = SalesReceipt::query()->where('pos_session_id', $session->id)
            ->where('status', SalesReceiptStatus::Posted->value)->with('payments')->get();
        $sales = $receipts->where('kind', SalesReceipt::KIND_SALE);
        $refunds = $receipts->where('kind', SalesReceipt::KIND_REFUND);

        $tenders = [];
        foreach ($receipts as $receipt) {
            foreach ($receipt->payments as $payment) {
                $tenders[$payment->kind] = ($tenders[$payment->kind] ?? 0) + $receipt->sign() * (int) $payment->amount_cents;
            }
        }

        $movements = $session->cashMovements()->get();

        return [
            'session' => self::summary($session),
            'sales_count' => $sales->count(),
            'sales_cents' => (int) $sales->sum('total_cents'),
            'refunds_count' => $refunds->count(),
            'refunds_cents' => (int) $refunds->sum('total_cents'),
            'net_cents' => (int) $sales->sum('total_cents') - (int) $refunds->sum('total_cents'),
            'tax_cents' => (int) $sales->sum('tax_cents') - (int) $refunds->sum('tax_cents'),
            'tenders' => $tenders,
            'cash_in_cents' => (int) $movements->where('direction', 'in')->sum('amount_cents'),
            'cash_out_cents' => (int) $movements->where('direction', 'out')->sum('amount_cents'),
            'expected_cash_cents' => $session->isOpen() ? self::expectedCash($session) : $session->expected_cash_cents,
            'counted_cash_cents' => $session->counted_cash_cents,
            'difference_cents' => $session->difference_cents,
            'pending_count' => SalesReceipt::query()->where('pos_session_id', $session->id)
                ->where('status', SalesReceiptStatus::Draft->value)->count(),
        ];
    }

    private function assertOpen(PosSession $session): void
    {
        if (! $session->isOpen()) {
            throw ValidationException::withMessages(['session' => __('pos.errors.session_closed')]);
        }
    }

    /** The other side of a drawer movement: any active balance-sheet or expense account but the drawer. */
    private function counterAccount(PosRegister $register, int $accountId): Account
    {
        $account = Account::query()->where('company_id', $register->company_id)->where('is_active', true)
            ->whereKey($accountId)->first();
        if (! $account || $account->id === (int) $register->cash_account_id) {
            throw ValidationException::withMessages(['account' => __('pos.errors.cash_account')]);
        }

        return $account;
    }

    /** @param array<int, int> $nets signed cents by account, positive = debit */
    private function post(Company $company, CarbonImmutable $date, string $memo, string $sourceType, int $sourceId, array $nets): ?JournalEntry
    {
        $nets = array_filter($nets);
        if ($nets === []) {
            return null;
        }

        return AuditMute::silence(function () use ($company, $date, $memo, $sourceType, $sourceId, $nets) {
            $entry = JournalEntry::create([
                'company_id' => $company->id,
                'entry_no' => $this->numbers->next($company),
                'entry_date' => $date->toDateString(),
                'memo' => $memo,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
            ]);
            $order = 0;
            foreach ($nets as $accountId => $net) {
                $entry->lines()->create([
                    'account_id' => $accountId,
                    'debit_cents' => max(0, $net),
                    'credit_cents' => max(0, -$net),
                    'line_order' => $order++,
                ]);
            }

            return $this->poster->post($entry);
        });
    }
}
