@php
    $qty = static fn ($number) => $number === null ? '—' : rtrim(rtrim(number_format((float) $number, 4), '0'), '.');
    $cost = $report['can_cost'];
    $canDrill = $dashboard || auth()->user()?->canAccessSection($company, \App\Enums\Section::Inventory);
    $fields = ['qty' => 'on_hand'];
    if (! $valuation) {
        if (! $asOf) {
            $fields += ['reserved' => 'reserved', 'available' => 'available'];
        }
        $fields['reorder_point'] = 'reorder';
    }
    if ($cost) {
        $fields += ['avg_cost_cents' => 'unit_cost', 'value_cents' => 'value'];
    }
@endphp
@if ($report['warehouses']->isEmpty())
    <flux:text class="rounded-xl border border-border p-6 text-center">{{ __('inventory_reports.no_access') }}</flux:text>
@else
    <div class="space-y-3">
        <div class="grid items-end gap-3 sm:grid-cols-2 xl:flex xl:flex-wrap">
            <div class="min-w-0 xl:flex-1">
                <flux:input icon="magnifying-glass" wire:model.live.debounce.300ms="search" :label="__('inventory_reports.search')" clearable />
            </div>
            <div class="min-w-0 xl:max-w-xs">
                <flux:select wire:model.live="warehouseId" :label="__('inventory_reports.warehouse')">
                    <flux:select.option value="">{{ __('inventory_reports.all') }}</flux:select.option>
                    @foreach ($report['warehouses'] as $warehouse)
                        <flux:select.option :value="$warehouse->id">{{ $warehouse->code }} · {{ $warehouse->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            @if (! $dashboard || $asOf)
                <div><flux:input type="date" wire:model.live="asOf" :label="__('inventory_reports.as_of')" /></div>
            @endif
            @if (! $valuation)
                <div class="xl:max-w-52">
                    <flux:input type="number" min="0" step="0.0001" wire:model.live.debounce.350ms="threshold"
                        :label="__('inventory_reports.threshold')" :placeholder="__('inventory_reports.default_threshold')" />
                </div>
                <div class="py-2">
                    <flux:switch wire:model.live="lowStockOnly" :label="__('inventory_reports.low_only')" />
                </div>
            @endif
            <flux:button variant="ghost" wire:click="clearFilters">{{ __('inventory_reports.reset') }}</flux:button>
        </div>
        @if (! $valuation)
            @if ($threshold !== '' && ! preg_match('/^\d{1,10}(\.\d{1,4})?$/D', $threshold))
                <flux:text class="text-red-600 dark:text-red-400" role="alert">{{ __('inventory_reports.threshold_error') }}</flux:text>
            @else
                <flux:text size="sm">{{ __('inventory_reports.threshold_help') }}</flux:text>
            @endif
        @endif
        @if ($asOf)
            <flux:text>{{ __('inventory_reports.historical', ['date' => \App\Support\Locales::displayDate($asOf, $company)]) }}</flux:text>
        @endif
        @if (! $cost)
            <flux:text>{{ __('inventory_reports.restricted') }}</flux:text>
        @endif
    </div>

    <dl class="grid grid-cols-2 gap-3 lg:flex" wire:loading.class="opacity-60">
        <div class="flex-1 rounded-xl border border-border p-4">
            <dt class="text-sm text-muted-foreground">{{ __('inventory_reports.items') }}</dt>
            <dd class="mt-2 text-xl font-semibold tabular-nums">{{ number_format($report['item_count']) }}</dd>
        </div>
        @if (! $valuation)
            <div @class(['flex-1 rounded-xl border p-4', 'border-border' => ! $report['low_count'], 'border-amber-300 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/25' => $report['low_count']])>
                <dt class="text-sm">{{ __('inventory_reports.low') }}</dt>
                <dd class="mt-2 text-xl font-semibold tabular-nums">{{ number_format($report['low_count']) }}</dd>
            </div>
            @if (! $asOf)
                <div class="flex-1 rounded-xl border border-border p-4">
                    <dt class="text-sm text-muted-foreground">{{ __('inventory_reports.reserved') }}</dt>
                    <dd class="mt-2 break-words text-xl font-semibold tabular-nums"><bdi dir="ltr">{{ $qty($report['reserved']) }}</bdi></dd>
                </div>
            @endif
        @elseif ($cost)
            <div class="flex-1 rounded-xl border border-border p-4">
                <dt class="text-sm text-muted-foreground">{{ __('inventory_reports.physical') }}</dt>
                <dd class="mt-2 break-words text-xl font-semibold tabular-nums"><bdi dir="ltr">{{ number_format($report['physical_value_cents'] / 100, 2) }}</bdi></dd>
            </div>
        @endif
        @if (! $lowStockOnly || $valuation)
            <div class="flex-1 rounded-xl border border-border p-4">
                <dt class="text-sm text-muted-foreground">{{ __('inventory_reports.transit') }}</dt>
                <dd class="mt-2 break-words text-xl font-semibold tabular-nums">
                    <bdi dir="ltr">{{ $valuation && $cost ? ($report['transit_value_cents'] === null ? '—' : number_format($report['transit_value_cents'] / 100, 2)) : $qty($report['transit_qty']) }}</bdi>
                </dd>
            </div>
        @endif
        @if ($cost)
            <div class="col-span-2 flex-1 rounded-xl border border-border bg-muted p-4">
                <dt class="text-sm">{{ __('inventory_reports.'.($valuation ? 'total' : 'physical')) }} · {{ $company->currency_code }}</dt>
                @php($amount = $valuation ? $report['total_value_cents'] : $report['physical_value_cents'])
                <dd class="mt-2 break-words text-xl font-semibold tabular-nums" data-test="valuation-total">
                    <bdi dir="ltr">{{ $amount === null ? '—' : number_format($amount / 100, 2) }}</bdi>
                </dd>
            </div>
        @endif
    </dl>

    <div class="overflow-x-auto rounded-xl border border-border" wire:loading.class="opacity-60">
        <table class="block w-full text-start text-sm lg:table">
            <thead class="hidden bg-muted text-muted-foreground lg:table-header-group">
                <tr>
                    <th class="px-4 py-3 text-start font-medium">{{ __('inventory_reports.item') }}</th>
                    <th class="px-4 py-3 text-start font-medium">{{ __('inventory_reports.warehouse') }}</th>
                    @foreach ($fields as $label)
                        <th class="px-4 py-3 text-end font-medium">{{ __('inventory_reports.'.$label) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="block divide-y divide-border lg:table-row-group">
                @forelse ($report['rows'] as $row)
                    <tr wire:key="stock-{{ $row['item_id'] }}-{{ $row['warehouse_id'] }}" data-test="{{ $valuation ? 'valuation-row' : 'stock-row' }}"
                        class="grid grid-cols-2 gap-3 p-4 hover:bg-muted/40 lg:table-row">
                        <td class="col-span-2 lg:px-4 lg:py-3">
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($canDrill)
                                    <a href="{{ route('inventory.item-history', [$company, $row['item_id'], 'warehouse' => $row['warehouse_id'], 'as_of' => $asOf ?: null]) }}"
                                        class="font-medium underline decoration-zinc-300 underline-offset-4 hover:decoration-current" data-test="inventory-card">{{ $row['name'] }}</a>
                                @else
                                    <span class="font-medium">{{ $row['name'] }}</span>
                                @endif
                                @if (! $valuation && $row['below_reorder'])
                                    <flux:badge color="amber" size="sm">{{ __('inventory_reports.low') }}</flux:badge>
                                @endif
                            </div>
                            <bdi class="font-mono text-xs text-muted-foreground">{{ $row['sku'] ?: '—' }}</bdi>
                        </td>
                        <td class="col-span-2 text-muted-foreground lg:px-4 lg:py-3">{{ $row['warehouse'] ?? '—' }}</td>
                        @foreach ($fields as $field => $label)
                            <td @class(['break-words tabular-nums lg:px-4 lg:py-3 lg:text-end', 'font-semibold' => in_array($field, ['available', 'value_cents'])])>
                                <div class="text-xs font-normal text-muted-foreground lg:hidden">{{ __('inventory_reports.'.$label) }}</div>
                                <bdi dir="ltr">{{ str_ends_with($field, '_cents') ? number_format($row[$field] / 100, 2) : $qty($row[$field]) }}</bdi>
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr class="block lg:table-row"><td colspan="{{ count($fields) + 2 }}" class="block p-8 text-center text-muted-foreground lg:table-cell">{{ __('inventory_reports.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $report['rows']->links() }}

    @include('pages.reports.inventory-transit', ['report' => $report])
@endif
