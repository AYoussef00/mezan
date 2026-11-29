<?php

use App\Models\SubscriptionPlan;
use Flux\Flux;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Site Admin — Subscriptions')] class extends Component {
    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    public string $monthly_price = '0';

    public string $yearly_price = '0';

    public string $currency = 'SAR';

    public bool $is_active = true;

    public int $sort_order = 0;

    /** @var list<string> */
    public array $features = [''];

    public function mount(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);
    }

    public function openCreate(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->resetValidation();
        $this->editingId = null;
        $this->name = '';
        $this->description = '';
        $this->monthly_price = '0';
        $this->yearly_price = '0';
        $this->currency = 'SAR';
        $this->is_active = true;
        $this->sort_order = ((int) SubscriptionPlan::query()->max('sort_order')) + 1;
        $this->features = [''];

        Flux::modal('plan-form')->show();
    }

    public function openEdit(int $planId): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $plan = SubscriptionPlan::query()->findOrFail($planId);

        $this->resetValidation();
        $this->editingId = $plan->id;
        $this->name = $plan->name;
        $this->description = (string) ($plan->description ?? '');
        $this->monthly_price = (string) $plan->monthly_price;
        $this->yearly_price = (string) $plan->yearly_price;
        $this->currency = (string) $plan->currency;
        $this->is_active = (bool) $plan->is_active;
        $this->sort_order = (int) $plan->sort_order;
        $features = $plan->featureList();
        $this->features = $features !== [] ? $features : [''];

        Flux::modal('plan-form')->show();
    }

    public function addFeature(): void
    {
        $this->features[] = '';
    }

    public function removeFeature(int $index): void
    {
        unset($this->features[$index]);
        $this->features = array_values($this->features);

        if ($this->features === []) {
            $this->features = [''];
        }
    }

    public function savePlan(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'monthly_price' => ['required', 'numeric', 'min:0'],
            'yearly_price' => ['required', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'size:3'],
            'is_active' => ['boolean'],
            'sort_order' => ['required', 'integer', 'min:0'],
            'features' => ['array'],
            'features.*' => ['nullable', 'string', 'max:255'],
        ]);

        $features = collect($validated['features'] ?? [])
            ->map(fn ($f) => trim((string) $f))
            ->filter()
            ->values()
            ->all();

        $payload = [
            'name' => $validated['name'],
            'description' => $validated['description'] ?: null,
            'monthly_price' => $validated['monthly_price'],
            'yearly_price' => $validated['yearly_price'],
            'currency' => strtoupper($validated['currency']),
            'is_active' => (bool) $validated['is_active'],
            'sort_order' => (int) $validated['sort_order'],
            'features' => $features,
        ];

        if ($this->editingId) {
            $plan = SubscriptionPlan::query()->findOrFail($this->editingId);
            $plan->fill($payload)->save();
            $message = __('Plan updated.');
        } else {
            $payload['slug'] = $this->uniqueSlug($validated['name']);
            SubscriptionPlan::query()->create($payload);
            $message = __('Plan created.');
        }

        Flux::modal('plan-form')->close();
        Flux::toast(variant: 'success', text: $message);
        unset($this->plans);
    }

    public function toggleActive(int $planId): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $plan = SubscriptionPlan::query()->findOrFail($planId);
        $plan->forceFill(['is_active' => ! $plan->is_active])->save();

        Flux::toast(
            variant: 'success',
            text: $plan->is_active ? __('Plan activated.') : __('Plan deactivated.'),
        );
        unset($this->plans);
    }

    public function deletePlan(int $planId): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $plan = SubscriptionPlan::query()->withCount('users')->findOrFail($planId);

        if ($plan->users_count > 0) {
            Flux::toast(variant: 'warning', text: __('This plan still has assigned users. Reassign them first.'));

            return;
        }

        $plan->delete();
        Flux::toast(variant: 'success', text: __('Plan deleted.'));
        unset($this->plans);
    }

    #[Computed]
    public function plans()
    {
        return SubscriptionPlan::query()
            ->withCount('users')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'plan';
        $slug = $base;
        $i = 2;

        while (SubscriptionPlan::query()
            ->when($this->editingId, fn ($q) => $q->whereKeyNot($this->editingId))
            ->where('slug', $slug)
            ->exists()) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }
}; ?>

<x-pages::admin.layout
    :heading="__('Subscriptions')"
    :subheading="__('Define packages with monthly and yearly pricing, then assign them to users.')"
    content-class="max-w-5xl"
