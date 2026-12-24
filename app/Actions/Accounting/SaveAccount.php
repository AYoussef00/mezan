<?php

namespace App\Actions\Accounting;

use App\Enums\AccountSubtype;
use App\Enums\CashFlowActivity;
use App\Enums\JurisdictionCapability;
use App\Models\Account;
use App\Models\CostCenter;
use App\Observers\AccountObserver;
use App\Support\Gifi\GifiCatalog;
use App\Support\Reporting\CashFlowBucket;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a chart-of-accounts account. Shared by the Livewire
 * Chart of Accounts page and the API. Pure CRUD — there is no poster.
 *
 * System accounts (is_system) and accounts that already carry journal lines
 * keep their subtype/type/normal_balance fixed; their code and name remain
 * editable. The caller is responsible for rejecting subtype changes (the API
 * does so with a 422). This Action never overwrites the protected derivations.
 *
 * Expected $data shape:
 *   code:           string
 *   name:           string
 *   subtype:            string   (AccountSubtype value; ignored for system accounts)
 *   gifi_code:          ?string  (GIFI line code; cleared when unrecognised)
 *   default_tax_code_id: ?int    (default tax code for Income / Expense accounts;
 *                                 falsy values clear it)
 *   parent_id:          ?int
 *   description:        ?string
 *   is_active:          ?bool
 *   use_in_transfers:   ?bool    (offer the account on the transfer form)
 *   use_for_expenses:   ?bool    (offer the account as an expense's Paid from;
 *                                 kept only on non-system current, long-term,
 *                                 or other liabilities)
 *   cash_flow_activity: ?string  (CashFlowActivity value; ignored for accounts
 *                                 that are not their own cash-flow activity line)
 *   is_group:           ?bool    (main account: rolls up sub-accounts, takes no lines)
 *   requires_cost_center: ?bool  (every line needs a cost center; needs a default)
 *   default_cost_center_id: ?int (filled on lines that name no cost center)
 *   is_frozen:          ?bool    (refuses new postings)
 *
 * An account cannot be saved under a parent that already carries lines.
 */
