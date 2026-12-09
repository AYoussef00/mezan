<?php

use App\Hr\Actions\SaveEmployeeProfile;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Hr\Models\Department;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\Position;
use App\Models\Company;
use App\Models\Contact;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('HR employees')] class extends Component {
    use EnsuresHrEnabled;
    use WithPagination;

    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public ?int $editingId = null;

    public ?int $contactId = null;

    public ?int $departmentId = null;

    public ?int $positionId = null;

    public ?int $managerContactId = null;

    public string $employeeNumber = '';

    public string $employmentStatus = 'active';

    public string $workLocation = '';

    public string $hiredOn = '';

    public string $terminatedOn = '';

    public string $notes = '';

    public string $workEmail = '';

    public string $personalEmail = '';

    public string $mobilePhone = '';

    public string $workPhone = '';

    public string $emergencyContactName = '';

    public string $emergencyContactPhone = '';

    public string $nationalId = '';

    public string $idDocumentType = '';

    public string $idExpiresOn = '';

    public string $passportNumber = '';

    public string $passportExpiresOn = '';

    public string $iban = '';

    public string $bankName = '';

    public string $dateOfBirth = '';

    public function mount(Company $company): void
    {
        $this->ensureHrEnabled($company);
        $this->company = $company;
    }

    #[Computed]
    public function profiles()
    {
        return EmployeeProfile::query()
            ->with(['contact', 'department', 'position'])
            ->when($this->search !== '', function ($q) {
                $term = '%'.$this->search.'%';
                $q->where(function ($q) use ($term) {
                    $q->where('employee_number', 'like', $term)
                        ->orWhere('work_email', 'like', $term)
                        ->orWhere('personal_email', 'like', $term)
                        ->orWhere('mobile_phone', 'like', $term)
                        ->orWhereHas('contact', fn ($c) => $c->where('display_name', 'like', $term));
                });
            })
            ->orderByDesc('id')
            ->paginate(25);
    }

    #[Computed]
    public function employeeContacts()
    {
        return Contact::query()->where('is_employee', true)->where('is_active', true)->orderBy('display_name')->get(['id', 'display_name']);
    }

    #[Computed]
    public function departments()
    {
        return Department::query()->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function positions()
    {
        return Position::query()->where('is_active', true)->orderBy('title')->get();
    }

    public function openCreate(): void
    {
        $this->resetFormFields();
        Flux::modal('hr-employee-form')->show();
    }

    public function openEdit(int $id): void
    {
        $profile = EmployeeProfile::findOrFail($id);
        $this->editingId = $profile->id;
        $this->contactId = $profile->contact_id;
        $this->departmentId = $profile->department_id;
        $this->positionId = $profile->position_id;
        $this->managerContactId = $profile->manager_contact_id;
        $this->employeeNumber = (string) ($profile->employee_number ?? '');
        $this->employmentStatus = $profile->employment_status->value;
        $this->workLocation = (string) ($profile->work_location ?? '');
        $this->hiredOn = optional($profile->hired_on)?->toDateString() ?? '';
        $this->terminatedOn = optional($profile->terminated_on)?->toDateString() ?? '';
        $this->notes = (string) ($profile->notes ?? '');
        $this->workEmail = (string) ($profile->work_email ?? '');
        $this->personalEmail = (string) ($profile->personal_email ?? '');
        $this->mobilePhone = (string) ($profile->mobile_phone ?? '');
        $this->workPhone = (string) ($profile->work_phone ?? '');
        $this->emergencyContactName = (string) ($profile->emergency_contact_name ?? '');
        $this->emergencyContactPhone = (string) ($profile->emergency_contact_phone ?? '');
        $this->nationalId = (string) ($profile->national_id ?? '');
        $this->idDocumentType = $profile->id_document_type?->value ?? '';
        $this->idExpiresOn = optional($profile->id_expires_on)?->toDateString() ?? '';
        $this->passportNumber = (string) ($profile->passport_number ?? '');
        $this->passportExpiresOn = optional($profile->passport_expires_on)?->toDateString() ?? '';
        $this->iban = (string) ($profile->iban ?? '');
        $this->bankName = (string) ($profile->bank_name ?? '');
        $this->dateOfBirth = optional($profile->date_of_birth)?->toDateString() ?? '';
        Flux::modal('hr-employee-form')->show();
    }

    public function save(SaveEmployeeProfile $save): void
    {
        $this->validate([
            'contactId' => ['required', 'integer'],
            'departmentId' => ['nullable', 'integer'],
            'positionId' => ['nullable', 'integer'],
            'managerContactId' => ['nullable', 'integer'],
            'employeeNumber' => ['nullable', 'string', 'max:64'],
            'employmentStatus' => ['required', 'string'],
            'workLocation' => ['nullable', 'string', 'max:255'],
            'hiredOn' => ['nullable', 'date'],
            'terminatedOn' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'workEmail' => ['nullable', 'email', 'max:255'],
            'personalEmail' => ['nullable', 'email', 'max:255'],
            'mobilePhone' => ['nullable', 'string', 'max:50'],
            'workPhone' => ['nullable', 'string', 'max:50'],
            'emergencyContactName' => ['nullable', 'string', 'max:255'],
            'emergencyContactPhone' => ['nullable', 'string', 'max:50'],
            'nationalId' => ['nullable', 'string', 'max:64'],
            'idDocumentType' => ['nullable', 'string'],
            'idExpiresOn' => ['nullable', 'date'],
            'passportNumber' => ['nullable', 'string', 'max:64'],
            'passportExpiresOn' => ['nullable', 'date'],
            'iban' => ['nullable', 'string', 'max:34'],
            'bankName' => ['nullable', 'string', 'max:255'],
            'dateOfBirth' => ['nullable', 'date'],
        ]);

        $profile = $this->editingId ? EmployeeProfile::findOrFail($this->editingId) : null;

        $save->handle([
            'contact_id' => $this->contactId,
            'department_id' => $this->departmentId,
            'position_id' => $this->positionId,
            'manager_contact_id' => $this->managerContactId,
            'employee_number' => $this->employeeNumber,
            'employment_status' => $this->employmentStatus,
            'work_location' => $this->workLocation,
            'hired_on' => $this->hiredOn !== '' ? $this->hiredOn : null,
            'terminated_on' => $this->terminatedOn !== '' ? $this->terminatedOn : null,
            'notes' => $this->notes !== '' ? $this->notes : null,
            'work_email' => $this->workEmail,
            'personal_email' => $this->personalEmail,
            'mobile_phone' => $this->mobilePhone,
            'work_phone' => $this->workPhone,
            'emergency_contact_name' => $this->emergencyContactName,
            'emergency_contact_phone' => $this->emergencyContactPhone,
            'national_id' => $this->nationalId,
            'id_document_type' => $this->idDocumentType !== '' ? $this->idDocumentType : null,
            'id_expires_on' => $this->idExpiresOn !== '' ? $this->idExpiresOn : null,
            'passport_number' => $this->passportNumber,
            'passport_expires_on' => $this->passportExpiresOn !== '' ? $this->passportExpiresOn : null,
            'iban' => $this->iban,
            'bank_name' => $this->bankName,
            'date_of_birth' => $this->dateOfBirth !== '' ? $this->dateOfBirth : null,
        ], $profile);

        Flux::modal('hr-employee-form')->close();
        unset($this->profiles);
    }

    private function resetFormFields(): void
    {
        $this->editingId = null;
        $this->contactId = null;
        $this->departmentId = null;
        $this->positionId = null;
        $this->managerContactId = null;
        $this->employeeNumber = '';
        $this->employmentStatus = EmploymentStatus::Active->value;
        $this->workLocation = '';
        $this->hiredOn = '';
        $this->terminatedOn = '';
        $this->notes = '';
        $this->workEmail = '';
        $this->personalEmail = '';
        $this->mobilePhone = '';
        $this->workPhone = '';
        $this->emergencyContactName = '';
        $this->emergencyContactPhone = '';
        $this->nationalId = '';
        $this->idDocumentType = '';
        $this->idExpiresOn = '';
        $this->passportNumber = '';
        $this->passportExpiresOn = '';
        $this->iban = '';
        $this->bankName = '';
        $this->dateOfBirth = '';
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Employee profiles') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Full HR file: contact details, journey, documents and attendance.') }}</flux:text>
        </div>
        <flux:button wire:click="openCreate" icon="plus" variant="primary">{{ __('Profile') }}</flux:button>
    </div>

    <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search name, number, email or phone') }}" class="max-w-md" />

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Employee') }}</th>
                    <th class="px-4 py-2">{{ __('Number') }}</th>
                    <th class="px-4 py-2">{{ __('Mobile') }}</th>
                    <th class="px-4 py-2">{{ __('Work email') }}</th>
                    <th class="px-4 py-2">{{ __('Department') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->profiles as $profile)
                    <tr class="border-t border-border hover:bg-zinc-50 dark:hover:bg-zinc-900" wire:key="hr-profile-{{ $profile->id }}">
                        <td class="px-4 py-2">
                            <a href="{{ route('hr.employees.show', [$company, $profile]) }}" class="font-medium underline-offset-2 hover:underline" wire:navigate>
                                {{ $profile->contact?->display_name }}
                            </a>
                            <div class="text-xs text-muted-foreground">{{ $profile->position?->title }}</div>
                        </td>
                        <td class="px-4 py-2 font-mono">{{ $profile->employee_number }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $profile->mobile_phone ?: '—' }}</td>
                        <td class="px-4 py-2">{{ $profile->work_email ?: '—' }}</td>
                        <td class="px-4 py-2">{{ $profile->department?->name }}</td>
                        <td class="px-4 py-2">{{ $profile->employment_status->label() }}</td>
                        <td class="px-4 py-2 text-right">
                            <flux:button size="sm" wire:click="openEdit({{ $profile->id }})">{{ __('Edit') }}</flux:button>
                            <flux:button size="sm" :href="route('hr.employees.show', [$company, $profile])" wire:navigate>{{ __('Journey') }}</flux:button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ __('No HR profiles yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->profiles->links() }}

    <flux:modal name="hr-employee-form" class="max-w-2xl">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? __('Edit profile') : __('New profile') }}</flux:heading>
            <flux:select wire:model="contactId" :label="__('Employee contact')" :disabled="$editingId !== null">
                <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                @foreach ($this->employeeContacts as $contact)
                    <flux:select.option value="{{ $contact->id }}">{{ $contact->display_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="employeeNumber" :label="__('Employee number')" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="workEmail" type="email" :label="__('Work email')" />
                <flux:input wire:model="personalEmail" type="email" :label="__('Personal email')" />
                <flux:input wire:model="mobilePhone" :label="__('Mobile phone')" />
                <flux:input wire:model="workPhone" :label="__('Work phone')" />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="departmentId" :label="__('Department')">
                    <flux:select.option value="">{{ __('None') }}</flux:select.option>
                    @foreach ($this->departments as $department)
                        <flux:select.option value="{{ $department->id }}">{{ $department->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="positionId" :label="__('Position')">
                    <flux:select.option value="">{{ __('None') }}</flux:select.option>
                    @foreach ($this->positions as $position)
                        <flux:select.option value="{{ $position->id }}">{{ $position->title }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:select wire:model="managerContactId" :label="__('Manager')">
                <flux:select.option value="">{{ __('None') }}</flux:select.option>
                @foreach ($this->employeeContacts as $contact)
                    <flux:select.option value="{{ $contact->id }}">{{ $contact->display_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="idDocumentType" :label="__('ID document type')">
                    <flux:select.option value="">{{ __('Select…') }}</flux:select.option>
                    @foreach (IdDocumentType::cases() as $type)
                        <flux:select.option value="{{ $type->value }}">{{ $type->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="nationalId" :label="__('ID number')" />
                <flux:input type="date" wire:model="idExpiresOn" :label="__('ID expires on')" />
                <flux:input type="date" wire:model="dateOfBirth" :label="__('Date of birth')" />
                <flux:input wire:model="passportNumber" :label="__('Passport number')" />
                <flux:input type="date" wire:model="passportExpiresOn" :label="__('Passport expires on')" />
                <flux:input wire:model="iban" :label="__('IBAN')" />
                <flux:input wire:model="bankName" :label="__('Bank name')" />
                <flux:input wire:model="emergencyContactName" :label="__('Emergency contact')" />
                <flux:input wire:model="emergencyContactPhone" :label="__('Emergency phone')" />
            </div>
            <flux:select wire:model="employmentStatus" :label="__('Status')">
                @foreach (EmploymentStatus::cases() as $status)
                    <flux:select.option value="{{ $status->value }}">{{ $status->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="workLocation" :label="__('Work location')" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input type="date" wire:model="hiredOn" :label="__('Hired on')" />
                <flux:input type="date" wire:model="terminatedOn" :label="__('Terminated on')" />
            </div>
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-employee-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
