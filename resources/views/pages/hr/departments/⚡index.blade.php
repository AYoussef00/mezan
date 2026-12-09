<?php

use App\Hr\Actions\SaveDepartment;
use App\Hr\Actions\SavePosition;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Models\Department;
use App\Hr\Models\Position;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Departments')] class extends Component {
    use EnsuresHrEnabled;

    public Company $company;

    public ?int $editingDepartmentId = null;

    public string $deptName = '';

    public string $deptCode = '';

    public bool $deptActive = true;

    public ?int $editingPositionId = null;

    public string $posTitle = '';

    public string $posCode = '';

    public ?int $posDepartmentId = null;

    public bool $posActive = true;

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
    }

    #[Computed]
    public function departments()
    {
        return Department::query()->withCount('positions')->orderBy('name')->get();
    }

    #[Computed]
    public function positions()
    {
        return Position::query()->with('department')->orderBy('title')->get();
    }

    public function openDepartment(?int $id = null): void
    {
        if ($id) {
            $d = Department::findOrFail($id);
            $this->editingDepartmentId = $d->id;
            $this->deptName = $d->name;
            $this->deptCode = (string) ($d->code ?? '');
            $this->deptActive = $d->is_active;
        } else {
            $this->editingDepartmentId = null;
            $this->deptName = '';
            $this->deptCode = '';
            $this->deptActive = true;
        }
        Flux::modal('hr-department-form')->show();
    }

    public function saveDepartment(SaveDepartment $save): void
    {
        $this->validate([
            'deptName' => ['required', 'string', 'max:255'],
            'deptCode' => ['nullable', 'string', 'max:32'],
            'deptActive' => ['boolean'],
        ]);

        $dept = $this->editingDepartmentId
            ? Department::findOrFail($this->editingDepartmentId)
            : null;

        $save->handle([
            'name' => $this->deptName,
            'code' => $this->deptCode,
            'is_active' => $this->deptActive,
        ], $dept);

        Flux::modal('hr-department-form')->close();
        unset($this->departments);
    }

    public function openPosition(?int $id = null): void
    {
        if ($id) {
            $p = Position::findOrFail($id);
            $this->editingPositionId = $p->id;
            $this->posTitle = $p->title;
            $this->posCode = (string) ($p->code ?? '');
            $this->posDepartmentId = $p->department_id;
            $this->posActive = $p->is_active;
        } else {
            $this->editingPositionId = null;
            $this->posTitle = '';
            $this->posCode = '';
            $this->posDepartmentId = null;
            $this->posActive = true;
        }
        Flux::modal('hr-position-form')->show();
    }

    public function savePosition(SavePosition $save): void
    {
        $this->validate([
            'posTitle' => ['required', 'string', 'max:255'],
            'posCode' => ['nullable', 'string', 'max:32'],
            'posDepartmentId' => ['nullable', 'integer'],
            'posActive' => ['boolean'],
        ]);

        $pos = $this->editingPositionId
            ? Position::findOrFail($this->editingPositionId)
            : null;

        $save->handle([
            'title' => $this->posTitle,
            'code' => $this->posCode,
            'department_id' => $this->posDepartmentId,
            'is_active' => $this->posActive,
        ], $pos);

        Flux::modal('hr-position-form')->close();
        unset($this->positions, $this->departments);
    }
}; ?>

<section class="w-full space-y-8">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Departments & positions') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Organize the company structure.') }}</flux:text>
        </div>
        <div class="flex gap-2">
            <flux:button wire:click="openDepartment" icon="plus">{{ __('Department') }}</flux:button>
            <flux:button wire:click="openPosition" icon="plus" variant="primary">{{ __('Position') }}</flux:button>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="space-y-3">
            <flux:heading size="sm">{{ __('Departments') }}</flux:heading>
            @forelse ($this->departments as $department)
                <button type="button" wire:click="openDepartment({{ $department->id }})" class="flex w-full items-center justify-between rounded-lg border border-border px-4 py-3 text-left hover:bg-zinc-50 dark:hover:bg-zinc-900">
                    <div>
                        <div class="font-medium">{{ $department->name }}</div>
                        <flux:text class="text-sm">{{ $department->code }} · {{ trans_choice(':count position|:count positions', $department->positions_count, ['count' => $department->positions_count]) }}</flux:text>
                    </div>
                    @unless ($department->is_active)
                        <flux:badge color="zinc">{{ __('Inactive') }}</flux:badge>
                    @endunless
                </button>
            @empty
                <flux:text>{{ __('No departments yet.') }}</flux:text>
            @endforelse
        </div>

        <div class="space-y-3">
            <flux:heading size="sm">{{ __('Positions') }}</flux:heading>
            @forelse ($this->positions as $position)
                <button type="button" wire:click="openPosition({{ $position->id }})" class="flex w-full items-center justify-between rounded-lg border border-border px-4 py-3 text-left hover:bg-zinc-50 dark:hover:bg-zinc-900">
                    <div>
                        <div class="font-medium">{{ $position->title }}</div>
                        <flux:text class="text-sm">{{ $position->department?->name ?? __('No department') }}</flux:text>
                    </div>
                    @unless ($position->is_active)
                        <flux:badge color="zinc">{{ __('Inactive') }}</flux:badge>
                    @endunless
                </button>
            @empty
                <flux:text>{{ __('No positions yet.') }}</flux:text>
            @endforelse
        </div>
    </div>

    <flux:modal name="hr-department-form" class="max-w-md">
        <form wire:submit="saveDepartment" class="space-y-4">
            <flux:heading size="lg">{{ $editingDepartmentId ? __('Edit department') : __('New department') }}</flux:heading>
            <flux:input wire:model="deptName" :label="__('Name')" required />
            <flux:input wire:model="deptCode" :label="__('Code')" />
            <flux:switch wire:model="deptActive" :label="__('Active')" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-department-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="hr-position-form" class="max-w-md">
        <form wire:submit="savePosition" class="space-y-4">
            <flux:heading size="lg">{{ $editingPositionId ? __('Edit position') : __('New position') }}</flux:heading>
            <flux:input wire:model="posTitle" :label="__('Title')" required />
            <flux:input wire:model="posCode" :label="__('Code')" />
            <flux:select wire:model="posDepartmentId" :label="__('Department')">
                <flux:select.option value="">{{ __('None') }}</flux:select.option>
                @foreach ($this->departments as $department)
                    <flux:select.option value="{{ $department->id }}">{{ $department->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:switch wire:model="posActive" :label="__('Active')" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-position-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