final class SaveAccount
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Account $account = null): Account
    {
        return DB::transaction(function () use ($data, $account): Account {
            $subtype = AccountSubtype::from($data['subtype']);

            // Subtype/type/normal_balance are frozen on system accounts and on any
            // account that already carries journal lines (draft or posted) — retyping
            // a transacted account would silently rewrite history on every report.
            $typeLocked = $account !== null
                && ($account->is_system || $account->journalLines()->exists());

            $attributes = [
                'name' => $data['name'],
                'parent_id' => $data['parent_id'] ?? null,
                'description' => $data['description'] ?? null,
            ];

            if (array_key_exists('is_active', $data)) {
                $attributes['is_active'] = (bool) $data['is_active'];
            }

            if (array_key_exists('use_in_transfers', $data)) {
                $attributes['use_in_transfers'] = (bool) $data['use_in_transfers'];
            }

            if (array_key_exists('is_frozen', $data)) {
                $attributes['is_frozen'] = (bool) $data['is_frozen'];
            }

            if (array_key_exists('custom_account_type_id', $data)) {
                $attributes['custom_account_type_id'] = $data['custom_account_type_id'] ?: null;
            }

            $attributes += $this->treeAttributes($data, $account);

            // Code is editable everywhere; subtype/type derivations stay protected on system accounts.
            $attributes['code'] = $data['code'];

            // GIFI line mapping (Canadian CRA reporting). Persist only recognised
            // codes; anything unknown clears the mapping rather than storing junk.
            if (array_key_exists('gifi_code', $data) && app('current_company')->supports(JurisdictionCapability::GifiCodeMapping)) {
                $attributes['gifi_code'] = ($data['gifi_code'] && GifiCatalog::find((string) $data['gifi_code']) !== null)
                    ? (string) $data['gifi_code']
                    : null;
            }
            // Optional account-level default tax code (used to pre-fill
            // transaction lines). Falsy values clear it.
            if (array_key_exists('default_tax_code_id', $data)) {
                $attributes['default_tax_code_id'] = $data['default_tax_code_id'] ?: null;
            }

            if (! $typeLocked) {
                $attributes['subtype'] = $subtype;
                $attributes['type'] = $subtype->type();
                $attributes['normal_balance'] = $subtype->type()->normalBalance();
            }

            // "Use to pay expenses" only sticks on a user's own loan-style
            // liability; anything else (including a system account, or an
            // account retyped away from a liability) has it cleared.
            if (array_key_exists('use_for_expenses', $data)) {
                $effectiveSubtype = $typeLocked ? $account->subtype : $subtype;

                $attributes['use_for_expenses'] = (bool) $data['use_for_expenses']
                    && $effectiveSubtype->canOptIntoExpensePayments()
                    && ! ($account !== null && $account->is_system);
            }

            // Only Bank / Credit Card accounts may be foreign-denominated, and the
            // currency is fixed once the account carries any posted activity.
            if (array_key_exists('currency_code', $data) && $this->currencyEligible($subtype, $account)) {
                $attributes['currency_code'] = $this->normalizeCurrency($data['currency_code']);
            }

            // The cash-flow activity override only sticks for accounts that are
            // already their own activity line; Bank / P&L accounts (null default)
            // never carry one, so we clear it to keep the column clean.
            if (array_key_exists('cash_flow_activity', $data)) {
                $effectiveType = $typeLocked ? $account->type : $subtype->type();
                $effectiveSubtype = $typeLocked ? $account->subtype : $subtype;
                $default = CashFlowBucket::forValues($effectiveType, $effectiveSubtype);

                $attributes['cash_flow_activity'] = ($default !== null && $data['cash_flow_activity'])
                    ? CashFlowActivity::from($data['cash_flow_activity'])
                    : null;
            }

            if ($account && $account->exists) {
                $account->update($attributes);

                return $account;
            }

            return Account::create($attributes + [
                'is_active' => $data['is_active'] ?? true,
            ]);
        });
    }

    /**
     * The main-account flag and the cost-center settings, refusing a parent
     * that already carries lines ({@see AccountObserver} promotes the parent
     * to a main account once the child is saved). A main account only rolls up its
     * sub-accounts, so it cannot already carry lines or be a system account, and
     * it takes no cost center.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function treeAttributes(array $data, ?Account $account): array
    {
        $attributes = [];
        $exists = $account !== null && $account->exists;

        $isGroup = array_key_exists('is_group', $data)
            ? (bool) $data['is_group']
            : (bool) ($account?->is_group ?? false);

        if ($exists && $isGroup && ! $account->is_group) {
            if ($account->is_system) {
                throw ValidationException::withMessages(['is_group' => __('A system account cannot become a main account.')]);
            }

            if ($account->journalLines()->exists()) {
                throw ValidationException::withMessages(['is_group' => __('This account has transactions, so it cannot become a main account.')]);
            }
        }

        if ($exists && ! $isGroup && $account->is_group && $account->children()->exists()) {
            throw ValidationException::withMessages(['is_group' => __('This account has sub-accounts, so it must stay a main account.')]);
        }

        $attributes['is_group'] = $isGroup;

        $centerId = array_key_exists('default_cost_center_id', $data)
            ? ($data['default_cost_center_id'] ?: null)
            : $account?->default_cost_center_id;
        $requires = array_key_exists('requires_cost_center', $data)
            ? (bool) $data['requires_cost_center']
            : (bool) ($account?->requires_cost_center ?? false);

        if ($isGroup) {
            $centerId = null;
            $requires = false;
        }

        if ($centerId !== null && ! CostCenter::query()->postable()->whereKey($centerId)->exists()) {
            throw ValidationException::withMessages(['default_cost_center_id' => __('Choose an active cost center that is not a main cost center.')]);
        }

        if ($requires && $centerId === null) {
            throw ValidationException::withMessages(['default_cost_center_id' => __('Choose a default cost center for an account that requires one.')]);
        }

        $attributes['default_cost_center_id'] = $centerId;
        $attributes['requires_cost_center'] = $requires;

        $parentId = $data['parent_id'] ?? null;

        if ($parentId && $parentId !== $account?->parent_id) {
            $parent = Account::query()->find($parentId);

            if ($parent !== null && ! $parent->is_group && $parent->journalLines()->exists()) {
                throw ValidationException::withMessages(['parent_id' => __('The parent account already has transactions, so it cannot hold sub-accounts.')]);
            }
        }

        return $attributes;
    }

    private function currencyEligible(AccountSubtype $subtype, ?Account $account): bool
    {
        // Foreign denomination is only meaningful once the company has enabled
        // multi-currency, and only on Bank / Credit Card accounts.
        if (! app('current_company')->isMulticurrencyEnabled()) {
            return false;
        }

        if (! in_array($subtype, [AccountSubtype::Bank, AccountSubtype::CreditCard], true)) {
            return false;
        }

        // Lock the currency once the account has posted lines.
        return $account === null || ! $account->journalLines()->exists();
    }

    private function normalizeCurrency(?string $code): ?string
    {
        $code = $code !== null ? mb_strtoupper(trim($code)) : null;

        if ($code === null || $code === '' || app('current_company')->isHomeCurrency($code)) {
            return null;
        }

        return $code;
    }
}
