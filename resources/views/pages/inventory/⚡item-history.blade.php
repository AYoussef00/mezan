<?php

use App\Models\Company;
use App\Models\Item;
use App\Models\StockBalance;
use App\Services\Inventory\WarehouseAccess;
use App\Services\Inventory\WarehouseStock;
use App\Services\Reporting\InventoryReportBuilder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Item history')] class extends Component {
    use WithPagination;

    public Company $company;
    public Item $item;

    #[Url(as: 'warehouse')]
    public ?int $warehouseId = null;

    #[Url(as: 'from')]
    public string $startDate = '';

    #[Url(as: 'as_of')]
    public string $asOf = '';

    #[Url]
    public string $direction = '';

    public string $reorderPoint = '';

    public function mount(Company $company, Item $item): void
    {
        abort_unless((int) $item->company_id === $company->id, 404);
        $this->company = $company;
        $this->item = $item;
        $this->loadReorderPoint();
    }

    public function updated(string $property): void
    {
        if ($property === 'warehouseId') {
            $this->loadReorderPoint();
        }
        if (in_array($property, ['warehouseId', 'startDate', 'asOf', 'direction'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('warehouseId', 'startDate', 'asOf', 'direction', 'reorderPoint');
        $this->resetPage();
    }

    #[Computed]
    public function canManage(): bool
    {
        return $this->item->track_inventory && $this->warehouseId
            && WarehouseAccess::can($this->company, $this->warehouseId, 'manage');
    }

    private function loadReorderPoint(): void
    {
        $this->reorderPoint = $this->canManage ? (string) StockBalance::where('company_id', $this->company->id)
            ->where('warehouse_id', $this->warehouseId)->where('item_id', $this->item->id)->value('reorder_point') : '';
    }

    public function saveReorderPoint(): void
    {
        abort_unless($this->canManage && $this->asOf === '', 403);
        $this->validate(['reorderPoint' => ['nullable', 'regex:/^\d{1,10}(\.\d{1,4})?$/D']]);
        DB::transaction(function () {
            $balance = WarehouseStock::lock($this->item, $this->warehouseId);
            $balance->update(['reorder_point' => $this->reorderPoint === '' ? null : $this->reorderPoint]);
        });
        unset($this->history);
        $this->dispatch('reorder-saved');
    }

    #[Computed]
    public function history(): array
    {
        return app(InventoryReportBuilder::class)->history(
            $this->company, $this->item, $this->warehouseId, $this->startDate ?: null, $this->asOf ?: null, $this->direction,
        );
    }
}; ?>

<section class="w-full space-y-5">
    @php
        $report = $this->history;
        $cost = $report['can_cost'];
        $qty = static fn ($number) => rtrim(rtrim(number_format((float) $number, 4), '0'), '.');
        $sources = __('inventory_reports.sources');
    @endphp
    <div>
        <flux:button :href="route('inventory.index', [$company, 'warehouse' => $warehouseId])" variant="ghost"
            :icon="\App\Support\Locales::isRtl() ? 'arrow-right' : 'arrow-left'" size="sm">
            {{ __('inventory_reports.back') }}
        </flux:button>
    </div>
    <header>
        <flux:subheading>{{ __('inventory_reports.history') }} · <bdi>{{ $item->sku ?: '—' }}</bdi></flux:subheading>
        <flux:heading size="xl" level="1">{{ $item->name }}</flux:heading>
        @if (! $item->track_inventory)
            <flux:badge size="sm">{{ __('inventory_reports.not_tracked') }}</flux:badge>
        @endif
    </header>

    @if ($report['warehouses']->isEmpty())
        <flux:text>{{ __('inventory_reports.no_access') }}</flux:text>
    @else
        <div class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <flux:select wire:model.live="warehouseId" :label="__('inventory_reports.warehouse')">
                <flux:select.option value="">{{ __('inventory_reports.all') }}</flux:select.option>
                @foreach ($report['warehouses'] as $warehouse)
                    <flux:select.option :value="$warehouse->id">{{ $warehouse->code }} · {{ $warehouse->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="date" wire:model.live="startDate" :max="$asOf ?: null" :label="__('inventory_reports.from')" />
            <flux:input type="date" wire:model.live="asOf" :min="$startDate ?: null" :label="__('inventory_reports.through')" />
            <flux:select wire:model.live="direction" :label="__('inventory_reports.direction')">
                <flux:select.option value="">{{ __('inventory_reports.all_movements') }}</flux:select.option>
                @foreach (['in', 'out', 'reversal'] as $choice)
                    <flux:select.option :value="$choice">{{ __('inventory_reports.'.$choice) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button variant="ghost" wire:click="clearFilters">{{ __('inventory_reports.reset') }}</flux:button>
        </div>
        @if (! $cost)
            <flux:text>{{ __('inventory_reports.restricted') }}</flux:text>
        @endif

        @if (! $asOf && $this->canManage)
            <form wire:submit="saveReorderPoint" class="flex flex-wrap items-end gap-3" wire:key="point-{{ $warehouseId }}">
                <flux:input type="number" min="0" step="0.0001" wire:model="reorderPoint" class="sm:max-w-xs"
                    :label="__('inventory_reports.site_reorder')" :placeholder="__('inventory_reports.use_default')" />
                <flux:button type="submit">{{ __('Save') }}</flux:button>
                <span role="status" x-data="{ saved: false }" x-show="saved" x-cloak
                    x-on:reorder-saved.window="saved = true; setTimeout(() => saved = false, 2500)">{{ __('Saved.') }}</span>
            </form>
        @endif

        @foreach ($report['positions'] as $position)
            <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-border bg-muted/40 p-4">
                <div>
                    <flux:heading>{{ $position['warehouse'] ?? __('inventory_reports.all') }}</flux:heading>
                    <flux:text>{{ $asOf ? \App\Support\Locales::displayDate($asOf, $company) : __('inventory_reports.current') }}</flux:text>
                </div>
                <dl class="flex flex-wrap gap-x-6 gap-y-3">
                    @foreach (['qty' => 'on_hand', 'reserved' => 'reserved', 'available' => 'available', 'reorder_point' => 'reorder', 'avg_cost_cents' => 'unit_cost', 'value_cents' => 'value'] as $field => $label)
                        @continue($position[$field] === null || ($asOf && $field === 'available'))
                        <div>
                            <dt class="text-sm text-muted-foreground">{{ __('inventory_reports.'.$label) }} {{ str_ends_with($field, '_cents') ? $company->currency_code : '' }}</dt>
                            <dd class="font-semibold tabular-nums"><bdi dir="ltr">{{ str_ends_with($field, '_cents') ? number_format($position[$field] / 100, 2) : $qty($position[$field]) }}</bdi></dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        @endforeach

        <div class="overflow-x-auto rounded-xl border border-border" wire:loading.class="opacity-60">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        @foreach (['date', 'warehouse', 'source'] as $label)
                            <th class="px-4 py-3 text-start font-medium">{{ __('inventory_reports.'.$label) }}</th>
                        @endforeach
                        <th class="px-4 py-3 text-end font-medium">{{ __('inventory_reports.change') }}</th>
                        @if ($cost)
                            <th class="px-4 py-3 text-end font-medium">{{ __('inventory_reports.movement_cost') }}</th>
                            <th class="px-4 py-3 text-end font-medium">{{ __('inventory_reports.value') }}</th>
                            <th class="px-4 py-3 text-start font-medium">{{ __('inventory_reports.notes') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($report['movements'] as $movement)
                        <tr wire:key="movement-{{ $movement->id }}">
                            <td class="whitespace-nowrap px-4 py-3">{{ \App\Support\Locales::displayDate($movement->movement_date, $company) }}</td>
                            <td class="px-4 py-3">{{ $report['warehouses']->get($movement->warehouse_id, $report['warehouses']->first())->name }}</td>
                            <td class="px-4 py-3">
                                @if ($movement->source_type)
                                    {{ $sources[class_basename($movement->source_type)] ?? class_basename($movement->source_type) }} <bdi>#{{ $movement->source_id }}</bdi>
                                @else
                                    {{ __('inventory_reports.manual') }}
                                @endif
                                @if ($movement->reversal_of_movement_id)
                                    <flux:badge size="sm">{{ __('inventory_reports.reversal') }}</flux:badge>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-end font-medium tabular-nums">
                                <bdi dir="ltr" @class(['text-emerald-700 dark:text-emerald-400' => $movement->qty_change > 0, 'text-red-700 dark:text-red-400' => $movement->qty_change < 0])>{{ $movement->qty_change > 0 ? '+' : '' }}{{ $qty($movement->qty_change) }}</bdi>
                            </td>
                            @if ($cost)
                                <td class="px-4 py-3 text-end tabular-nums"><bdi dir="ltr">{{ number_format($movement->unit_cost_cents / 100, 2) }}</bdi></td>
                                <td class="px-4 py-3 text-end tabular-nums"><bdi dir="ltr">{{ number_format($movement->total_cost_cents / 100, 2) }}</bdi></td>
                                <td class="max-w-sm break-words px-4 py-3 text-muted-foreground">{{ $movement->notes }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $cost ? 7 : 4 }}" class="px-4 py-8 text-center text-muted-foreground">{{ __('inventory_reports.no_movements') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $report['movements']->links() }}
        @include('pages.reports.inventory-transit', ['report' => $report])
    @endif
</section>
