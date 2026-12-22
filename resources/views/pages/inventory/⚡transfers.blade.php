<?php

use App\Actions\Inventory\ProcessStockTransfer;
use App\Contracts\ClientSafeException;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\StockTransfer;
use App\Services\Inventory\BarcodeResolver;
use App\Services\Inventory\StockTransferAccess;
use App\Services\Inventory\WarehouseAccess;
use Flux\Flux;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Warehouse transfers')] class extends Component
{
    use WithPagination;

    public Company $company;
    #[Url(as: 'q')] public string $search = '';
    #[Url] public string $status = '';
    #[Url(as: 'transfer')] public ?int $selected = null;
    #[Locked] public ?int $editing = null;
    #[Locked] public ?int $version = null;
    #[Locked] public ?int $shipment = null;
    #[Locked] public string $operation = '';
    #[Locked] public string $key = '';
    #[Locked] public array $limits = [];

    public ?int $from = null;
    public ?int $to = null;
    public string $date = '';
    public string $notes = '';
    public string $barcode = '';
    public array $lines = [];

    public function mount(Company $company): void
    {
        abort_unless($company->usesInventory(), 403);
        StockTransferAccess::actor($company);
        $this->company = $company;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedFrom(): void
    {
        if ($this->from === $this->to) {
            $this->to = $this->warehouses->firstWhere('id', '!=', $this->from)?->id;
        }
    }

    #[Computed]
    public function warehouses()
    {
        return WarehouseAccess::visible($this->company);
    }

    #[Computed]
    public function origins()
    {
        return $this->warehouses->filter(fn ($site) => WarehouseAccess::can($this->company, $site->id, 'issue'));
    }

    #[Computed]
    public function items()
    {
        $items = Item::where('company_id', $this->company->id)->where('track_inventory', true)
            ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku']);
        $balances = $this->origins->contains('id', $this->from)
            ? StockBalance::where('company_id', $this->company->id)->where('warehouse_id', $this->from)->get()->keyBy('item_id')
            : collect();

        return $items->mapWithKeys(function ($item) use ($balances) {
            $balance = $balances->get($item->id);
            $available = bcsub($balance?->on_hand ?? '0', $balance?->reserved ?? '0', 4);

            return [$item->id => $item->name.($item->sku ? ' · '.$item->sku : '').' — '.__('stock_transfers.available', ['qty' => $available])];
        });
    }

    #[Computed]
    public function transfers()
    {
        return StockTransfer::visible($this->company)->with(['sourceWarehouse', 'destinationWarehouse'])->withCount('lines')
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($filter) => $filter
                ->where('transfer_no', 'like', '%'.$this->search.'%')->orWhere('notes', 'like', '%'.$this->search.'%')))
            ->latest('id')->paginate(20);
    }

    #[Computed]
    public function document(): ?StockTransfer
    {
        return $this->selected === null ? null : StockTransfer::visible($this->company)
            ->with(['sourceWarehouse', 'destinationWarehouse', 'lines.item', 'events.user', 'events.shipmentLines'])
            ->findOrFail($this->selected);
    }

    #[Computed]
    public function permissions(): array
    {
        return StockTransferAccess::permissions($this->company, $this->document, [
            'update', 'approve', 'ship', 'direct', 'receive', 'return', 'shortage', 'cancel', 'cost',
        ]);
    }

    public function open(string $action, ?int $shipment = null): void
    {
        $this->resetValidation();
        $this->reset(['from', 'to', 'date', 'notes', 'lines', 'barcode', 'limits', 'shipment', 'version', 'editing']);
        $this->operation = $action;
        $this->key = (string) Str::uuid();
        $this->date = $this->company->currentDateTime()->toDateString();
        if ($action === 'create') {
            abort_unless($this->origins->isNotEmpty() && $this->warehouses->count() > 1, 403);
            $this->from = $this->origins->first()->id;
            $this->to = $this->warehouses->firstWhere('id', '!=', $this->from)->id;
            $this->addLine();
        } else {
            $doc = $this->document;
            abort_unless($doc && ($this->permissions[$action] ?? false) && $action !== 'cost', 403);
            $this->editing = $doc->id;
            $this->version = $doc->version;
            if ($action === 'update') {
                $this->from = $doc->from_warehouse_id;
                $this->to = $doc->to_warehouse_id;
                $this->date = $doc->transfer_date->toDateString();
                $this->notes = $doc->notes ?? '';
                $this->lines = $doc->lines->map->only(['item_id', 'quantity'])->all();
            } elseif ($action === 'ship') {
                $this->limits = $doc->lines->where('reserved', '>', 0)->pluck('reserved', 'item_id')->all();
            } elseif (in_array($action, ProcessStockTransfer::SETTLEMENTS, true)) {
                $event = $doc->events->where('action', 'ship')->firstWhere('id', $shipment);
                abort_unless($event, 404);
                $this->shipment = $shipment;
                $this->limits = $event->outstanding();
            }
            foreach ($this->limits as $id => $qty) {
                $this->lines[] = ['item_id' => $id, 'quantity' => ''];
            }
        }
        Flux::modal('transfer-action')->show();
    }

    public function addLine(): void
    {
        if (count($this->lines) < 200) {
            $this->lines[] = ['item_id' => '', 'quantity' => ''];
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function fillAll(): void
    {
        foreach ($this->lines as $i => $line) {
            $this->lines[$i]['quantity'] = $this->limits[$line['item_id']] ?? '';
        }
    }

    public function scan(): void
    {
        $this->resetValidation();
        $this->validate(['barcode' => 'required|string|max:255']);
        $result = BarcodeResolver::resolve($this->company->id, $this->barcode);
        $this->barcode = '';
        $draft = in_array($this->operation, ['create', 'update'], true);
        if (! $result || ($draft ? ! $this->items->has($result['item_id']) : ! isset($this->limits[$result['item_id']]))) {
            $this->addError('barcode', __('stock_transfers.invalid_scan'));
            return;
        }
        $index = collect($this->lines)->search(fn ($line) => (int) $line['item_id'] === $result['item_id']);
        if ($index === false) {
            $index = collect($this->lines)->search(fn ($line) => empty($line['item_id']));
            if ($index === false) {
                $index = count($this->lines);
            }
        }
        $old = $this->lines[$index]['quantity'] ?? '';
        if ($index >= 200 || ($old !== '' && ! preg_match('/^\d{1,10}(?:\.\d{1,4})?$/D', $old))) {
            $this->addError('barcode', __('stock_transfers.invalid_scan'));
            return;
        }
        $qty = bcadd($old === '' ? '0' : $old, $result['quantity'], 4);
        if (! $draft && bccomp($qty, $this->limits[$result['item_id']], 4) > 0) {
            $this->addError('barcode', __('stock_transfers.limit'));
            return;
        }
        $this->lines[$index] = ['item_id' => $result['item_id'], 'quantity' => $qty];
    }

    public function save(ProcessStockTransfer $process): void
    {
        $this->resetValidation();
        abort_unless($this->key !== '' && ($this->operation === 'create' || $this->editing === $this->selected), 403);
        $data = ['notes' => $this->notes];
        if ($this->version) {
            $data['version'] = $this->version;
        }
        if (in_array($this->operation, ['create', 'update'], true)) {
            $data += ['from_warehouse_id' => $this->from, 'to_warehouse_id' => $this->to, 'transfer_date' => $this->date, 'lines' => $this->lines];
        } elseif (in_array($this->operation, ProcessStockTransfer::POSTINGS, true)) {
            $data['event_date'] = $this->date;
            if ($this->shipment) {
                $data['shipment_id'] = $this->shipment;
            }
            if ($this->operation !== 'direct') {
                $data['lines'] = array_values(array_filter($this->lines, fn ($line) => filled($line['quantity'] ?? null)));
            }
        }
        try {
            $transfer = $process->handle($this->company, $this->operation, $data, $this->key, $this->editing);
        } catch (ClientSafeException $error) {
            $this->addError('transfer', match (true) {
                $error instanceof PeriodLockedException => __('stock_transfers.locked'),
                $error instanceof InsufficientStockException => __('stock_transfers.insufficient'),
                default => __($error->clientSafeMessage()),
            });
            return;
        }
        $this->selected = $transfer->id;
        unset($this->document, $this->permissions, $this->transfers, $this->items);
        $this->reset(['operation', 'key', 'limits', 'lines', 'shipment']);
        Flux::modal('transfer-action')->close();
        Flux::toast(variant: 'success', text: __('stock_transfers.saved'));
    }
}; ?>

<section class="w-full space-y-6" id="stock-transfer-workspace">
    @php
        $doc = $this->document;
        $statuses = \App\Models\StockTransfer::STATUSES;
        $colors = ['approved' => 'blue', 'partially_shipped' => 'amber', 'in_transit' => 'amber', 'partially_received' => 'amber', 'completed' => 'emerald'];
        $qty = static fn ($n) => str_contains((string) $n, '.') ? rtrim(rtrim((string) $n, '0'), '.') : (string) $n;
    @endphp
    @if (! $doc)
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <flux:heading size="xl" level="1">{{ __('stock_transfers.title') }}</flux:heading>
                <flux:text class="mt-1">{{ __('stock_transfers.subtitle') }}</flux:text>
            </div>
            @if ($this->warehouses->count() > 1 && $this->origins->isNotEmpty())
                <flux:button variant="primary" icon="plus" wire:click="open('create')">{{ __('stock_transfers.actions.create') }}</flux:button>
            @endif
        </div>
        <div class="grid gap-3 sm:grid-cols-[minmax(16rem,26rem)_15rem]">
            <flux:input icon="magnifying-glass" wire:model.live.debounce.350ms="search" :placeholder="__('stock_transfers.search')" :aria-label="__('stock_transfers.search')" />
            <flux:select wire:model.live="status" :aria-label="__('stock_transfers.status')">
                <option value="">{{ __('stock_transfers.all') }}</option>
                @foreach ($statuses as $value)
                    <option value="{{ $value }}">{{ __('stock_transfers.statuses.'.$value) }}</option>
                @endforeach
            </flux:select>
        </div>
        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full whitespace-nowrap text-start text-sm">
                <thead class="bg-muted"><tr>
                    @foreach (['number', 'date', 'from', 'to', 'items', 'status'] as $column)
                        <th class="px-4 py-3 text-start font-medium">{{ __('stock_transfers.'.$column) }}</th>
                    @endforeach
                </tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->transfers as $transfer)
                        <tr wire:key="transfer-{{ $transfer->id }}">
                            <td class="px-4 py-3"><button type="button" wire:click="$set('selected', {{ $transfer->id }})" class="cursor-pointer font-mono font-semibold underline underline-offset-4 hover:opacity-75" dir="ltr">{{ $transfer->transfer_no }}</button></td>
                            <td class="px-4 py-3">{{ \App\Support\Locales::displayDate($transfer->transfer_date) }}</td>
                            <td class="px-4 py-3">{{ $transfer->sourceWarehouse->name }}</td>
                            <td class="px-4 py-3">{{ $transfer->destinationWarehouse->name }}</td>
                            <td class="px-4 py-3">{{ $transfer->lines_count }}</td>
                            <td class="px-4 py-3"><flux:badge size="sm" :color="$colors[$transfer->status] ?? 'zinc'">{{ __('stock_transfers.statuses.'.$transfer->status) }}</flux:badge></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-12 text-center text-muted-foreground">{{ __('stock_transfers.'.($this->warehouses->count() < 2 ? 'two_sites' : 'empty')) }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->transfers->links() }}
    @else
        @php
            $can = $this->permissions;
            $names = $doc->lines->mapWithKeys(fn ($line) => [$line->item_id => $line->item?->name ?? '#'.$line->item_id]);
            $draft = $doc->status === 'draft';
            $actions = ['update' => $draft, 'approve' => $draft, 'ship' => $doc->hasReserved(), 'direct' => $draft || $doc->status === 'approved', 'cancel' => $draft || $doc->hasReserved()];
        @endphp
        <style>
            @media print {
                body * { visibility: hidden; }
                #stock-transfer-print, #stock-transfer-print * { visibility: visible; color: #111 !important; }
                #stock-transfer-print { position: absolute; inset: 0; width: 100%; }
                #stock-transfer-print .overflow-x-auto { overflow: visible; }
                #stock-transfer-print table { font-size: 9pt; white-space: normal; }
                #stock-transfer-print th, #stock-transfer-print td { padding: 5px !important; }
                #stock-transfer-print tr, #stock-transfer-print article { break-inside: avoid; }
            }
        </style>
        <div class="flex flex-wrap justify-between gap-2 print:hidden">
            <flux:button variant="ghost" icon="list-bullet" wire:click="$set('selected', null)">{{ __('stock_transfers.title') }}</flux:button>
            <div class="flex flex-wrap gap-2">
                @foreach ($actions as $action => $show)
                    @if ($show && $can[$action])
                        <flux:button :variant="in_array($action, ['approve', 'ship']) ? 'primary' : 'outline'" wire:click="open('{{ $action }}')">{{ __('stock_transfers.actions.'.$action) }}</flux:button>
                    @endif
                @endforeach
                <flux:button icon="printer" x-on:click="window.print()">{{ __('stock_transfers.print') }}</flux:button>
            </div>
        </div>
        <div id="stock-transfer-print" class="space-y-6">
            <div class="space-y-4 rounded-xl border border-border p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="hidden print:block">{{ $company->name }} · {{ __('stock_transfers.title') }}</p>
                        <flux:heading size="xl" level="1"><bdi>{{ $doc->transfer_no }}</bdi></flux:heading>
                        <flux:text>{{ \App\Support\Locales::displayDate($doc->transfer_date) }}</flux:text>
                    </div>
                    <flux:badge :color="$colors[$doc->status] ?? 'zinc'">{{ __('stock_transfers.statuses.'.$doc->status) }}</flux:badge>
                </div>
                <div class="grid gap-4 border-t border-border pt-4 sm:grid-cols-2">
                    @foreach (['from' => $doc->sourceWarehouse, 'to' => $doc->destinationWarehouse] as $label => $site)
                        <div>
                            <flux:text>{{ __('stock_transfers.'.$label) }}</flux:text>
                            <span class="font-medium">{{ $site->name }}</span> <bdi class="ms-1 font-mono text-xs text-muted-foreground">{{ $site->code }}</bdi>
                        </div>
                    @endforeach
                </div>
                @if ($doc->notes)<p class="whitespace-pre-line text-sm">{{ $doc->notes }}</p>@endif
            </div>
            <div class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full whitespace-nowrap text-sm tabular-nums">
                    <thead class="bg-muted"><tr>
                        <th class="px-3 py-3 text-start">{{ __('stock_transfers.item') }}</th>
                        @foreach (['quantity', 'reserved', 'shipped', 'transit', 'received', 'returned', 'shortage', 'cancelled'] as $label)
                            <th class="px-3 py-3 text-end">{{ __('stock_transfers.'.$label) }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($doc->lines as $line)
                            <tr>
                                <td class="px-3 py-3 font-medium">{{ $names[$line->item_id] }} <bdi class="text-xs text-muted-foreground">{{ $line->item?->sku }}</bdi></td>
                                @foreach ([$line->quantity, $line->reserved, $line->shipped, $line->inTransit(), $line->received, $line->returned, $line->shortage, $line->cancelled] as $value)
                                    <td class="px-3 py-3 text-end">{{ $qty($value) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @foreach ($doc->events->where('action', 'ship') as $event)
                @if ($pending = $event->outstanding())
                    <article class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-border px-5 py-4">
                        <div>
                            <flux:heading>{{ __('stock_transfers.shipment', ['id' => $event->id]) }} · {{ \App\Support\Locales::displayDate($event->event_date) }}</flux:heading>
                            @foreach ($pending as $item => $open)
                                <flux:text>{{ $names[$item] }} · {{ __('stock_transfers.pending', ['qty' => $qty($open)]) }}</flux:text>
                            @endforeach
                        </div>
                        <div class="flex flex-wrap gap-2 print:hidden">
                            @foreach (['receive', 'return', 'shortage'] as $action)
                                @if ($can[$action])
                                    <flux:button size="sm" :variant="$action === 'receive' ? 'primary' : 'outline'" wire:click="open('{{ $action }}', {{ $event->id }})">{{ __('stock_transfers.actions.'.$action) }}</flux:button>
                                @endif
                            @endforeach
                        </div>
                    </article>
                @endif
            @endforeach
            <div>
                <flux:heading size="lg">{{ __('stock_transfers.history') }}</flux:heading>
                <div class="mt-2 divide-y divide-border">
                    @foreach ($doc->events->reverse() as $event)
                        <article class="grid gap-2 py-4 text-sm md:grid-cols-[12rem_1fr_auto]">
                            <div>
                                <div class="font-medium">{{ __('stock_transfers.events.'.$event->action) }} <bdi>#{{ $event->id }}</bdi></div>
                                <flux:text>{{ \App\Support\Locales::displayDate($event->event_date) }} · {{ $event->user?->name }}</flux:text>
                            </div>
                            <div>
                                @if ($event->shipment_id)<flux:text>{{ __('stock_transfers.shipment', ['id' => $event->shipment_id]) }}</flux:text>@endif
                                @foreach ($event->details as $row)
                                    <p>{{ $names[$row['item_id']] ?? '#'.$row['item_id'] }} × <bdi>{{ $qty($row['quantity']) }}</bdi></p>
                                @endforeach
                                @if ($event->notes)<flux:text>{{ $event->notes }}</flux:text>@endif
                            </div>
                            @if ($can['cost'] && isset($event->details[0]['cost_cents']))
                                <div class="md:text-end">
                                    <bdi>{{ \App\Support\Locales::formatMoney(array_sum(array_column($event->details, 'cost_cents')), $company->currency_code) }}</bdi>
                                    @if ($event->journal_entry_id)<flux:text>{{ __('stock_transfers.journal', ['id' => $event->journal_entry_id]) }}</flux:text>@endif
                                </div>
                            @endif
                        </article>
                    @endforeach
                </div>
            </div>
            <div class="hidden grid-cols-2 gap-10 pt-12 print:grid">
                <p class="border-t pt-2">{{ __('stock_transfers.issued_by') }}</p>
                <p class="border-t pt-2">{{ __('stock_transfers.received_by') }}</p>
            </div>
        </div>
    @endif

    <flux:modal name="transfer-action" class="w-full max-w-2xl">
        @if ($operation)
            @php($isDraft = in_array($operation, ['create', 'update'], true))
            <form wire:submit="save" class="space-y-5" wire:key="operation-{{ $key }}">
                <div>
                    <flux:heading size="lg">{{ __('stock_transfers.actions.'.$operation) }} {{ $doc?->transfer_no }}</flux:heading>
                    @if ($shipment)<flux:text>{{ __('stock_transfers.shipment', ['id' => $shipment]) }}</flux:text>@endif
                    <flux:text class="mt-1">{{ __('stock_transfers.help.'.$operation) }}</flux:text>
                </div>
                @if ($errors->any())
                    <div role="alert" class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">{{ $errors->first() }}</div>
                @endif
                @if ($isDraft)
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:select wire:model.live="from" :label="__('stock_transfers.from')" required>
                            @foreach ($this->origins as $site)<option value="{{ $site->id }}">{{ $site->name }} · {{ $site->code }}</option>@endforeach
                        </flux:select>
                        <flux:select wire:model="to" :label="__('stock_transfers.to')" required>
                            @foreach ($this->warehouses as $site)<option value="{{ $site->id }}" @disabled($site->id === $from)>{{ $site->name }} · {{ $site->code }}</option>@endforeach
                        </flux:select>
                    </div>
                @endif
                @if ($isDraft || in_array($operation, \App\Actions\Inventory\ProcessStockTransfer::POSTINGS, true))
                    <flux:input type="date" wire:model="date" :label="__('stock_transfers.date')" required />
                @endif
                @if ($isDraft || $limits)
                    <div class="flex items-end gap-2">
                        <div class="flex-1"><flux:input wire:model="barcode" wire:keydown.enter.prevent="scan" :label="__('stock_transfers.scan')" autocomplete="off" /></div>
                        <flux:button type="button" wire:click="scan">{{ __('stock_transfers.add') }}</flux:button>
                    </div>
                    <div class="space-y-3">
                        @foreach ($lines as $index => $line)
                            <div class="flex items-end gap-2" wire:key="item-{{ $key }}-{{ $index }}">
                                <div class="min-w-0 flex-1">
                                    @if ($isDraft)
                                        <flux:select wire:model="lines.{{ $index }}.item_id" :label="__('stock_transfers.item')" required>
                                            <option value="">{{ __('stock_transfers.choose') }}</option>
                                            @foreach ($this->items as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                        </flux:select>
                                    @else
                                        <p class="text-sm font-medium">{{ $names[$line['item_id']] ?? '' }}</p>
                                        <flux:text>{{ __('stock_transfers.max', ['qty' => $limits[$line['item_id']] ?? 0]) }}</flux:text>
                                    @endif
                                </div>
                                <div class="w-28 sm:w-36">
                                    <flux:input type="number" min="0.0001" step="0.0001" :max="$limits[$line['item_id']] ?? '9999999999.9999'" wire:model="lines.{{ $index }}.quantity" :label="__('stock_transfers.quantity')" :required="$isDraft" />
                                </div>
                                @if ($isDraft && count($lines) > 1)
                                    <flux:button type="button" icon="trash" variant="ghost" :aria-label="__('stock_transfers.remove')" wire:click="removeLine({{ $index }})" />
                                @endif
                            </div>
                        @endforeach
                        @if ($isDraft)
                            <flux:button variant="ghost" icon="plus" size="sm" type="button" wire:click="addLine">{{ __('stock_transfers.add_line') }}</flux:button>
                        @else
                            <flux:button variant="ghost" size="sm" type="button" wire:click="fillAll">{{ __('stock_transfers.fill') }}</flux:button>
                        @endif
                    </div>
                @endif
                <flux:textarea rows="2" wire:model="notes" :label="__('stock_transfers.notes')" :required="in_array($operation, ['return', 'shortage'], true)" maxlength="2000" />
                <div class="flex flex-wrap justify-end gap-2">
                    <flux:modal.close><flux:button type="button" variant="filled">{{ __('stock_transfers.dismiss') }}</flux:button></flux:modal.close>
                    <flux:button :variant="in_array($operation, ['cancel', 'shortage']) ? 'danger' : 'primary'" type="submit" wire:loading.attr="disabled">
                        {{ $isDraft ? __('stock_transfers.save') : __('stock_transfers.actions.'.$operation) }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
