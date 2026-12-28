<?php

use App\Actions\Documents\SaveDocumentFolder;
use App\Models\Company;
use App\Models\DocumentFolder;
use App\Models\Membership;
use App\Support\Documents\FolderTree;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documents')] class extends Component {
    public Company $company;

    public bool $showFolderModal = false;

    public string $folderName = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    protected function membership(): ?Membership
    {
        return Auth::user()?->companyMembership($this->company);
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
            ->withCount(['children', 'attachments'])
            ->orderBy('name')
            ->get()
            ->filter(fn (DocumentFolder $folder) => $folder->isVisibleTo($membership))
            ->values();
    }

    /**
     * @return array<int, array{id: int, name: string, children: array<int, mixed>}>
     */
    #[Computed]
    public function tree(): array
    {
        $membership = $this->membership();

        return $membership === null ? [] : FolderTree::visibleTo($membership);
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
        unset($this->folders);

        Flux::toast(variant: 'success', text: __('Folder created.'));
    }
}; ?>

<section class="w-full">
    <x-explorer.window :company="$company" :title="__('Documents')" :subtitle="__('Your company document repository.')"
        :tree="$this->tree" :count="$this->folders->count()"
        :empty-text="__('No folders yet. Create one to start uploading documents.')">
        <x-slot:create>
            <button type="button" class="explorer-btn" wire:click="openFolderModal" data-test="new-folder-button">
                <flux:icon.folder-plus variant="mini" class="size-4" /> {{ __('New folder') }}
            </button>
        </x-slot:create>

        <x-slot:manage>
            <a href="{{ route('documents.attached-index', ['company' => $company->slug]) }}" wire:navigate class="explorer-btn" data-test="attachment-index-link">
                <flux:icon.paper-clip variant="mini" class="size-4" /> {{ __('Attachment index') }}
            </a>
        </x-slot:manage>

        <x-slot:background>
            <button type="button" role="menuitem" wire:click="openFolderModal">
                <flux:icon.folder-plus variant="mini" class="size-4" /> {{ __('New folder') }}
            </button>
        </x-slot:background>

        @foreach ($this->folders as $folder)
            <x-explorer.folder :folder="$folder" :company="$company" data-test="folder-card" />
        @endforeach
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
</section>
