<?php

use App\Hr\Actions\SaveCustodyItem;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Models\CustodyItem;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Custody items')] class extends Component {
    use EnsuresHrEnabled;
    use WithPagination;

    public Company $company;

    public ?int $editingId = null;

    public string $name = '';

    public string $tag = '';

    public string $serialNumber = '';

    public string $category = '';

    public bool $isActive = true;

    public string $notes = '';

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
    }

    #[Computed]
    public function items()
    {
        return CustodyItem::query()->orderBy('name')->paginate(25);
    }

    public function openCreate(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->tag = '';
        $this->serialNumber = '';
        $this->category = '';
        $this->isActive = true;
        $this->notes = '';
        Flux::modal('hr-custody-item-form')->show();
    }

    public function openEdit(int $id): void
    {
        $item = CustodyItem::findOrFail($id);
        $this->editingId = $item->id;
        $this->name = $item->name;
        $this->tag = (string) ($item->tag ?? '');
        $this->serialNumber = (string) ($item->serial_number ?? '');
        $this->category = (string) ($item->category ?? '');
        $this->isActive = $item->is_active;
        $this->notes = (string) ($item->notes ?? '');
        Flux::modal('hr-custody-item-form')->show();
    }

    public function save(SaveCustodyItem $save): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'tag' => ['nullable', 'string', 'max:64'],
            'serialNumber' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'isActive' => ['boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        $item = $this->editingId ? CustodyItem::findOrFail($this->editingId) : null;

        $save->handle([
            'name' => $this->name,
            'tag' => $this->tag,
            'serial_number' => $this->serialNumber,
            'category' => $this->category,
            'is_active' => $this->isActive,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ], $item);

        Flux::modal('hr-custody-item-form')->close();
        unset($this->items);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Custody items') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Assets and equipment that can be assigned to employees (عهد).') }}</flux:text>
        </div>
        <flux:button wire:click="openCreate" icon="plus" variant="primary">{{ __('Item') }}</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Name') }}</th>
                    <th class="px-4 py-2">{{ __('Tag') }}</th>
                    <th class="px-4 py-2">{{ __('Serial') }}</th>
                    <th class="px-4 py-2">{{ __('Category') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->items as $item)
                    <tr class="border-t border-border" wire:key="hr-item-{{ $item->id }}">
                        <td class="px-4 py-2">
                            <button type="button" class="font-medium hover:underline" wire:click="openEdit({{ $item->id }})">{{ $item->name }}</button>
                        </td>
                        <td class="px-4 py-2 font-mono">{{ $item->tag }}</td>
                        <td class="px-4 py-2 font-mono">{{ $item->serial_number }}</td>
                        <td class="px-4 py-2">{{ $item->category }}</td>
                        <td class="px-4 py-2">{{ $item->is_active ? __('Active') : __('Inactive') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ __('No custody items yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->items->links() }}

    <flux:modal name="hr-custody-item-form" class="max-w-md">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? __('Edit item') : __('New item') }}</flux:heading>
            <flux:input wire:model="name" :label="__('Name')" required />
            <flux:input wire:model="tag" :label="__('Tag')" />
            <flux:input wire:model="serialNumber" :label="__('Serial number')" />
            <flux:input wire:model="category" :label="__('Category')" />
            <flux:switch wire:model="isActive" :label="__('Active')" />
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="2" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-custody-item-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
