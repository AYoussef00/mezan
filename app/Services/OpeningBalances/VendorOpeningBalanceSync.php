<?php

namespace App\Services\OpeningBalances;

use App\Models\Bill;
use App\Models\Contact;
use App\Models\VendorCredit;
use Illuminate\Support\Collection;

class VendorOpeningBalanceSync extends ContactBalanceDraft
{
    protected const KIND = 'ap';

    /**
     * @return array{net: int, bills: Collection<int, Bill>, credits: Collection<int, VendorCredit>}
     */
    public function currentFor(Contact $contact): array
    {
        $bills = Bill::withoutGlobalScopes()
            ->where('company_id', $contact->company_id)
            ->where('contact_id', $contact->id)
            ->where('is_opening_balance', true)
            ->whereNotNull('journal_entry_id')
            ->whereNull('voided_at')
            ->get();

        $credits = VendorCredit::withoutGlobalScopes()
            ->where('company_id', $contact->company_id)
            ->where('contact_id', $contact->id)
            ->where('is_opening_balance', true)
            ->whereNotNull('journal_entry_id')
            ->whereNull('voided_at')
            ->get();

        return [
            'net' => $this->draftFor($contact)?->amount_cents ?? (int) $bills->sum('total_cents') - (int) $credits->sum('total_cents'),
            'bills' => $bills,
            'credits' => $credits,
        ];
    }

    public function documentNumberFor(Contact $contact): ?string
    {
        if ($draft = $this->draftFor($contact)) {
            return $draft->document_no;
        }

        $current = $this->currentFor($contact);

        if ($current['bills']->count() === 1 && $current['credits']->isEmpty()) {
            return (string) $current['bills']->first()->bill_no;
        }

        if ($current['credits']->count() === 1 && $current['bills']->isEmpty()) {
            return (string) $current['credits']->first()->vendor_credit_no;
        }

        return null;
    }
}
