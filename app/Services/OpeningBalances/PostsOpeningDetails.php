<?php

namespace App\Services\OpeningBalances;

use App\Enums\ChequeStatus;
use App\Enums\CreditMemoStatus;
use App\Enums\DepositStatus;
use App\Enums\VendorCreditStatus;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Deposit;
use App\Models\OpeningBalanceState;
use App\Models\VendorCredit;
use App\Support\OpeningBalances\OpeningDocumentNumber;
use Carbon\CarbonImmutable;
use RuntimeException;

/** Private first-post operations, used only inside the finalization transaction. */
trait PostsOpeningDetails
{
    private function createOpeningCreditMemo(Contact $contact, int $amountCents, CarbonImmutable $asOf, ?string $documentNumber = null): CreditMemo
    {
        $company = $contact->company;
        $obe = $this->openingBalanceAccounts->resolveOrFail((int) $company->id);

        if (OpeningDocumentNumber::isTooLong($documentNumber)) {
            throw new RuntimeException('Credit memo number is too long — '.OpeningDocumentNumber::MAX_LENGTH.' characters maximum.');
        }

        if ($documentNumber !== null && $this->numbers->isTaken($company, CreditMemo::class, 'credit_memo_no', $documentNumber)) {
            throw new RuntimeException("Credit memo number {$documentNumber} is already in use.");
        }

        $memo = CreditMemo::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'credit_memo_no' => $documentNumber ?? $this->numbers->next($company, CreditMemo::class, 'credit_memo_no', 'OB'),
            'credit_memo_date' => $asOf,
            'status' => CreditMemoStatus::Draft,
            'subtotal_cents' => $amountCents,
            'tax_cents' => 0,
            'total_cents' => $amountCents,
            'currency_code' => $contact->currency_code,
            'memo' => 'Opening balance',
            'is_opening_balance' => true,
        ]);

        $memo->lines()->create([
            'account_id' => $obe->id,
            'description' => 'Opening balance',
            'quantity' => '1.0000',
            'unit_price_cents' => $amountCents,
            'line_subtotal_cents' => $amountCents,
            'line_tax_cents' => 0,
            'line_total_cents' => $amountCents,
            'line_order' => 0,
        ]);

        $this->creditMemoPoster->post($memo->fresh());

        return $memo->refresh();
    }

    private function createOpeningVendorCredit(Contact $contact, int $amountCents, CarbonImmutable $asOf, ?string $documentNumber = null): VendorCredit
    {
        $company = $contact->company;
        $obe = $this->openingBalanceAccounts->resolveOrFail((int) $company->id);

        if (OpeningDocumentNumber::isTooLong($documentNumber)) {
            throw new RuntimeException('Vendor credit number is too long — '.OpeningDocumentNumber::MAX_LENGTH.' characters maximum.');
        }

        if ($documentNumber !== null && $this->numbers->isTaken($company, VendorCredit::class, 'vendor_credit_no', $documentNumber)) {
            throw new RuntimeException("Vendor credit number {$documentNumber} is already in use.");
        }

        $credit = VendorCredit::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'vendor_credit_no' => $documentNumber ?? $this->numbers->next($company, VendorCredit::class, 'vendor_credit_no', 'OB'),
            'vendor_credit_date' => $asOf,
            'status' => VendorCreditStatus::Draft,
            'subtotal_cents' => $amountCents,
            'tax_cents' => 0,
            'total_cents' => $amountCents,
            'currency_code' => $contact->currency_code,
            'memo' => 'Opening balance',
            'is_opening_balance' => true,
        ]);

        $credit->lines()->create([
            'account_id' => $obe->id,
            'description' => 'Opening balance',
            'quantity' => '1.0000',
            'unit_price_cents' => $amountCents,
            'line_subtotal_cents' => $amountCents,
            'line_tax_cents' => 0,
            'line_total_cents' => $amountCents,
            'line_order' => 0,
        ]);

        $this->vendorCreditPoster->post($credit->fresh());

        return $credit->refresh();
    }

    private function postCheque(OpeningBalanceState $state, OpeningBalanceDetail $row, Account $obe): void
    {
        $cheque = Cheque::create([
            'company_id' => $state->company_id,
            'bank_account_id' => $row->bank_account_id,
            'cheque_no' => $row->document_no,
            'cheque_date' => $row->item_date,
            'payee_name' => $row->payee_name,
            'memo' => $row->memo ?? 'Outstanding at conversion — carried over',
            'status' => ChequeStatus::Draft,
            'is_opening_balance' => true,
        ]);

        $cheque->lines()->create([
            'account_id' => $obe->id,
            'description' => 'Opening balance — outstanding cheque',
            'amount_cents' => (int) $row->amount_cents,
            'line_order' => 0,
        ]);

        $this->chequePoster->post($cheque->fresh());
    }

    private function postDeposit(OpeningBalanceState $state, OpeningBalanceDetail $row, Account $obe): void
    {
        $deposit = Deposit::create([
            'company_id' => $state->company_id,
            'bank_account_id' => $row->bank_account_id,
            'deposit_no' => $this->numbers->next($state->company, Deposit::class, 'deposit_no', 'OBD'),
            'deposit_date' => $row->item_date,
            'memo' => $row->memo ?? 'In transit at conversion — carried over',
            'status' => DepositStatus::Draft,
            'is_opening_balance' => true,
        ]);

        $deposit->lines()->create([
            'account_id' => $obe->id,
            'description' => $row->description ?? 'Opening balance — deposit in transit',
            'amount_cents' => (int) $row->amount_cents,
            'line_order' => 0,
        ]);

        $this->depositPoster->post($deposit->fresh());
    }
}
