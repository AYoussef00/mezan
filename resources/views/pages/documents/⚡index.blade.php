<?php

use App\Actions\Documents\SaveDocumentFolder;
use App\Concerns\ManagesDocumentFolders;
use App\Models\Company;
use App\Models\DocumentFolder;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documents')] class extends Component {
    use ManagesDocumentFolders;

    public Company $company;

    public bool $showFolderModal = false;

    public string $folderName = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    protected function forgetFolders(): void
    {
        unset($this->folders, $this->tree);
    }

    #[Computed]
    public function folders()
    {
        $membership = $this->membership();

        if ($membership === null) {
            return collect();
        }

        return DocumentFolder::query()
            ->whereNull('parent_folder_id')
            ->with('createdBy')
            ->withCount(['children', 'attachments'])
            ->orderBy('name')
            ->get()
            ->filter(fn (DocumentFolder $folder) => $folder->isVisibleTo($membership))
            ->values();
    }

    public function openFolderModal(): void
    {
        $this->folderName = '';
        $this->showFolderModal = true;
    }

    public function createFolder(SaveDocumentFolder $action): void
    {
        $this->validate(['folderName' => ['required', 'string', 'max:255']]);

        $membership = $this->membership();
        abort_unless($membership !== null, 403);

        $action->handle(['name' => $this->folderName, 'parent_folder_id' => null], null, $membership);

        $this->showFolderModal = false;
        $this->folderName = '';
        $this->forgetFolders();

        Flux::toast(variant: 'success', text: __('Folder created.'));
    }
}; ?>

<section class="w-full">
    <x-explorer.window :company="$company" :title="__('Documents')" :tree="$this->tree" create-action="openFolderModal"
        :folder-count="$this->folders->count()" :empty-text="__('No folders yet. Create one to start uploading documents.')">
        <x-slot:actions>
            <a href="{{ route('documents.attached-index', ['company' => $company->slug]) }}" wire:navigate class="explorer-icon-btn"
                title="{{ __('Attachment index') }}" aria-label="{{ __('Attachment index') }}" data-test="attachment-index-link">
                <flux:icon.paper-clip variant="mini" class="size-5" />
            </a>
        </x-slot:actions>
        <x-slot:folders>
            @foreach ($this->folders as $folder)
                <x-explorer.folder :folder="$folder" :company="$company" :manage="$folder->isManageableBy($this->viewer)" data-test="folder-card" />
            @endforeach
        </x-slot:folders>
    </x-explorer.window>

    <flux:modal name="new-folder-modal" wire:model="showFolderModal" class="max-w-md">
        <form wire:submit="createFolder" class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('New folder') }}</flux:heading>
                <flux:text>{{ __('Folders are private to you until you share them.') }}</flux:text>
            </div>

            <flux:input wire:model="folderName" :label="__('Folder name')" required data-test="folder-name-input" />

            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showFolderModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="create-folder-submit">{{ __('Create') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-explorer.folder-dialogs :members="$this->memberOptions" />
</section>
