<?php

namespace App\Http\Controllers\Pos;

use App\Actions\Sales\SalesReceiptRefunds;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\SalesReceiptStatus;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Company;
use App\Models\PosRegister;
use App\Models\PosSession;
use App\Models\SalesReceipt;
use App\Services\Pos\PosAccess;
use App\Services\Pos\PosCatalog;
use App\Services\Pos\PosDevices;
use App\Services\Pos\PosSessions;
use App\Services\Pos\PosSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON endpoints of the cashier app. Every call except pairing is bound to
 * the paired register by its device token, on top of the signed-in user.
 */
class PosApiController extends Controller
{
    public function pair(Request $request, Company $company): JsonResponse
    {
        abort_unless(PosAccess::manages($request->user(), $company), 403);
        $data = $request->validate([
            'register_id' => ['required', 'integer'],
            'label' => ['nullable', 'string', 'max:110'],
        ]);

        $register = PosRegister::query()->where('company_id', $company->id)->where('is_active', true)
            ->findOrFail($data['register_id']);
        $token = PosDevices::pair($register, $data['label'] ?: (string) $request->userAgent());

        return response()->json(['token' => $token, 'register_id' => $register->id]);
    }

    public function registers(Request $request, Company $company): JsonResponse
    {
        abort_unless(PosAccess::manages($request->user(), $company), 403);

        return response()->json(PosRegister::query()->where('company_id', $company->id)->where('is_active', true)
            ->orderBy('code')->get(['id', 'code', 'name', 'paired_at', 'device_label']));
    }

    public function bootstrap(Request $request, Company $company): JsonResponse
    {
        $register = $this->register($request, $company);
        $payload = PosCatalog::bootstrap($company, $register, $request->user());
        $payload['accounts'] = $this->drawerAccounts($company, $register);

        return response()->json($payload);
    }

    public function sync(Request $request, Company $company, PosSync $sync): JsonResponse
    {
        $register = $this->register($request, $company);
        $request->validate([
            'events' => ['required', 'array', 'max:200'],
            'events.*' => ['array'],
            'events.*.id' => ['required', 'string'],
            'events.*.type' => ['required', 'string'],
        ]);

        // Each event type is validated where it is applied; validated() would
        // strip every field but id and type.
        return response()->json([
            'results' => $sync->handle($company, $register, $request->user(), array_values($request->input('events'))),
            'last_sequence' => (int) $register->refresh()->last_sequence,
        ]);
    }

    /** A posted sale with what is still refundable on each line. */
    public function receipt(Request $request, Company $company, string $number): JsonResponse
    {
        $this->register($request, $company);
        $receipt = SalesReceipt::query()->where('company_id', $company->id)
            ->where('kind', SalesReceipt::KIND_SALE)
            ->where('status', SalesReceiptStatus::Posted->value)
            ->where(fn ($query) => $query->where('sales_receipt_no', $number)->orWhere('client_uuid', $number))
            ->with('lines', 'payments')->firstOrFail();

        return response()->json([
            'id' => $receipt->client_uuid ?? $receipt->sales_receipt_no,
            'number' => $receipt->sales_receipt_no,
            'issued_at' => ($receipt->issued_at ?? $receipt->created_at)?->toIso8601String(),
            'prices_include_tax' => (bool) $receipt->prices_include_tax,
            'total_cents' => (int) $receipt->total_cents,
            'lines' => $receipt->lines->map(fn ($line) => [
                'line_order' => (int) $line->line_order,
                'item_id' => $line->item_id,
                'name' => $line->description,
                'quantity' => (string) $line->quantity,
                'refundable' => SalesReceiptRefunds::refundableQuantity($line),
                'unit_price_cents' => (int) $line->unit_price_cents,
                'discount_cents' => (int) $line->line_discount_cents,
                'tax_code_id' => $line->tax_code_id,
            ])->values(),
            'payments' => $receipt->payments->map->only(['payment_method_id', 'kind', 'amount_cents'])->values(),
        ]);
    }

    public function report(Request $request, Company $company, PosSession $session): JsonResponse
    {
        $register = $this->register($request, $company);
        abort_unless($session->pos_register_id === $register->id, 404);

        return response()->json(PosSessions::report($session));
    }

    private function register(Request $request, Company $company): PosRegister
    {
        abort_unless(PosAccess::sells($request->user(), $company), 403);
        $register = PosDevices::resolve($company, $request->header(PosDevices::HEADER));
        // 428, not 401: the user is signed in; this browser is simply not (or no longer) paired.
        abort_unless($register !== null, 428, __('pos.errors.device'));

        return $register;
    }

    /**
     * Accounts a drawer movement may hit: banks and safes to fund or empty the
     * drawer, and expenses for petty-cash payouts.
     *
     * @return list<array<string, mixed>>
     */
    private function drawerAccounts(Company $company, PosRegister $register): array
    {
        return Account::query()->where('company_id', $company->id)->where('is_active', true)
            ->whereKeyNot($register->cash_account_id)
            ->where(fn ($query) => $query->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::UndepositedFunds->value])
                ->orWhere('type', AccountType::Expense->value))
            ->orderBy('type')->orderBy('code')->limit(300)
            ->get(['id', 'code', 'name', 'type', 'subtype'])
            ->map(fn (Account $account) => [
                'id' => $account->id,
                'name' => trim(($account->code ? $account->code.' · ' : '').$account->name),
                'group' => $account->type === AccountType::Expense ? 'expense' : 'cash',
            ])->values()->all();
    }
}
