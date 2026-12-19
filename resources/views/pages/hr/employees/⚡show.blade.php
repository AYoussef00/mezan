<?php

use App\Hr\Actions\SaveEmployeeDocument;
use App\Hr\Concerns\EnsuresHrEnabled;
use App\Hr\Models\EmployeeDocument;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Support\EmployeeJourney;
use App\Models\Company;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Employee journey')] class extends Component {
    use EnsuresHrEnabled;
    use WithFileUploads;

    public Company $company;

    public EmployeeProfile $profile;

    public string $docTitle = '';

    public string $docCategory = '';

    public string $docNotes = '';

    public $docFile = null;

    public function mount(Company $company, EmployeeProfile $profile): void
    {
        $this->ensureHrEnabled($company);
        abort_unless($profile->company_id === $company->id, 404);

        $this->company = $company;
        $this->profile = $profile->load([
            'contact',
            'department',
            'position',
            'manager',
            'contracts',
            'documents',
            'leaveBalances.leavePolicy',
            'leaveRequests.leavePolicy',
            'attendanceRecords' => fn ($q) => $q->orderByDesc('worked_on')->limit(30),
            'custodyAssignments.custodyItem',
        ]);
    }

    #[Computed]
    public function journey(): array
    {
        return EmployeeJourney::for($this->profile->fresh([
            'position',
            'contracts',
            'documents',
            'leaveRequests.leavePolicy',
            'attendanceRecords',
            'custodyAssignments.custodyItem',
        ]));
    }

    public function uploadDocument(SaveEmployeeDocument $save): void
    {
        $this->validate([
            'docTitle' => ['required', 'string', 'max:255'],
            'docCategory' => ['nullable', 'string', 'max:64'],
            'docNotes' => ['nullable', 'string'],
            'docFile' => ['required', 'file', 'max:10240'],
        ]);

        $save->handle([
            'employee_profile_id' => $this->profile->id,
            'title' => $this->docTitle,
            'category' => $this->docCategory !== '' ? $this->docCategory : null,
            'notes' => $this->docNotes !== '' ? $this->docNotes : null,
            'file' => $this->docFile,
        ], Auth::user());

        $this->reset('docTitle', 'docCategory', 'docNotes', 'docFile');
        $this->profile->refresh()->load('documents');
        unset($this->journey);
        Flux::toast(variant: 'success', text: __('Document uploaded.'));
    }

    public function deleteDocument(int $id, SaveEmployeeDocument $save): void
    {
        $document = EmployeeDocument::query()
            ->where('employee_profile_id', $this->profile->id)
            ->whereKey($id)
            ->firstOrFail();

        $save->delete($document);
        $this->profile->refresh()->load('documents');
        unset($this->journey);
        Flux::toast(variant: 'success', text: __('Document deleted.'));
    }
}; ?>

