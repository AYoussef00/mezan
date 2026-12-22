<?php

use App\Actions\Inventory\StockCountWorkflow;
use App\Contracts\ClientSafeException;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockCount;
use App\Services\Inventory\BarcodeResolver;
use App\Services\Inventory\WarehouseAccess;
use App\Support\Locales;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Stock counts')] class extends Component
{
    use WithPagination;

    public Company $company;

    #[Locked]
    public ?int $countId = null;

    #[Locked]
    public int $revision = 0;

    public ?int $warehouseId = null;
    public array $itemIds = [];
    public array $quantities = [];
    public string $barcode = '';
    public string $reason = '';
    public array $unitCosts = [];

    public function mount(Company $company): void
    {
        $this->company = $company;
        if ($this->warehouses->count() === 1) {
            $this->warehouseId = $this->warehouses->first()->id;
        }
    }

    #[Computed]
    public function warehouses()
    {
        return WarehouseAccess::visible($this->company)->filter(
            fn ($warehouse) => WarehouseAccess::can($this->company, $warehouse->id, 'count')
        );
    }

    #[Computed]
    public function items()
    {
        return Item::where('company_id', $this->company->id)->where('is_active', true)
            ->where('track_inventory', true)->orderBy('name')->get(['id', 'name', 'sku']);
    }

    #[Computed]
    public function counts()
    {
        return app(StockCountWorkflow::class)->visible()->with(['warehouse', 'counter'])
            ->withCount('lines')->latest('id')->paginate(20);
    }

    #[Computed]
    public function document(): StockCount
    {
        return app(StockCountWorkflow::class)->visible()->with([
            'lines.item', 'warehouse', 'counter', 'approver', 'adjustment',
        ])->findOrFail($this->countId);
    }

    public function start(StockCountWorkflow $workflow): void
    {
        $this->validate(['warehouseId' => ['required', 'integer'], 'itemIds' => ['required', 'array']]);
        $this->open($workflow->start($this->warehouseId, $this->itemIds)->id);
        $this->reset('itemIds');
        $this->resetPage();
    }

    public function open(int $id): void
    {
        $this->resetValidation();
        $this->reset('reason', 'barcode', 'unitCosts');
        $this->countId = $id;
        unset($this->document);
        $this->revision = $this->document->revision;
        $this->quantities = $this->document->lines->pluck('counted_qty', 'item_id')->all();
    }

    public function close(): void
    {
        $this->resetValidation();
        $this->reset('countId', 'quantities', 'reason', 'barcode', 'unitCosts');
    }

    public function scan(): void
    {
        $doc = $this->document;
        abort_unless($doc->status === 'draft' && (int) $doc->counted_by_user_id === auth()->id()
            && WarehouseAccess::can($this->company, $doc->warehouse_id, 'count'), 403);
        $this->resetValidation();
        $this->validate(['barcode' => ['required', 'string', 'max:255']]);
        $scan = BarcodeResolver::resolve($this->company->id, $this->barcode);
        $this->barcode = '';
        if (! $scan || ! $doc->lines->contains('item_id', $scan['item_id'])) {
            $this->addError('barcode', __('stock_counts.unknown'));

            return;
        }
        $id = $scan['item_id'];
        $this->validate(["quantities.$id" => ['nullable', 'numeric', 'regex:/^\d{1,10}(\.\d{1,4})?$/D']]);
        $this->quantities[$id] = bcadd((string) ($this->quantities[$id] ?? '0'), $scan['quantity'], 4);
    }

    public function save(bool $submit = false): void
    {
        $lines = [];
        foreach ($this->quantities as $itemId => $quantity) {
            $lines[] = ['item_id' => $itemId, 'counted_qty' => $quantity === '' ? null : $quantity];
        }
        app(StockCountWorkflow::class)->record($this->countId, $this->revision, $lines, $submit);
        $this->open($this->countId);
        Flux::toast(variant: 'success', text: __('stock_counts.'.($submit ? 'submitted' : 'saved')));
    }

    public function recount(StockCountWorkflow $workflow): void
    {
        $workflow->recount($this->countId, $this->revision);
        $this->open($this->countId);
    }

    public function approve(StockCountWorkflow $workflow): void
    {
        $this->resetValidation();
        try {
            $workflow->approve($this->countId, $this->revision, $this->reason, $this->unitCosts);
        } catch (ClientSafeException $e) {
            $this->addError('count', $e->clientSafeMessage());

            return;
        }
        $this->open($this->countId);
        Flux::toast(variant: 'success', text: __('stock_counts.approved'));
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl" level="1">{{ __('stock_counts.title') }}</flux:heading>
        @if ($countId)
            <flux:button wire:click="close">{{ __('stock_counts.back') }}</flux:button>
        @endif
    </div>

    @if ($errors->any())
        <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-red-700 dark:text-red-300">
            @foreach (array_unique($errors->all()) as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (! $countId)
        @if ($this->warehouses->isNotEmpty())
            <form wire:submit="start" class="space-y-4 rounded-lg border border-border p-4">
                <flux:heading size="lg">{{ __('stock_counts.start') }}</flux:heading>
                <flux:text>{{ __('stock_counts.blind') }}</flux:text>
                <flux:select wire:model="warehouseId" :label="__('stock_counts.warehouse')" required>
                    <flux:select.option value="">{{ __('stock_counts.choose') }}</flux:select.option>
                    @foreach ($this->warehouses as $warehouse)
                        <flux:select.option :value="$warehouse->id">{{ $warehouse->code }} · {{ $warehouse->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <fieldset>
                    <legend class="mb-2 text-sm font-medium">{{ __('stock_counts.items') }}</legend>
                    <div class="grid max-h-52 gap-2 overflow-y-auto rounded-md border border-border p-3 sm:grid-cols-2 lg:grid-cols-3">
                        @forelse ($this->items as $item)
                            <label class="flex items-center gap-2 text-sm" wire:key="item-{{ $item->id }}">
                                <input type="checkbox" wire:model="itemIds" value="{{ $item->id }}">
                                <span>{{ $item->name }} <bdi class="font-mono">{{ $item->sku }}</bdi></span>
                            </label>
                        @empty
                            <flux:text>{{ __('stock_counts.no_items') }}</flux:text>
                        @endforelse
                    </div>
                </fieldset>
                <flux:button type="submit" variant="primary" :disabled="$this->items->isEmpty()">{{ __('stock_counts.start') }}</flux:button>
            </form>
        @endif

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-start text-sm">
                <thead class="bg-muted">
                    <tr>
                        @foreach (['id', 'warehouse', 'counter', 'items', 'status'] as $label)
                            <th class="px-4 py-3 text-start font-medium">{{ __('stock_counts.'.$label) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->counts as $count)
                        <tr wire:key="count-{{ $count->id }}">
                            <td class="px-4 py-3">
                                <button type="button" class="underline" wire:click="open({{ $count->id }})">#{{ $count->id }} · {{ Locales::displayDate($count->created_at) }}</button>
                            </td>
                            <td class="px-4 py-3">{{ $count->warehouse->name }}</td>
                            <td class="px-4 py-3">{{ $count->counter?->name }}</td>
                            <td class="px-4 py-3">{{ $count->lines_count }}</td>
                            <td class="px-4 py-3"><flux:badge size="sm">{{ __('stock_counts.'.$count->status) }}</flux:badge></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="p-6 text-center">{{ __('stock_counts.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->counts->links() }}
    @else
        @php
            $doc = $this->document;
            $mine = (int) $doc->counted_by_user_id === auth()->id() && WarehouseAccess::can($company, $doc->warehouse_id, 'count');
            $editing = $mine && $doc->status === 'draft';
            $review = app(StockCountWorkflow::class)->canReview($doc);
            $approving = $review && $doc->status === 'submitted';
            $cost = $approving && WarehouseAccess::can($company, $doc->warehouse_id, 'cost');
        @endphp
        <div class="space-y-1">
            <flux:heading size="lg">{{ __('stock_counts.reference', ['id' => $doc->id]) }} · {{ $doc->warehouse->name }}</flux:heading>
            <flux:text>{{ __('stock_counts.'.$doc->status) }} · {{ __('stock_counts.counter') }}: {{ $doc->counter?->name }}</flux:text>
            @if ($doc->approved_at)
                <flux:text>{{ __('stock_counts.approver') }}: {{ $doc->approver?->name }} · {{ Locales::displayDate($doc->approved_at) }}</flux:text>
                @if ($doc->adjustment)
                    <flux:text>{{ $doc->adjustment->adjustment_no }} @if ($doc->adjustment->voided_at) ({{ __('Voided') }}) @endif · {{ $doc->reason }}</flux:text>
                @endif
            @endif
        </div>
        @if ($doc->revision !== $revision)
            <flux:text>{{ __('stock_counts.conflict') }}</flux:text>
            <flux:button wire:click="open({{ $doc->id }})">{{ __('stock_counts.reload') }}</flux:button>
        @else
            @if ($editing)
                <flux:text>{{ __('stock_counts.blind') }}</flux:text>
                <form wire:submit="scan" class="flex items-end gap-2">
                    <flux:input wire:model="barcode" :label="__('stock_counts.barcode')" autocomplete="off" />
                    <flux:button type="submit">{{ __('stock_counts.scan') }}</flux:button>
                </form>
            @elseif ($doc->status === 'submitted' && ! $review)
                <flux:text>{{ __('stock_counts.separate') }}</flux:text>
            @endif

            <div class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full text-sm">
                    <thead class="bg-muted">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ __('stock_counts.items') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('stock_counts.quantity') }}</th>
                            @if ($review)
                                <th class="px-4 py-3 text-start">{{ __('stock_counts.snapshot') }}</th>
                                <th class="px-4 py-3 text-start">{{ __('stock_counts.variance') }}</th>
                            @endif
                            @if ($cost)
                                <th class="px-4 py-3 text-start">{{ __('stock_counts.cost') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($doc->lines as $line)
                            <tr wire:key="line-{{ $line->id }}-{{ $revision }}">
                                <td class="px-4 py-3">{{ $line->item?->name }} <bdi class="font-mono">{{ $line->item?->sku }}</bdi></td>
                                <td class="min-w-36 px-4 py-3">
                                    @if ($editing)
                                        <flux:input type="number" min="0" step="0.0001" wire:model="quantities.{{ $line->item_id }}" :aria-label="$line->item?->name" />
                                    @else
                                        <bdi>{{ $line->counted_qty ?? '—' }}</bdi>
                                    @endif
                                </td>
                                @if ($review)
                                    <td class="px-4 py-3"><bdi>{{ $line->snapshot_qty }}</bdi></td>
                                    <td class="px-4 py-3"><bdi>{{ $line->variance() }}</bdi></td>
                                @endif
                                @if ($cost)
                                    <td class="px-4 py-3">
                                        @if (bccomp($line->variance(), '0', 4) > 0)
                                            <flux:input type="number" min="1" step="1" wire:model="unitCosts.{{ $line->item_id }}" :aria-label="__('stock_counts.cost')" :placeholder="__('stock_counts.average')" />
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($approving)
                <form wire:submit="approve" class="space-y-4">
                    <flux:input wire:model="reason" :label="__('stock_counts.reason')" maxlength="1000" />
                    <flux:button variant="primary" type="submit">{{ __('stock_counts.approve') }}</flux:button>
                </form>
            @endif
            <div class="flex flex-wrap gap-2">
                @if ($editing)
                    <flux:button wire:click="save(false)">{{ __('stock_counts.save') }}</flux:button>
                    <flux:button variant="primary" wire:click="save(true)">{{ __('stock_counts.submit') }}</flux:button>
                @endif
                @if ($mine && ! $doc->approved_at)
                    <flux:button wire:click="recount" wire:confirm="{{ __('stock_counts.confirm') }}">{{ __('stock_counts.recount') }}</flux:button>
                @endif
            </div>
        @endif
    @endif
</section>
