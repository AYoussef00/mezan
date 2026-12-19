<?php

namespace App\Services\OpeningBalances;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\OpeningBalanceState;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

abstract class BankItemDraft
{
    protected const KIND = '';

    public function create(OpeningBalanceState $state, array $data): OpeningBalanceDetail
    {
        return $this->save($state, null, $data);
    }

    public function update(OpeningBalanceState $state, Model $item, array $data): OpeningBalanceDetail
    {
        return $this->save($state, $item, $data);
    }

    public function remove(OpeningBalanceState $state, Model $item): void
    {
        $state->withDraft(fn (OpeningBalanceState $draft) => $this->existing($draft, $item)->delete());
    }

    private function existing(OpeningBalanceState $draft, Model $item): OpeningBalanceDetail
    {
        if (! $item instanceof OpeningBalanceDetail || ! $item->exists) {
            throw new RuntimeException('Not an opening-balance '.static::KIND.' draft. Posted items are read-only.');
        }

        return $draft->details()->where('company_id', $draft->company_id)->where('kind', static::KIND)
            ->lockForUpdate()->findOrFail($item->id);
    }

    private function save(OpeningBalanceState $state, ?Model $item, array $data): OpeningBalanceDetail
    {
        return $state->withDraft(function (OpeningBalanceState $draft) use ($item, $data) {
            $row = $item ? $this->existing($draft, $item) : $draft->details()->make([
                'company_id' => $draft->company_id, 'kind' => static::KIND,
            ]);
            $row->fill(array_intersect_key($data, array_flip(['bank_account_id', 'amount_cents', 'memo', 'payee_name', 'description'])));
            $row->item_date = $data[static::KIND.'_date'] ?? $row->item_date;
            $row->document_no = $data['cheque_no'] ?? $row->document_no;
            $this->validate($draft, $row);
            $row->save();

            return $row;
        });
    }

    public function validate(OpeningBalanceState $state, OpeningBalanceDetail $row): void
    {
        $bank = Account::query()->where('company_id', $state->company_id)
            ->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)
            ->lockForUpdate()->find($row->bank_account_id);
        if (! $bank || ! $state->company->isHomeCurrency($bank->currency_code) || $row->contact_id !== null) {
            throw new RuntimeException('Choose an active home-currency bank account.');
        }
        if ($row->amount_cents <= 0 || ! $row->item_date || $row->item_date->gt($state->asOf())) {
            throw new RuntimeException('Enter a positive amount and a bank item date on or before the conversion date.');
        }
        if (static::KIND === 'cheque' && (blank($row->document_no) || mb_strlen($row->document_no) > 40 || blank($row->payee_name))) {
            throw new RuntimeException('Enter a cheque number (maximum 40 characters) and payee.');
        }
        foreach ([$row->memo, $row->description, $row->payee_name] as $text) {
            if (mb_strlen((string) $text) > 255) {
                throw new RuntimeException('Bank item text must be at most 255 characters.');
            }
        }
    }
}