<section class="w-full space-y-8" data-test="hr-employee-show">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:button size="sm" :href="route('hr.employees.index', $company)" icon="arrow-left" variant="ghost" class="mb-2">
                {{ __('Back to profiles') }}
            </flux:button>
            <flux:heading size="xl" level="1">{{ $profile->contact?->display_name }}</flux:heading>
            <flux:text class="text-muted-foreground">
                {{ $profile->employee_number }}
                @if ($profile->position) · {{ $profile->position->title }} @endif
                @if ($profile->department) · {{ $profile->department->name }} @endif
            </flux:text>
        </div>
        <flux:badge>{{ $profile->employment_status->label() }}</flux:badge>
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-4 rounded-lg border border-border p-5 lg:col-span-1">
            <flux:heading size="sm">{{ __('Contact details') }}</flux:heading>
            <dl class="space-y-3 text-sm">
                <div>
                    <dt class="text-muted-foreground">{{ __('Work email') }}</dt>
                    <dd class="font-medium">{{ $profile->work_email ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Personal email') }}</dt>
                    <dd class="font-medium">{{ $profile->personal_email ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Mobile phone') }}</dt>
                    <dd class="font-medium tabular-nums">{{ $profile->mobile_phone ?: ($profile->contact?->mobile ?: $profile->contact?->phone ?: '—') }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Work phone') }}</dt>
                    <dd class="font-medium tabular-nums">{{ $profile->work_phone ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('ID document') }}</dt>
                    <dd class="font-medium">
                        {{ $profile->id_document_type?->label() ?: __('ID number') }}:
                        {{ $profile->national_id ?: '—' }}
                        @if ($profile->id_expires_on)
                            <div class="text-xs text-muted-foreground">{{ __('Expires') }}: {{ \App\Support\Locales::formatDate($profile->id_expires_on, $company->jurisdiction->shortDateFormat()) }}</div>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Passport') }}</dt>
                    <dd class="font-medium">
                        {{ $profile->passport_number ?: '—' }}
                        @if ($profile->passport_expires_on)
                            <div class="text-xs text-muted-foreground">{{ __('Expires') }}: {{ \App\Support\Locales::formatDate($profile->passport_expires_on, $company->jurisdiction->shortDateFormat()) }}</div>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('IBAN') }}</dt>
                    <dd class="font-medium tabular-nums">{{ $profile->iban ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Bank name') }}</dt>
                    <dd class="font-medium">{{ $profile->bank_name ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Date of birth') }}</dt>
                    <dd class="font-medium">{{ $profile->date_of_birth ? \App\Support\Locales::formatDate($profile->date_of_birth, $company->jurisdiction->shortDateFormat()) : '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Work location') }}</dt>
                    <dd class="font-medium">{{ $profile->work_location ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Manager') }}</dt>
                    <dd class="font-medium">{{ $profile->manager?->display_name ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Emergency contact') }}</dt>
                    <dd class="font-medium">
                        {{ $profile->emergency_contact_name ?: '—' }}
                        @if ($profile->emergency_contact_phone)
                            <span class="text-muted-foreground"> · {{ $profile->emergency_contact_phone }}</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ __('Hired / ended') }}</dt>
                    <dd class="font-medium">
                        {{ $profile->hired_on ? \App\Support\Locales::formatDate($profile->hired_on, $company->jurisdiction->shortDateFormat()) : '—' }}
                        –
                        {{ $profile->terminated_on ? \App\Support\Locales::formatDate($profile->terminated_on, $company->jurisdiction->shortDateFormat()) : __('Present') }}
                    </dd>
                </div>
            </dl>
        </div>

        <div class="space-y-4 rounded-lg border border-border p-5 lg:col-span-2">
            <flux:heading size="sm">{{ __('Employee journey') }}</flux:heading>
            <flux:text class="text-sm text-muted-foreground">{{ __('Full timeline: hiring, contracts, documents, attendance, leave and custody.') }}</flux:text>

            <ol class="relative space-y-4 border-s border-border ms-3 ps-6">
                @forelse ($this->journey as $event)
                    <li class="relative" wire:key="journey-{{ $event['kind'] }}-{{ $event['at'] }}-{{ $loop->index }}">
                        <span class="absolute -start-[1.6rem] mt-1.5 size-2.5 rounded-full bg-accent"></span>
                        <div class="text-xs text-muted-foreground tabular-nums">{{ \Illuminate\Support\Str::of($event['at'])->beforeLast(':')->replace(' ', ' · ') }}</div>
                        <div class="font-medium">{{ $event['title'] }}</div>
                        @if ($event['detail'])
                            <div class="text-sm text-muted-foreground">{{ $event['detail'] }}</div>
                        @endif
                    </li>
                @empty
                    <li class="text-sm text-muted-foreground">{{ __('No journey events yet.') }}</li>
                @endforelse
            </ol>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="space-y-4 rounded-lg border border-border p-5">
            <div class="flex items-center justify-between">
                <flux:heading size="sm">{{ __('Files & documents') }}</flux:heading>
            </div>

            <form wire:submit="uploadDocument" class="space-y-3 rounded-md border border-dashed border-border p-4">
                <flux:input wire:model="docTitle" :label="__('Title')" required />
                <flux:input wire:model="docCategory" :label="__('Category')" placeholder="{{ __('ID, contract, certificate…') }}" />
                <flux:input type="file" wire:model="docFile" :label="__('File')" />
                <flux:textarea wire:model="docNotes" :label="__('Notes')" rows="2" />
                <flux:button type="submit" variant="primary" size="sm">{{ __('Upload') }}</flux:button>
            </form>

            <ul class="divide-y divide-border">
                @forelse ($profile->documents as $document)
                    <li class="flex items-center justify-between gap-3 py-3" wire:key="doc-{{ $document->id }}">
                        <div>
                            <div class="font-medium">{{ $document->title }}</div>
                            <div class="text-xs text-muted-foreground">
                                {{ $document->category ?: __('Uncategorized') }}
                                · {{ $document->original_name }}
                                · {{ number_format($document->size_bytes / 1024, 1) }} KB
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <flux:button size="sm" :href="route('hr.documents.download', [$company, $document])">{{ __('Download') }}</flux:button>
                            <flux:button size="sm" wire:click="deleteDocument({{ $document->id }})" wire:confirm="{{ __('Delete this document?') }}">{{ __('Delete') }}</flux:button>
                        </div>
                    </li>
                @empty
                    <li class="py-4 text-sm text-muted-foreground">{{ __('No documents uploaded yet.') }}</li>
                @endforelse
            </ul>
        </div>

        <div class="space-y-4 rounded-lg border border-border p-5">
            <flux:heading size="sm">{{ __('Recent attendance') }}</flux:heading>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-2 pe-3">{{ __('Date') }}</th>
                            <th class="py-2 pe-3">{{ __('Check in') }}</th>
                            <th class="py-2 pe-3">{{ __('Check out') }}</th>
                            <th class="py-2 pe-3">{{ __('Hours') }}</th>
                            <th class="py-2">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($profile->attendanceRecords as $record)
                            <tr class="border-t border-border" wire:key="att-{{ $record->id }}">
                                <td class="py-2 pe-3 tabular-nums">{{ \App\Support\Locales::formatDate($record->worked_on, $company->jurisdiction->shortDateFormat()) }}</td>
                                <td class="py-2 pe-3 tabular-nums">{{ $record->checkInLabel() }}</td>
                                <td class="py-2 pe-3 tabular-nums">{{ $record->checkOutLabel() }}</td>
                                <td class="py-2 pe-3 tabular-nums">{{ $record->worked_hours ?? '—' }}</td>
                                <td class="py-2">{{ $record->status->label() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-4 text-muted-foreground">{{ __('No attendance yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>
