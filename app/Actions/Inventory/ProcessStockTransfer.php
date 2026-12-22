<?php

namespace App\Actions\Inventory;

use App\Enums\AuditAction;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Models\Warehouse;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\CanonicalJson;
use App\Services\Inventory\StockTransferAccess;
use App\Services\Inventory\StockTransferPosting;
use App\Services\Inventory\WarehouseStock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ProcessStockTransfer
{
    public const SETTLEMENTS = ['receive', 'return', 'shortage'];

    public const POSTINGS = ['ship', 'direct', ...self::SETTLEMENTS];

    public function __construct(
        private readonly StockTransferPosting $posting,
        private readonly AccountingAuditRecorder $audit,
    ) {}

    public function handle(Company $company, string $action, array $input, string $key, ?int $id = null): StockTransfer
    {
        if (! app()->bound('current_company') || (int) app('current_company')->id !== (int) $company->id
            || ($action === 'create') !== ($id === null)) {
            throw new AuthorizationException;
        }
        $data = $this->validate($action, $input, $key);
        $actor = StockTransferAccess::actor($company);
        $apiKeyId = app()->bound('current_api_key') ? app('current_api_key')->id : null;
        $requestKey = hash('sha256', $actor->id.':'.$apiKeyId.':'.$key);
        $hash = hash('sha256', CanonicalJson::encode([$action, $id, $data]));

        return DB::transaction(function () use ($company, $action, $data, $actor, $apiKeyId, $requestKey, $hash, $id) {
            // Serializes the first use of each key, number allocation, period changes and account provisioning.
            $company = Company::lockForUpdate()->findOrFail($company->id);
            if (! $company->usesInventory()) {
                throw new AuthorizationException;
            }
            $prior = StockTransferEvent::where('company_id', $company->id)
                ->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($prior) {
                if (! hash_equals($prior->request_hash, $hash)) {
                    $this->invalid('duplicate_key');
                }

                return StockTransfer::visible($company)->findOrFail($prior->stock_transfer_id);
            }

            $draft = in_array($action, ['create', 'update'], true);
            $transfer = $action === 'create' ? new StockTransfer(['company_id' => $company->id])
                : StockTransfer::visible($company)->lockForUpdate()->findOrFail($id);
            if ($transfer->exists && ! StockTransferAccess::allows($company, $transfer, $action)) {
                throw new AuthorizationException;
            }
            if (isset($data['version']) && $transfer->exists && (int) $data['version'] !== $transfer->version) {
                $this->invalid('stale');
            }
            if ($draft) {
                $this->saveDraft($company, $transfer, $data);
            }
            $transfer->setRelation('lines', $transfer->lines()->where('company_id', $company->id)->lockForUpdate()->get());
            $this->checkState($transfer, $action);
            if (! $draft) {
                $this->lockItems($company, $transfer, $action);
            }

            $today = $company->currentDateTime()->toDateString();
            $date = $draft ? $data['transfer_date'] : ($data['event_date'] ?? $today);
            if (in_array($action, self::POSTINGS, true)) {
                $this->checkDate($company, $transfer, $date, $data['shipment_id'] ?? null);
            }
            $event = $transfer->events()->create([
                'company_id' => $company->id, 'action' => $action, 'event_date' => $date,
                'user_id' => $actor->id, 'api_key_id' => $apiKeyId,
                'shipment_id' => $data['shipment_id'] ?? null, 'notes' => $data['notes'] ?? null,
                'details' => [], 'request_key' => $requestKey, 'request_hash' => $hash,
            ]);

            $entry = null;
            $details = $data['lines'] ?? [];
            if ($action === 'approve' || ($action === 'direct' && $transfer->status === 'draft')) {
                $details = $this->reserve($transfer);
            }
            if ($action === 'cancel') {
                $details = $this->cancel($transfer);
            }
            if (in_array($action, self::POSTINGS, true)) {
                $quantities = $action === 'direct' ? $transfer->lines->pluck('reserved', 'item_id')->all()
                    : array_column($data['lines'], 'quantity', 'item_id');
                if (array_diff(array_keys($quantities), $transfer->lines->pluck('item_id')->all())) {
                    $this->invalid('invalid_item');
                }
                [$details, $entry] = $this->posting->post($company, $transfer, $event, $quantities);
            }

            $transfer->status = $draft ? 'draft' : $transfer->progress();
            $transfer->version = (int) $transfer->version + 1;
            $transfer->save();
            $event->forceFill(['details' => $details, 'journal_entry_id' => $entry?->id, 'posted_at' => now()])->save();
            $this->audit->record($company->id, match ($action) {
                'create' => AuditAction::TransferCreated,
                'update', 'approve' => AuditAction::TransferUpdated,
                'cancel' => AuditAction::TransferVoided,
                default => AuditAction::TransferPosted,
            }, $transfer, [
                'transfer_no' => $transfer->transfer_no, 'version' => $transfer->version,
                'from_warehouse_id' => $transfer->from_warehouse_id, 'to_warehouse_id' => $transfer->to_warehouse_id,
                'action' => $action, 'status' => $transfer->status, 'event_id' => $event->id,
                'event_date' => $date, 'shipment_id' => $event->shipment_id, 'notes' => $event->notes,
                'actor_id' => $actor->id, 'lines' => $details,
                'journal' => $entry ? AccountingAuditRecorder::snapshotJournalEntry($entry) : null,
            ], $entry);

            return $transfer;
        }, 3);
    }

    private function validate(string $action, array $input, string $key): array
    {
        if (! in_array($action, ['create', 'update', 'approve', 'cancel', ...self::POSTINGS], true)) {
            $this->invalid('invalid_state');
        }
        Validator::make(['idempotency_key' => $key], ['idempotency_key' => ['required', 'string', 'max:128']])->validate();
        $draft = in_array($action, ['create', 'update'], true);
        $settle = in_array($action, self::SETTLEMENTS, true);
        $rules = [
            'notes' => [in_array($action, ['return', 'shortage'], true) ? 'required' : 'nullable', 'string', 'max:2000'],
            'version' => [$action === 'update' ? 'required' : 'sometimes', 'integer', 'min:1'],
            'shipment_id' => [$settle ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
        if ($draft) {
            $rules += [
                'from_warehouse_id' => ['required', 'integer', 'min:1', 'different:to_warehouse_id'],
                'to_warehouse_id' => ['required', 'integer', 'min:1'],
                'transfer_date' => ['required', 'date_format:Y-m-d'],
            ];
        } else {
            $rules['event_date'] = ['sometimes', 'date_format:Y-m-d'];
        }
        if ($draft || $settle || $action === 'ship') {
            $rules += [
                'lines' => ['required', 'array', 'list', 'min:1', 'max:200'],
                'lines.*' => ['required', 'array:item_id,quantity'],
                'lines.*.item_id' => ['required', 'integer', 'min:1', 'distinct'],
                'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/D'],
            ];
        } else {
            $rules['lines'] = ['prohibited'];
        }
        $data = Validator::make($input, $rules)->validate();
        if (! $settle) {
            unset($data['shipment_id']);
        }
        foreach ($data['lines'] ?? [] as $i => $line) {
            $data['lines'][$i] = ['item_id' => (int) $line['item_id'], 'quantity' => bcadd((string) $line['quantity'], '0', 4)];
        }

        return $data;
    }

    private function saveDraft(Company $company, StockTransfer $transfer, array $data): void
    {
        if ($transfer->exists && $transfer->status !== 'draft') {
            $this->invalid('invalid_state');
        }
        $transfer->fill(Arr::only($data, ['transfer_date', 'from_warehouse_id', 'to_warehouse_id', 'notes']));
        $sites = Warehouse::where('company_id', $company->id)->where('kind', 'physical')->where('is_active', true)
            ->whereKey([$transfer->from_warehouse_id, $transfer->to_warehouse_id])->orderBy('id')->lockForUpdate()->get();
        if ($sites->count() !== 2 || ! StockTransferAccess::allows($company, $transfer, 'create')) {
            throw new AuthorizationException;
        }
        $items = Item::where('company_id', $company->id)->where('track_inventory', true)->where('is_active', true)
            ->whereKey(array_column($data['lines'], 'item_id'))->orderBy('id')->lockForUpdate()->get(['id']);
        if ($items->count() !== count($data['lines'])) {
            $this->invalid('invalid_item');
        }
        if (! $transfer->exists) {
            $last = StockTransfer::where('company_id', $company->id)->latest('id')->lockForUpdate()->value('transfer_no');
            $transfer->transfer_no = sprintf('WT-%06d', (int) substr((string) $last, 3) + 1);
            $transfer->status = 'draft';
        }
        $transfer->save();
        $transfer->lines()->delete();
        foreach ($data['lines'] as $line) {
            $transfer->lines()->create(['company_id' => $company->id] + $line);
        }
    }

    private function checkState(StockTransfer $transfer, string $action): void
    {
        $valid = match ($action) {
            'create', 'update', 'approve' => $transfer->status === 'draft',
            'cancel' => $transfer->status === 'draft' || $transfer->hasReserved(),
            'direct' => in_array($transfer->status, ['draft', 'approved'], true),
            'ship' => $transfer->hasReserved(),
            default => in_array($transfer->status, ['partially_shipped', 'in_transit', 'partially_received'], true),
        };
        if (! $valid || $transfer->lines->isEmpty()) {
            $this->invalid('invalid_state');
        }
    }

    private function lockItems(Company $company, StockTransfer $transfer, string $action): void
    {
        $items = Item::where('company_id', $company->id)->whereKey($transfer->lines->pluck('item_id'))
            ->when($action !== 'cancel', fn ($q) => $q->where('track_inventory', true))
            ->when(! in_array($action, ['cancel', ...self::SETTLEMENTS], true), fn ($q) => $q->where('is_active', true))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($transfer->lines as $line) {
            if (! $items->has($line->item_id)) {
                $this->invalid('invalid_item');
            }
            $line->setRelation('item', $items[$line->item_id]);
        }
    }

    private function checkDate(Company $company, StockTransfer $transfer, string $date, ?int $shipmentId): void
    {
        $posting = CarbonImmutable::parse($date);
        if ($company->isLockedFor($posting)) {
            throw PeriodLockedException::for($posting, CarbonImmutable::parse($company->lock_date));
        }
        $minimum = $transfer->transfer_date;
        if ($shipmentId !== null) {
            $shipment = $transfer->events()->where('action', 'ship')->whereNotNull('posted_at')->find($shipmentId);
            if (! $shipment) {
                $this->invalid('invalid_shipment');
            }
            $minimum = $shipment->event_date;
        }
        if ($date < $minimum->toDateString() || $date > $company->currentDateTime()->toDateString()) {
            $this->invalid('invalid_date');
        }
    }

    private function reserve(StockTransfer $transfer): array
    {
        $details = [];
        foreach ($transfer->lines as $line) {
            WarehouseStock::reserve($line->item, $transfer->from_warehouse_id, $line->quantity);
            $line->reserved = $line->quantity;
            $line->save();
            $details[] = ['item_id' => $line->item_id, 'quantity' => $line->quantity];
        }

        return $details;
    }

    private function cancel(StockTransfer $transfer): array
    {
        $details = [];
        foreach ($transfer->lines as $line) {
            $qty = $transfer->status === 'draft' ? $line->quantity : $line->reserved;
            if (bccomp($qty, '0', 4) <= 0) {
                continue;
            }
            if ($transfer->status !== 'draft') {
                WarehouseStock::release($line->item, $transfer->from_warehouse_id, $qty);
            }
            $line->reserved = '0';
            $line->cancelled = $qty;
            $line->save();
            $details[] = ['item_id' => $line->item_id, 'quantity' => $qty];
        }

        return $details;
    }

    private function invalid(string $reason): never
    {
        throw ValidationException::withMessages(['transfer' => __('stock_transfers.'.$reason)]);
    }
}
