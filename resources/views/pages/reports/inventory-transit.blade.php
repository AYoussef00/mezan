@if ($report['transit']->isNotEmpty())
    <section class="space-y-3" data-test="inventory-transit">
        <div>
            <flux:heading size="lg">{{ __('inventory_reports.transit') }}</flux:heading>
            <flux:text>{{ __('inventory_reports.transit_note') }}</flux:text>
        </div>
        <div class="overflow-x-auto rounded-xl border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        @foreach (['transfer', 'shipped', 'item', 'from_site', 'to_site'] as $label)
                            <th class="px-4 py-3 text-start font-medium">{{ __('inventory_reports.'.$label) }}</th>
                        @endforeach
                        <th class="px-4 py-3 text-end font-medium">{{ __('inventory_reports.quantity') }}</th>
                        @if ($report['can_cost'])
                            <th class="px-4 py-3 text-end font-medium">{{ __('inventory_reports.value') }} · {{ $company->currency_code }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($report['transit'] as $shipment)
                        <tr wire:key="shipment-{{ $shipment['shipment_id'] }}-{{ $shipment['item_id'] }}">
                            <td class="whitespace-nowrap px-4 py-3"><bdi>{{ $shipment['transfer_no'] }} · #{{ $shipment['shipment_id'] }}</bdi></td>
                            <td class="whitespace-nowrap px-4 py-3">{{ \App\Support\Locales::displayDate($shipment['shipped_on'], $company) }}</td>
                            <td class="px-4 py-3 font-medium">{{ $shipment['name'] }} <bdi class="text-xs text-muted-foreground">{{ $shipment['sku'] }}</bdi></td>
                            <td class="px-4 py-3">{{ $shipment['from'] }}</td>
                            <td class="px-4 py-3">{{ $shipment['to'] }}</td>
                            <td class="px-4 py-3 text-end tabular-nums"><bdi dir="ltr">{{ $qty($shipment['qty']) }}</bdi></td>
                            @if ($report['can_cost'])
                                <td class="px-4 py-3 text-end tabular-nums"><bdi dir="ltr">{{ $shipment['value_cents'] === null ? '—' : number_format($shipment['value_cents'] / 100, 2) }}</bdi></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
