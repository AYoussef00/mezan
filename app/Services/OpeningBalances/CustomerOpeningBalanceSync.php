<?php

namespace App\Services\OpeningBalances;

use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use Illuminate\Support\Collection;

class CustomerOpeningBalanceSync extends ContactBalanceDraft
{
    protected const KIND = 'ar';

    /**
     * The customer's live opening documents and their net signed total (in the
     * contact's currency; positive = owed to us).
     *
     * @return array{net: int, invoices: Collection<int, Invoice>, memos: Collection<int, CreditMemo>}
     */
    public function currentFor(Contact $contact): array
    {
        $invoices = Invoice::withoutGlobalScopes()
            ->where('company_id', $contact->company_id)
            ->where('contact_id', $contact->id)
            ->where('is_opening_balance', true)
            ->whereNotNull('journal_entry_id')
            ->whereNull('voided_at')
            ->get();

        $memos = CreditMemo::withoutGlobalScopes()
            ->where('company_id', $contact->company_id)
            ->where('contact_id', $contact->id)
            ->where('is_opening_balance', true)
            ->whereNotNull('journal_entry_id')
            ->whereNull('voided_at')
            ->get();

        return [
            'net' => $this->draftFor($contact)?->amount_cents ?? (int) $invoices->sum('total_cents') - (int) $memos->sum('total_cents'),
            'invoices' => $invoices,
            'memos' => $memos,
        ];
    }

    public function documentNumberFor(Contact $contact): ?string
    {
        if ($draft = $this->draftFor($contact)) {
            return $draft->document_no;
        }

        $current = $this->currentFor($contact);

        if ($current['invoices']->count() === 1 && $current['memos']->isEmpty()) {
            return (string) $current['invoices']->first()->invoice_no;
        }

        if ($current['memos']->count() === 1 && $current['invoices']->isEmpty()) {
            return (string) $current['memos']->first()->credit_memo_no;
        }

        return null;
    }
}
