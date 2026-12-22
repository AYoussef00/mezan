<?php

namespace App\Services\Pos;

use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\SalesReceiptStatus;
use App\Models\Company;
use App\Models\Item;
use App\Models\PaymentMethod;
use App\Models\PosRegister;
use App\Models\PosSession;
use App\Models\SalesReceipt;
use App\Models\User;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Zatca\TlvQrEncoder;
use App\Services\Zatca\ZatcaCompanySettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Replays a device's queue in order. Each event is idempotent on its
 * client_uuid, so a device that lost the response simply sends it again.
 *
 * A receipt is a legal document the moment it is printed, so the server
 * records what the device issued and only checks the arithmetic. A receipt
 * that cannot post yet (stock short, period locked, totals disagree) is kept
 * as a draft with the reason and blocks the session close until a manager
 * resolves it; the rest of the queue keeps flowing.
 */
final class PosSync
{
    public const OK = 'ok';

    public const PENDING = 'pending';

    public const ERROR = 'error';

    public function __construct(
        private readonly SaveSalesReceipt $save,
        private readonly SalesReceiptPoster $poster,
        private readonly PosSessions $sessions,
        private readonly TlvQrEncoder $qr,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    public function handle(Company $company, PosRegister $register, User $user, array $events): array
    {
        $results = [];
        foreach ($events as $event) {
            $id = (string) ($event['id'] ?? '');
            try {
                $results[] = ['id' => $id] + DB::transaction(function () use ($company, $register, $user, $event) {
                    $locked = PosRegister::query()->whereKey($register->id)->lockForUpdate()->firstOrFail();

                    return match ($event['type'] ?? null) {
                        'session_open' => $this->openSession($locked, $user, $event),
                        'sale', 'refund' => $this->receipt($company, $locked, $user, $event),
                        'cash' => $this->cash($company, $locked, $user, $event),
                        'session_close' => $this->closeSession($company, $locked, $user, $event),
                        default => throw ValidationException::withMessages(['type' => __('pos.errors.event_type')]),
                    };
                });
            } catch (ValidationException $e) {
                $results[] = ['id' => $id, 'status' => self::ERROR, 'message' => collect($e->errors())->flatten()->first()];
            } catch (AuthorizationException|RuntimeException $e) {
                $results[] = ['id' => $id, 'status' => self::ERROR, 'message' => $e->getMessage()];
            }
        }

        $register->forceFill(['last_seen_at' => now()])->save();

        return $results;
    }

    /** Post a draft POS receipt a manager has fixed the cause for. */
    public function retry(SalesReceipt $receipt): SalesReceipt
    {
        return DB::transaction(function () use ($receipt) {
            $receipt = SalesReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($receipt->status !== SalesReceiptStatus::Draft || ! $receipt->pos_register_id) {
                return $receipt;
            }

            $this->tryPost($receipt);

            return $receipt->refresh();
        });
    }

    /** @param array<string, mixed> $event */
    private function openSession(PosRegister $register, User $user, array $event): array
    {
        $session = $this->sessions->open(
            $register, $user, $this->uuid($event['id'] ?? null),
            $this->time($register->company, $event['at'] ?? null), (int) ($event['float_cents'] ?? 0),
        );

        return ['status' => self::OK, 'session' => PosSessions::summary($session)];
    }

    /** @param array<string, mixed> $event */
    private function cash(Company $company, PosRegister $register, User $user, array $event): array
    {
        $movement = $this->sessions->moveCash($this->session($register, $event), $user, [
            'client_uuid' => $this->uuid($event['id'] ?? null),
            'direction' => (string) ($event['direction'] ?? ''),
            'amount_cents' => (int) ($event['amount_cents'] ?? 0),
            'account_id' => (int) ($event['account_id'] ?? 0),
            'reason' => mb_substr(trim((string) ($event['reason'] ?? '')) ?: __('pos.cash_movement'), 0, 190),
            'occurred_at' => $this->time($company, $event['at'] ?? null),
        ]);

        return ['status' => self::OK, 'server_id' => $movement->id];
    }

    /** @param array<string, mixed> $event */
    private function closeSession(Company $company, PosRegister $register, User $user, array $event): array
    {
        $session = PosSession::query()->where('pos_register_id', $register->id)
            ->where('client_uuid', $this->uuid($event['id'] ?? null))->lockForUpdate()->first();
        if (! $session) {
            throw ValidationException::withMessages(['session' => __('pos.errors.session_unknown')]);
        }

        $session = $this->sessions->close($session, $user, [
            'counted_cents' => (int) ($event['counted_cents'] ?? 0),
            'breakdown' => is_array($event['breakdown'] ?? null) ? $event['breakdown'] : null,
            'transfer_account_id' => isset($event['transfer_account_id']) ? (int) $event['transfer_account_id'] : null,
            'transfer_cents' => (int) ($event['transfer_cents'] ?? 0),
            'closed_at' => $this->time($company, $event['at'] ?? null),
            'notes' => isset($event['notes']) ? mb_substr((string) $event['notes'], 0, 1000) : null,
        ]);

        return ['status' => self::OK, 'report' => PosSessions::report($session)];
    }

    /** @param array<string, mixed> $event */
    private function receipt(Company $company, PosRegister $register, User $user, array $event): array
    {
        $uuid = $this->uuid($event['id'] ?? null);
        if ($existing = SalesReceipt::query()->where('company_id', $company->id)->where('client_uuid', $uuid)->first()) {
            return $this->receiptResult($existing);
        }

        $session = $this->session($register, $event);
        $sequence = (int) ($event['sequence'] ?? 0);
        if ($sequence <= 0) {
            throw ValidationException::withMessages(['sequence' => __('pos.errors.sequence')]);
        }

        $refund = ($event['type'] ?? null) === 'refund';
        $issuedAt = $this->time($company, $event['issued_at'] ?? null);
        $original = $refund ? $this->refundSource($company, $event) : null;
        $lines = $refund ? $this->refundLines($original, $event) : $this->saleLines($company, $register, $event);
        [$payments, $change] = $this->payments($company, $register, $event, $refund);

        $receipt = $this->save->handle([
            'sales_receipt_no' => $register->receiptNumber($sequence),
            'receipt_date' => $issuedAt->toDateString(),
            'deposit_to_account_id' => $register->cash_account_id,
            'payment_method_id' => $payments[0]['payment_method_id'] ?? null,
            'memo' => isset($event['note']) ? mb_substr((string) $event['note'], 0, 500) : null,
            'prices_include_tax' => $original
                ? (bool) $original->prices_include_tax
                : (bool) ($event['prices_include_tax'] ?? $register->prices_include_tax),
            'kind' => $refund ? SalesReceipt::KIND_REFUND : SalesReceipt::KIND_SALE,
            'refund_of_sales_receipt_id' => $original?->id,
            'pos_register_id' => $register->id,
            'pos_session_id' => $session->id,
            'client_uuid' => $uuid,
            'device_sequence' => $sequence,
            'issued_at' => $issuedAt,
            'change_cents' => $change,
            'uuid' => $uuid,
            'lines' => $lines,
            'payments' => $payments,
        ]);

        $register->forceFill(['last_sequence' => max((int) $register->last_sequence, $sequence)])->save();
        $receipt->forceFill(['zatca_qr' => $this->qrFor($company, $receipt, $event['qr'] ?? null)])->save();

        $expected = (array) ($event['totals'] ?? []);
        if ((int) ($expected['total_cents'] ?? -1) !== (int) $receipt->total_cents
            || (int) ($expected['tax_cents'] ?? -1) !== (int) $receipt->tax_cents) {
            $receipt->forceFill(['pos_sync_error' => __('pos.errors.totals_mismatch', [
                'device' => number_format(((int) ($expected['total_cents'] ?? 0)) / 100, 2),
                'server' => number_format(((int) $receipt->total_cents) / 100, 2),
            ])])->save();

            return $this->receiptResult($receipt);
        }

        $this->tryPost($receipt);

        return $this->receiptResult($receipt->refresh());
    }

    private function tryPost(SalesReceipt $receipt): void
    {
        // Cleared while still a draft: a posted receipt's columns are frozen.
        $receipt->forceFill(['pos_sync_error' => null])->save();

        try {
            DB::transaction(fn () => $this->poster->post($receipt));
        } catch (ValidationException $e) {
            $receipt->forceFill(['pos_sync_error' => collect($e->errors())->flatten()->first()])->save();
        } catch (AuthorizationException $e) {
            $receipt->forceFill(['pos_sync_error' => __('pos.errors.warehouse_access')])->save();
        } catch (RuntimeException $e) {
            $receipt->forceFill(['pos_sync_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
        }
    }

    /** @return array<string, mixed> */
    private function receiptResult(SalesReceipt $receipt): array
    {
        return [
            'status' => $receipt->status === SalesReceiptStatus::Draft ? self::PENDING : self::OK,
            'server_id' => $receipt->id,
            'number' => $receipt->sales_receipt_no,
            'message' => $receipt->pos_sync_error,
            'lines' => $receipt->lines()->get(['id', 'line_order'])->map->only(['id', 'line_order'])->values(),
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     * @return list<array<string, mixed>>
     */
    private function saleLines(Company $company, PosRegister $register, array $event): array
    {
        $rows = array_values((array) ($event['lines'] ?? []));
        if ($rows === [] || count($rows) > 500) {
            throw ValidationException::withMessages(['lines' => __('pos.errors.lines')]);
        }

        $items = Item::query()->where('company_id', $company->id)
            ->whereKey(array_map(fn ($row) => (int) ($row['item_id'] ?? 0), $rows))->get()->keyBy('id');

        return array_map(function (array $row) use ($items, $register) {
            $item = $items->get((int) ($row['item_id'] ?? 0));
            $quantity = (string) ($row['quantity'] ?? '0');
            if (! $item || ! $item->income_account_id || ! is_numeric($quantity) || bccomp($quantity, '0', 4) <= 0) {
                throw ValidationException::withMessages(['lines' => __('pos.errors.lines')]);
            }

            return [
                'item_id' => $item->id,
                'account_id' => $item->income_account_id,
                'description' => $item->name,
                'quantity' => $quantity,
                'unit_price_cents' => max(0, (int) ($row['unit_price_cents'] ?? 0)),
                'line_discount_cents' => max(0, (int) ($row['discount_cents'] ?? 0)),
                'tax_code_id' => isset($row['tax_code_id']) ? (int) $row['tax_code_id'] : null,
                'warehouse_id' => $item->track_inventory ? $register->warehouse_id : null,
                'location_id' => $register->location_id,
            ];
        }, $rows);
    }

    /** @param array<string, mixed> $event */
    private function refundSource(Company $company, array $event): SalesReceipt
    {
        $original = SalesReceipt::query()->where('company_id', $company->id)
            ->where('kind', SalesReceipt::KIND_SALE)
            ->where(fn ($query) => $query->where('client_uuid', (string) ($event['refund_of'] ?? ''))
                ->orWhere('sales_receipt_no', (string) ($event['refund_of'] ?? '')))
            ->with('lines')->first();
        if (! $original || $original->status !== SalesReceiptStatus::Posted) {
            throw ValidationException::withMessages(['refund_of' => __('pos.errors.refund_source')]);
        }

        return $original;
    }

    /**
     * Refund lines copy the sold line's price, tax and shelf; only the
     * quantity comes from the device.
     *
     * @param  array<string, mixed>  $event
     * @return list<array<string, mixed>>
     */
    private function refundLines(SalesReceipt $original, array $event): array
    {
        $lines = [];
        foreach ((array) ($event['lines'] ?? []) as $row) {
            $sold = $original->lines->firstWhere('line_order', (int) ($row['line_order'] ?? -1));
            $quantity = (string) ($row['quantity'] ?? '0');
            if (! $sold || ! is_numeric($quantity) || bccomp($quantity, '0', 4) <= 0 || bccomp($quantity, (string) $sold->quantity, 4) > 0) {
                throw ValidationException::withMessages(['lines' => __('pos.errors.refund_quantity')]);
            }

            $discount = bccomp($quantity, (string) $sold->quantity, 4) === 0
                ? (int) $sold->line_discount_cents
                : (int) round((int) $sold->line_discount_cents * (float) $quantity / (float) $sold->quantity);
            $lines[] = [
                'source_line_id' => $sold->id,
                'item_id' => $sold->item_id,
                'account_id' => $sold->account_id,
                'description' => $sold->description,
                'quantity' => $quantity,
                'unit_price_cents' => (int) $sold->unit_price_cents,
                'line_discount_cents' => $discount,
                'tax_code_id' => $sold->tax_code_id,
                'secondary_tax_code_id' => $sold->secondary_tax_code_id,
                'warehouse_id' => $sold->warehouse_id,
                'class_id' => $sold->class_id,
                'location_id' => $sold->location_id,
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => __('pos.errors.lines')]);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function payments(Company $company, PosRegister $register, array $event, bool $refund): array
    {
        $methods = PaymentMethod::query()->where('company_id', $company->id)->get()->keyBy('id');
        $payments = [];
        $change = 0;
        foreach (array_values((array) ($event['payments'] ?? [])) as $row) {
            $method = $methods->get((int) ($row['method_id'] ?? 0));
            $amount = (int) ($row['amount_cents'] ?? 0);
            if (! $method || $amount <= 0 || ! in_array($method->kind, ['cash', 'card', 'transfer'], true)
                || (! $method->isCash() && ! $method->account_id)) {
                throw ValidationException::withMessages(['payments' => __('pos.errors.payments')]);
            }

            $tendered = $method->isCash() && ! $refund ? max($amount, (int) ($row['tendered_cents'] ?? $amount)) : null;
            $change += $tendered !== null ? $tendered - $amount : 0;
            $payments[] = [
                'payment_method_id' => $method->id,
                'account_id' => $method->isCash() ? $register->cash_account_id : $method->account_id,
                'kind' => $method->kind,
                'amount_cents' => $amount,
                'tendered_cents' => $tendered,
                'reference' => isset($row['reference']) ? mb_substr((string) $row['reference'], 0, 100) : null,
            ];
        }

        if ($payments === []) {
            throw ValidationException::withMessages(['payments' => __('pos.errors.payments')]);
        }

        return [$payments, $change];
    }

    /**
     * Keep the QR the customer was handed when it encodes this receipt's
     * seller, totals and VAT; otherwise encode it from the server's figures.
     */
    private function qrFor(Company $company, SalesReceipt $receipt, mixed $deviceQr): ?string
    {
        $settings = ZatcaCompanySettings::for($company);
        if (! $settings->isReadyForLocalQr()) {
            return null;
        }

        $total = number_format(((int) $receipt->total_cents) / 100, 2, '.', '');
        $vat = number_format(((int) $receipt->tax_cents) / 100, 2, '.', '');
        if (is_string($deviceQr) && strlen($deviceQr) <= 1000) {
            try {
                $tags = $this->qr->decode($deviceQr);
                if (($tags[2] ?? null) === $settings->vatNumber() && ($tags[4] ?? null) === $total && ($tags[5] ?? null) === $vat) {
                    return $deviceQr;
                }
            } catch (Throwable) {
            }
        }

        return $this->qr->encode([
            'seller_name' => $settings->sellerName(),
            'vat_number' => (string) $settings->vatNumber(),
            'timestamp' => CarbonImmutable::parse($receipt->issued_at)->timezone($company->timezone ?: 'Asia/Riyadh')->format('Y-m-d\TH:i:s\Z'),
            'invoice_total' => $total,
            'vat_total' => $vat,
        ]);
    }

    /** @param array<string, mixed> $event */
    private function session(PosRegister $register, array $event): PosSession
    {
        $session = PosSession::query()->where('pos_register_id', $register->id)
            ->where('client_uuid', (string) ($event['session_id'] ?? ''))->first();
        if (! $session) {
            throw ValidationException::withMessages(['session' => __('pos.errors.session_unknown')]);
        }

        return $session;
    }

    private function uuid(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)) {
            throw ValidationException::withMessages(['id' => __('pos.errors.event_id')]);
        }

        return strtolower($value);
    }

    /** Device time, never trusted to be in the future beyond a small clock skew. */
    private function time(Company $company, mixed $value): CarbonImmutable
    {
        try {
            $time = is_string($value) ? CarbonImmutable::parse($value) : CarbonImmutable::now();
        } catch (Throwable) {
            $time = CarbonImmutable::now();
        }

        if ($time->isAfter(CarbonImmutable::now()->addMinutes(10))) {
            $time = CarbonImmutable::now();
        }

        return $time->timezone($company->timezone ?: 'Asia/Riyadh');
    }
}
