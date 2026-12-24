<?php

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Support\Accounting\TreeCode;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Cost centers')] class extends Component {
    public Company $company;

    public string $search = '';

    public bool $showInactive = false;

    /** The cost center selected in the tree; null while the form holds a new one. */
    public ?int $editingId = null;

    public string $form_code = '';

    /** The code the form suggested; it follows the parent until the user types their own. */
    public string $suggestedCode = '';

    public string $form_name = '';

    public ?int $form_parent_id = null;

    public bool $form_is_group = false;

    public bool $form_is_active = true;

    public string $form_description = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->startNew(null);
    }

    /**
     * "New": a sub-center of the selected main center, a sibling of the
     * selected sub-center, or a top-level center — with its next code filled in.
     */
    public function addNew(): void
    {
        $selected = $this->editingId !== null ? CostCenter::find($this->editingId) : null;

        $parent = $selected === null
            ? null
            : (($selected->is_group || $selected->children()->exists()) ? $selected : $selected->parent);

        $this->startNew($parent);
    }

    public function addChild(int $parentId): void
    {
        $this->startNew(CostCenter::findOrFail($parentId));
    }

    private function startNew(?CostCenter $parent): void
    {
        $this->resetForm();
        $this->form_parent_id = $parent?->id;
        $this->suggestedCode = $this->form_code = $this->nextCode($parent);
    }

    public function select(int $id): void
    {
        $center = CostCenter::findOrFail($id);

        $this->resetErrorBag();
        $this->editingId = $center->id;
        $this->form_code = $center->code;
        $this->suggestedCode = '';
        $this->form_name = $center->name;
        $this->form_parent_id = $center->parent_id;
        $this->form_is_group = (bool) $center->is_group;
        $this->form_is_active = (bool) $center->is_active;
        $this->form_description = $center->description ?? '';
    }

    public function updatedFormParentId(): void
    {
        if ($this->editingId === null && $this->form_code === $this->suggestedCode) {
            $parent = $this->form_parent_id !== null ? CostCenter::find($this->form_parent_id) : null;
            $this->suggestedCode = $this->form_code = $this->nextCode($parent);
        }
    }

    private function nextCode(?CostCenter $parent): string
    {
        return TreeCode::next(
            $parent?->code,
            CostCenter::withTrashed()->where('parent_id', $parent?->id)->pluck('code')->map(fn ($c) => (string) $c)->all(),
            fn (string $code) => CostCenter::withTrashed()->where('code', $code)->exists(),
        );
    }

    public function save(): void
    {
        $editing = $this->editingId !== null ? CostCenter::findOrFail($this->editingId) : null;

        $validated = $this->validate([
            'form_code' => [
                'required', 'string', 'max:20',
                Rule::unique('cost_centers', 'code')->where('company_id', $this->company->id)->ignore($editing?->id),
            ],
            'form_name' => ['required', 'string', 'max:255'],
            'form_parent_id' => [
                'nullable', 'integer',
                Rule::exists('cost_centers', 'id')->where('company_id', $this->company->id)->whereNull('deleted_at'),
                function (string $attribute, mixed $value, \Closure $fail) use ($editing): void {
                    if ($value === null || $editing === null) {
                        return;
                    }

                    if (in_array((int) $value, [$editing->id, ...$this->descendantIds($editing->id)], true)) {
                        $fail(__('That parent would create a circular relationship.'));
                    }
                },
            ],
            'form_is_group' => ['boolean'],
            'form_is_active' => ['boolean'],
            'form_description' => ['nullable', 'string'],
        ]);

        if ($editing !== null && $validated['form_is_group'] && ! $editing->is_group && $editing->journalLines()->exists()) {
            $this->addError('form_is_group', __('This cost center has entries, so it cannot become a main cost center.'));

            return;
        }

        if ($editing !== null && ! $validated['form_is_group'] && $editing->children()->exists()) {
            $this->addError('form_is_group', __('This cost center has sub-centers, so it must stay a main cost center.'));

            return;
        }

        $parentId = $validated['form_parent_id'] ?: null;

        if ($parentId !== null) {
            $parent = CostCenter::findOrFail($parentId);

            if (! $parent->is_group) {
                if ($parent->journalLines()->exists()) {
                    $this->addError('form_parent_id', __('The parent cost center already has entries, so it cannot hold sub-centers.'));

                    return;
                }

                // A main cost center can't be any account's default.
                $parent->update(['is_group' => true]);
                Account::query()->where('default_cost_center_id', $parent->id)->update(['default_cost_center_id' => null, 'requires_cost_center' => false]);
            }
        }

        $attributes = [
            'code' => $validated['form_code'],
            'name' => $validated['form_name'],
            'parent_id' => $parentId,
            'is_group' => $validated['form_is_group'],
            'is_active' => $validated['form_is_active'],
            'description' => $validated['form_description'] ?: null,
        ];

        if ($editing !== null) {
            $editing->update($attributes);
            $center = $editing;
        } else {
            $center = CostCenter::create($attributes);
        }

        if ($center->is_group) {
            Account::query()->where('default_cost_center_id', $center->id)->update(['default_cost_center_id' => null, 'requires_cost_center' => false]);
        }

        unset($this->tree, $this->parentOptions);
        $this->select($center->id);

        Flux::toast(variant: 'success', text: __('Cost center saved.'));
    }

    public function deleteCenter(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $center = CostCenter::findOrFail($this->editingId);

        $refusal = match (true) {
            $center->children()->exists() => __('Delete or move its sub-centers first.'),
            $center->journalLines()->exists() => __('This cost center has entries; deactivate it instead.'),
            Account::query()->where('default_cost_center_id', $center->id)->exists() => __('Accounts use this cost center as their default; change them first.'),
            default => null,
        };

        if ($refusal !== null) {
            Flux::toast(variant: 'danger', text: $refusal);

            return;
        }

        $center->delete();
        unset($this->tree, $this->parentOptions);
        $this->startNew(null);

        Flux::toast(variant: 'success', text: __('Cost center deleted.'));
    }

    /**
     * @return list<int>
     */
    private function descendantIds(int $rootId): array
    {
        $byParent = CostCenter::query()->whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [];
        $queue = [$rootId];

        while ($queue !== []) {
            foreach ($byParent->get(array_shift($queue), collect()) as $child) {
                $ids[] = (int) $child->id;
                $queue[] = (int) $child->id;
            }
        }

        return $ids;
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function tree(): array
    {
        $centers = CostCenter::query()
            ->when(! $this->showInactive, fn ($q) => $q->where('is_active', true))
            ->orderBy('code')
            ->get(['id', 'parent_id', 'code', 'name', 'is_group', 'is_active']);

        $byId = $centers->keyBy('id');
        $byParent = $centers->groupBy(fn (CostCenter $c) => ($c->parent_id !== null && $byId->has($c->parent_id)) ? $c->parent_id : 0);

        $visible = null;
        $needle = mb_strtolower(trim($this->search));

        if ($needle !== '') {
            $visible = [];

            foreach ($centers as $center) {
                $matches = str_contains(mb_strtolower($center->code), $needle) || str_contains(mb_strtolower($center->name), $needle);

                for ($node = $matches ? $center : null; $node !== null && ! isset($visible[$node->id]); $node = $byId->get($node->parent_id)) {
                    $visible[$node->id] = true;
                }
            }
        }

        $build = function (int $key) use (&$build, $byParent, $visible): array {
            return $byParent->get($key, collect())
                ->filter(fn (CostCenter $c) => $visible === null || isset($visible[$c->id]))
                ->map(fn (CostCenter $c) => [
                    'id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'group' => $c->is_group || $byParent->has($c->id),
                    'inactive' => ! $c->is_active,
                    'frozen' => false,
                    'children' => $build($c->id),
                ])
                ->values()
                ->all();
        };

        return $build(0);
    }

    /**
     * @return array<int, true>
     */
    #[Computed]
    public function openIds(): array
    {
        if (trim($this->search) !== '') {
            return CostCenter::query()->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        }

        $open = [];
        $id = $this->editingId !== null ? CostCenter::query()->whereKey($this->editingId)->value('parent_id') : null;

        while ($id !== null && ! isset($open[$id])) {
            $open[(int) $id] = true;
            $id = CostCenter::query()->whereKey($id)->value('parent_id');
        }

        return $open;
    }

    /**
     * @return \Illuminate\Support\Collection<int, CostCenter>
     */
    #[Computed]
    public function parentOptions()
    {
        $excluded = $this->editingId !== null ? [$this->editingId, ...$this->descendantIds($this->editingId)] : [];

        return CostCenter::query()
            ->whereNotIn('id', $excluded)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    #[Computed]
    public function selectedCenter(): ?CostCenter
    {
        return $this->editingId !== null
            ? CostCenter::query()->withCount(['children', 'journalLines'])->find($this->editingId)
            : null;
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->reset(['editingId', 'form_code', 'suggestedCode', 'form_name', 'form_parent_id', 'form_is_group', 'form_description']);
        $this->form_is_active = true;
    }
}; ?>

@php
    $selected = $this->selectedCenter;
    $treeKey = trim($search) !== '' ? 'q'.crc32($search.($showInactive ? '1' : '0')) : 't'.($showInactive ? '1' : '0');
@endphp

<section class="w-full">
    <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Cost centers') }}</flux:heading>
            <flux:subheading>{{ __('Group cost centers under main centers. Entries are charged to the sub-centers.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button variant="primary" icon="plus" wire:click="addNew" data-test="new-cost-center-button">{{ __('New') }}</flux:button>
            <flux:button icon="check" type="submit" form="cost-center-form">{{ __('Save') }}</flux:button>
            <flux:button
                icon="trash"
                variant="danger"
                wire:click="deleteCenter"
                wire:confirm="{{ __('Delete this cost center? This cannot be undone.') }}"
                :disabled="$selected === null"
                data-test="cost-center-delete-button"
            >
                {{ __('Delete') }}
            </flux:button>
            <flux:button icon="book-open-text" :href="route('accounts.index', ['company' => $company->slug])" wire:navigate>{{ __('Chart of Accounts') }}</flux:button>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <div class="flex min-h-[24rem] flex-col rounded-lg border border-border bg-white p-3 dark:bg-zinc-900">
            <div class="mb-3 flex items-center gap-2">
                <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search code or name…') }}" icon="magnifying-glass" size="sm" class="flex-1" />
                <flux:switch wire:model.live="showInactive" :label="__('Show inactive')" />
            </div>

            <ul
                x-data="{ activeId: @js($editingId) }"
                x-effect="activeId = $wire.editingId"
                class="flex-1 space-y-1 overflow-y-auto lg:max-h-[70vh]"
                data-test="cost-centers-tree"
            >
                @forelse ($this->tree as $node)
                    @include('partials.tree-node', [
                        'node' => $node,
                        'selectedId' => $editingId,
                        'select' => 'select',
                        'openIds' => $this->openIds,
                        'keyPrefix' => $treeKey,
                    ])
                @empty
                    <li class="py-8 text-center text-sm text-muted-foreground">
                        {{ trim($search) !== '' ? __('No cost centers match your search.') : __('No cost centers yet. Fill in the form to add the first one.') }}
                    </li>
                @endforelse
            </ul>
        </div>

        <div class="rounded-lg border border-border bg-white p-4 dark:bg-zinc-900">
            <form id="cost-center-form" wire:submit="save" class="space-y-5">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <flux:heading size="lg">
                        {{ $selected ? $selected->code.' — '.$selected->name : __('New cost center') }}
                    </flux:heading>
                    @if ($selected?->is_group)
                        <flux:button size="sm" icon="plus" wire:click="addChild({{ $selected->id }})" data-test="cost-center-add-child">{{ __('Add sub-center') }}</flux:button>
                    @endif
                </div>

                @if ($selected)
                    <div class="flex flex-wrap gap-6 rounded-md bg-muted px-3 py-2 text-sm text-muted-foreground">
                        <div>{{ __('Sub-centers: :count', ['count' => $selected->children_count]) }}</div>
                        <div>{{ __('Entries: :count', ['count' => $selected->journal_lines_count]) }}</div>
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    <flux:input wire:model="form_code" :label="__('Cost center code')" required data-test="cost-center-code" />
                    <div class="md:col-span-2">
                        <flux:input wire:model="form_name" :label="__('Cost center name')" required data-test="cost-center-name" />
                    </div>
                </div>

                <flux:select wire:model.live="form_parent_id" :label="__('Main cost center (parent)')" :description="__('Leave empty for a top-level cost center.')" data-test="cost-center-parent">
                    <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                    @foreach ($this->parentOptions as $option)
                        <flux:select.option :value="$option->id">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:checkbox
                    wire:model="form_is_group"
                    :label="__('Main cost center (holds sub-centers)')"
                    :description="__('A main cost center only totals its sub-centers; entries are charged to the sub-centers.')"
                    data-test="cost-center-is-group"
                />
                @error('form_is_group') <flux:text class="text-sm text-rose-600">{{ $message }}</flux:text> @enderror

                <flux:textarea wire:model="form_description" :label="__('Description')" rows="2" />

                <flux:switch wire:model="form_is_active" :label="__('Active')" />

                <div class="flex justify-end">
                    <flux:button variant="primary" type="submit" data-test="cost-center-save">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </div>
    </div>
</section>
