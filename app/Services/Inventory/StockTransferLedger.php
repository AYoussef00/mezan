<?php

namespace App\Services\Inventory;

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Services\Audit\AuditMute;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use Illuminate\Validation\ValidationException;

final class StockTransferLedger
{
    public const TRANSIT_CODE = 'INV-TRANSIT';

    public function __construct(
        private readonly EntryNumberGenerator $numbers,
        private readonly JournalPoster $poster,
    ) {}

    /** Called under the company lock. Never silently reuse an unrelated chart account. */
    public function transitAccount(Company $company): int
    {
        $account = Account::withTrashed()->firstOrCreate([
            'company_id' => $company->id, 'code' => self::TRANSIT_CODE,
        ], [
            'name' => 'Inventory in transit',
            'type' => AccountType::Asset,
            'subtype' => AccountSubtype::Inventory,
            'normal_balance' => AccountType::Asset->normalBalance(),
            'is_system' => true, 'is_active' => true,
        ]);
        if (! $account->is_system || ! $account->is_active || $account->trashed()
            || $account->subtype !== AccountSubtype::Inventory || $account->type !== AccountType::Asset) {
            throw ValidationException::withMessages(['account' => __('stock_transfers.transit_account')]);
        }

        return $account->id;
    }

    /** The warehouse contract uses the same item asset at both physical sites. */
    public function accounts(Company $company, Item $item, string $action, int $transit): array
    {
        $loss = $action === 'shortage';
        $other = $loss
            ? ($item->cogs_account_id ?? $company->default_cogs_account_id)
            : ($item->inventory_asset_account_id ?? $company->default_inventory_asset_account_id);

        if (! $other || (int) $other === $transit || ! Account::query()
            ->where('company_id', $company->id)->whereKey($other)->where('is_active', true)
            ->where('type', $loss ? AccountType::Expense : AccountType::Asset)->exists()) {
            throw ValidationException::withMessages(['account' => __('stock_transfers.invalid_account', ['item' => $item->name])]);
        }

        return $action === 'ship' ? [$transit, (int) $other] : [(int) $other, $transit];
    }

    /** @param array<int, int> $nets Signed cents by account, positive = debit. */
    public function post(Company $company, StockTransfer $transfer, StockTransferEvent $event, array $nets): ?JournalEntry
    {
        $nets = array_filter($nets);
        if (! $nets) {
            return null;
        }

        $accounts = Account::where('company_id', $company->id)->whereKey(array_keys($nets))
            ->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
        if ($accounts->count() !== count($nets)) {
            throw ValidationException::withMessages(['account' => __('stock_transfers.transit_account')]);
        }

        return AuditMute::silence(function () use ($company, $transfer, $event, $nets) {
            $entry = JournalEntry::create([
                'company_id' => $company->id,
                'entry_no' => $this->numbers->next($company),
                'entry_date' => $event->event_date,
                'memo' => $transfer->transfer_no.' · '.__('stock_transfers.actions.'.$event->action).' #'.$event->id,
                'source_type' => StockTransferEvent::class,
                'source_id' => $event->id,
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
            $posted = $this->poster->post($entry);
            StockMovement::where('company_id', $company->id)
                ->where('source_type', StockTransferEvent::class)->where('source_id', $event->id)
                ->whereNull('journal_entry_id')->update(['journal_entry_id' => $posted->id]);

            return $posted;
        });
    }
}