>
    <div class="mb-5 flex justify-end">
        <flux:button variant="primary" icon="plus" wire:click="openCreate" data-test="plan-create">
            {{ __('New plan') }}
        </flux:button>
    </div>

    <div class="space-y-3 lg:hidden">
        @forelse ($this->plans as $plan)
            <div class="rounded-lg border border-border p-4" wire:key="plan-card-{{ $plan->id }}" data-test="plan-row">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="font-medium">{{ $plan->name }}</div>
                        <div class="mt-1 text-xs text-muted-foreground">
                            {{ $plan->formatMonthlyPrice() }} / {{ __('mo') }}
                            · {{ $plan->formatYearlyPrice() }} / {{ __('yr') }}
                        </div>
                    </div>
                    <flux:badge size="sm" :color="$plan->is_active ? 'green' : 'zinc'">
                        {{ $plan->is_active ? __('Active') : __('Inactive') }}
                    </flux:badge>
                </div>
                @if ($plan->featureList() !== [])
                    <ul class="mt-3 list-disc space-y-1 ps-5 text-sm text-muted-foreground">
                        @foreach ($plan->featureList() as $feature)
                            <li>{{ $feature }}</li>
                        @endforeach
                    </ul>
                @endif
                <div class="mt-3 flex flex-wrap gap-2">
                    <flux:button size="sm" variant="ghost" wire:click="openEdit({{ $plan->id }})">{{ __('Edit') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="toggleActive({{ $plan->id }})">
                        {{ $plan->is_active ? __('Deactivate') : __('Activate') }}
                    </flux:button>
                    <flux:button size="sm" variant="danger" wire:click="deletePlan({{ $plan->id }})" wire:confirm="{{ __('Delete this plan?') }}">
                        {{ __('Delete') }}
                    </flux:button>
                </div>
            </div>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground">{{ __('No plans yet. Create the first package.') }}</flux:text>
        @endforelse
    </div>

    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-start">{{ __('Plan') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Monthly') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Yearly') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Features') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Users') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->plans as $plan)
                    <tr wire:key="plan-row-{{ $plan->id }}" data-test="plan-row">
                        <td class="px-4 py-3">
                            <div class="font-medium">{{ $plan->name }}</div>
                            @if ($plan->description)
                                <div class="mt-0.5 text-xs text-muted-foreground">{{ $plan->description }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $plan->formatMonthlyPrice() }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $plan->formatYearlyPrice() }}</td>
                        <td class="px-4 py-3">
                            <ul class="list-disc space-y-0.5 ps-4 text-muted-foreground">
                                @forelse ($plan->featureList() as $feature)
                                    <li>{{ $feature }}</li>
                                @empty
                                    <li class="list-none text-muted-foreground/70">—</li>
                                @endforelse
                            </ul>
                        </td>
                        <td class="px-4 py-3">{{ number_format($plan->users_count) }}</td>
                        <td class="px-4 py-3">
                            <flux:badge size="sm" :color="$plan->is_active ? 'green' : 'zinc'">
                                {{ $plan->is_active ? __('Active') : __('Inactive') }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1">
                                <flux:button size="sm" variant="ghost" wire:click="openEdit({{ $plan->id }})" data-test="plan-edit">{{ __('Edit') }}</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="toggleActive({{ $plan->id }})">
                                    {{ $plan->is_active ? __('Deactivate') : __('Activate') }}
                                </flux:button>
                                <flux:button size="sm" variant="danger" wire:click="deletePlan({{ $plan->id }})" wire:confirm="{{ __('Delete this plan?') }}">
                                    {{ __('Delete') }}
                                </flux:button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ __('No plans yet. Create the first package.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <flux:modal name="plan-form" class="max-w-xl">
        <form wire:submit="savePlan" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingId ? __('Edit plan') : __('New plan') }}</flux:heading>
                <flux:subheading>{{ __('Set pricing and the features shown for this package.') }}</flux:subheading>
            </div>

            <flux:input wire:model="name" :label="__('Plan name')" required data-test="plan-name" />
            <flux:textarea wire:model="description" :label="__('Description')" rows="2" />

            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="monthly_price" type="number" step="0.01" min="0" :label="__('Monthly price')" required data-test="plan-monthly" />
                <flux:input wire:model="yearly_price" type="number" step="0.01" min="0" :label="__('Yearly price')" required data-test="plan-yearly" />
                <flux:input wire:model="currency" maxlength="3" :label="__('Currency')" required data-test="plan-currency" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="sort_order" type="number" min="0" :label="__('Sort order')" />
                <div class="flex items-end pb-1">
                    <flux:switch wire:model="is_active" :label="__('Active')" />
                </div>
            </div>

            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <flux:text class="font-medium">{{ __('Features') }}</flux:text>
                    <flux:button type="button" size="sm" variant="ghost" icon="plus" wire:click="addFeature">{{ __('Add feature') }}</flux:button>
                </div>
                @foreach ($features as $index => $feature)
                    <div class="flex gap-2" wire:key="feature-{{ $index }}">
                        <flux:input wire:model="features.{{ $index }}" class="flex-1" :placeholder="__('e.g. Unlimited invoices')" data-test="plan-feature" />
                        <flux:button type="button" size="sm" variant="ghost" icon="trash" wire:click="removeFeature({{ $index }})" />
                    </div>
                @endforeach
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="plan-save">{{ __('Save plan') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</x-pages::admin.layout>
