<?php

namespace App\Services\OpeningBalances;

use App\Models\Bill;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\OpeningBalanceState;
use App\Models\VendorCredit;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\OpeningBalances\OpeningDocumentNumber;
use RuntimeException;

abstract class ContactBalanceDraft
{
    protected const KIND = '';

    public function __construct(private DocumentNumberGenerator $numbers) {}

    protected function draftFor(Contact $contact): ?OpeningBalanceDetail
    {
        return OpeningBalanceDetail::query()->where('company_id', $contact->company_id)
            ->where('kind', static::KIND)->where('contact_id', $contact->id)->first();
    }

    public function set(OpeningBalanceState $state, Contact $contact, int $signedCents, ?string $documentNumber = null): void
    {
        $state->withDraft(function (OpeningBalanceState $draft) use ($contact, $signedCents, $documentNumber) {
            $row = $draft->details()->firstOrNew(['kind' => static::KIND, 'contact_id' => $contact->id]);
            if ($signedCents === 0) {
                if ($row->exists) {
                    $row->delete();
                }

                return;
            }

            $row->fill([
                'company_id' => $draft->company_id,
                'amount_cents' => $signedCents,
                'currency_code' => $contact->currency_code,
                'document_no' => OpeningDocumentNumber::normalize($documentNumber) ?? $row->document_no,
            ]);
            $this->validate($draft, $row);
            $row->save();
        });
    }

    public function renameDocument(Contact $contact, ?string $documentNumber): bool
    {
        $number = OpeningDocumentNumber::normalize($documentNumber);
        if ($number === null) {
            return false;
        }

        $state = OpeningBalanceState::query()->where('company_id', $contact->company_id)->firstOrFail();

        return $state->withDraft(function (OpeningBalanceState $draft) use ($contact, $number) {
            $row = $draft->details()->where('kind', static::KIND)->where('contact_id', $contact->id)->first();
            if (! $row) {
                return false;
            }
            $row->document_no = $number;
            $this->validate($draft, $row);
            $row->save();

            return true;
        });
    }

    /** Recheck currency, role, ownership and unique references at finalization. */
    public function validate(OpeningBalanceState $state, OpeningBalanceDetail $row): Contact
    {
        $ar = static::KIND === 'ar';
        $contact = Contact::query()->where('company_id', $state->company_id)
            ->where($ar ? 'is_customer' : 'is_vendor', true)->where('is_active', true)
            ->lockForUpdate()->find($row->contact_id);
        if (! $contact || $contact->currency_code !== $row->currency_code || ! $row->amount_cents || $row->bank_account_id !== null) {
            throw new RuntimeException('Review the opening contact balance: invalid contact, amount or changed currency.');
        }
        $number = $row->document_no;
        if ($number !== null) {
            if (OpeningDocumentNumber::isTooLong($number)) {
                throw new RuntimeException('Document number is too long — '.OpeningDocumentNumber::MAX_LENGTH.' characters maximum.');
            }
            $positive = $row->amount_cents > 0;
            [$class, $field] = $ar
                ? ($positive ? [Invoice::class, 'invoice_no'] : [CreditMemo::class, 'credit_memo_no'])
                : ($positive ? [Bill::class, 'bill_no'] : [VendorCredit::class, 'vendor_credit_no']);
            if ($this->numbers->isTaken($state->company, $class, $field, $number)
                || $state->details()->where('kind', static::KIND)->where('contact_id', '!=', $contact->id)
                    ->where('amount_cents', $positive ? '>' : '<', 0)->where('document_no', $number)->exists()) {
                throw new RuntimeException("Document number {$number} is already in use.");
            }
        }

        return $contact;
    }
}
