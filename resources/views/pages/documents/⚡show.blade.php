<?php

use App\Actions\Documents\DeleteDocumentFolder;
use App\Actions\Documents\SaveDocumentFolder;
use App\Concerns\ManagesDocumentFolders;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\DocumentFolder;
use App\Models\Membership;
use App\Services\AttachmentService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Folder')] class extends Component {
    use ManagesDocumentFolders;
    use WithFileUploads;

    public Company $company;

    public DocumentFolder $folder;

    public bool $canManage = false;

    /** @var array<int, mixed> */
    public array $newFiles = [];

    public bool $showSubfolderModal = false;

    public string $subfolderName = '';

    public bool $showFileModal = false;

    public ?int $editingFileId = null;

    public string $editFileName = '';

    public string $editFileDescription = '';

    public function mount(Company $company, DocumentFolder $folder): void
    {
        $this->company = $company;
        $this->folder = $folder;

        $membership = $this->membership();
        abort_unless($membership !== null && $folder->isVisibleTo($membership), 403);

        $this->canManage = $folder->isManageableBy($membership);
    }

    protected function currentFolder(): DocumentFolder
    {
        return $this->folder;
    }

    protected function forgetFolders(): void
    {
        unset($this->subfolders, $this->tree);
    }

    protected function requireManage(): Membership
    {
        $membership = $this->membership();
        abort_unless($membership !== null && $this->folder->isManageableBy($membership), 403);

        return $membership;
    }

    /**
     * Ancestor folders from root down to (but excluding) the current folder.
     * Each entry flags whether the viewer may open it, so restricted ancestor
     * names are not leaked.
     *
     * @return array<int, array{id: int, name: string, visible: bool}>
     */
    #[Computed]
    public function breadcrumb(): array
    {
        $membership = $this->membership();
        $chain = [];
        $cursor = $this->folder->parent;

        while ($cursor !== null) {
            $visible = $membership !== null && $cursor->isVisibleTo($membership);
            array_unshift($chain, [
                'id' => $cursor->id,
                'name' => $visible ? $cursor->name : __('Restricted'),
                'visible' => $visible,
            ]);
            $cursor = $cursor->parent;
        }

        return $chain;
    }

    #[Computed]
    public function subfolders()
    {
        $membership = $this->membership();

        if ($membership === null) {
            return collect();
        }

        return $this->folder->children()
            ->with('createdBy')
            ->withCount(['children', 'attachments'])
            ->orderBy('name')
            ->get()
            ->filter(fn (DocumentFolder $child) => $child->isVisibleTo($membership))
            ->values();
    }

    #[Computed]
    public function files()
    {
        return $this->folder->attachments()->with('uploadedBy')->get();
    }

    /** Returns true once saved, so the upload panel can tell success from a validation error. */
    public function uploadFiles(AttachmentService $service): bool
    {
        $this->requireManage();

        $names = [];
        foreach ($this->newFiles as $index => $file) {
            $names["newFiles.{$index}"] = $file->getClientOriginalName();
        }

        $this->validate(
            AttachmentService::uploadRules('newFiles', AttachmentService::DOCUMENT_MAX_KILOBYTES, AttachmentService::DOCUMENT_EXTENSIONS),
            attributes: $names,
        );

        $service->upload($this->folder, $this->newFiles, Auth::id());

        $this->newFiles = [];
        unset($this->files);

        return true;
    }

    public function removeFile(int $id, AttachmentService $service): void
    {
        $this->requireManage();

        $service->remove(Attachment::findOrFail($id), $this->folder);

        unset($this->files);

        Flux::toast(variant: 'success', text: __('Document removed.'));
    }

    public function openFileModal(int $id): void
    {
        $this->requireManage();

        $file = $this->folder->attachments()->findOrFail($id);

        $this->editingFileId = $file->id;
        $this->editFileName = $file->original_filename;
        $this->editFileDescription = (string) $file->description;
        $this->showFileModal = true;
    }

    public function saveFile(AttachmentService $service): void
    {
        $this->requireManage();
        $this->validate([
            'editFileName' => ['required', 'string', 'max:255'],
            'editFileDescription' => ['nullable', 'string', 'max:500'],
        ]);

        $service->updateMeta(
            Attachment::findOrFail($this->editingFileId),
            $this->folder,
            $this->editFileName,
            $this->editFileDescription,
        );

        $this->showFileModal = false;
        $this->editingFileId = null;
        unset($this->files);

        Flux::toast(variant: 'success', text: __('Document updated.'));
    }

    public function openSubfolderModal(): void
    {
        $this->requireManage();
        $this->subfolderName = '';
        $this->showSubfolderModal = true;
    }

    public function createSubfolder(SaveDocumentFolder $action): void
    {
        $membership = $this->requireManage();
        $this->validate(['subfolderName' => ['required', 'string', 'max:255']]);

        $action->handle(['name' => $this->subfolderName, 'parent_folder_id' => $this->folder->id], null, $membership);

        $this->showSubfolderModal = false;
        $this->subfolderName = '';
        $this->forgetFolders();

        Flux::toast(variant: 'success', text: __('Folder created.'));
    }

    public function deleteFolder(DeleteDocumentFolder $action): void
    {
        $membership = $this->requireManage();
        $parentId = $this->folder->parent_folder_id;

        $action->handle($this->folder, $membership);

        Flux::toast(variant: 'success', text: __('Folder deleted.'));

        if ($parentId !== null) {
            $this->redirectRoute('documents.show', ['company' => $this->company->slug, 'folder' => $parentId], navigate: true);

            return;
        }

        $this->redirectRoute('documents.index', ['company' => $this->company->slug], navigate: true);
    }
}; ?>

<section class="w-full">
    <x-explorer.window :company="$company" :title="$folder->name" :tree="$this->tree" :current="$folder->id" :crumbs="$this->breadcrumb"
        :can-manage="$canManage" :create-action="$canManage ? 'openSubfolderModal' : null"
        :folder-count="$this->subfolders->count()" :file-count="$this->files->count()"
        :empty-text="__('No documents in this folder yet.')" :upload-errors="$errors->get('newFiles.*')">
        <x-slot:folders>
            @foreach ($this->subfolders as $child)
                <x-explorer.folder :folder="$child" :company="$company" :manage="$child->isManageableBy($this->viewer)" data-test="subfolder-card" />
            @endforeach
        </x-slot:folders>
        <x-slot:files>
            @foreach ($this->files as $file)
                <x-explorer.file :file="$file" :company="$company" :manage="$canManage" data-test="document-row" />
            @endforeach
        </x-slot:files>
    </x-explorer.window>

    {{-- New subfolder modal --}}
    <flux:modal name="subfolder-modal" wire:model="showSubfolderModal" class="max-w-md">
        <form wire:submit="createSubfolder" class="space-y-6">
            <flux:heading size="lg">{{ __('New folder') }}</flux:heading>
            <flux:input wire:model="subfolderName" :label="__('Folder name')" required data-test="subfolder-name-input" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showSubfolderModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="create-subfolder-submit">{{ __('Create') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Edit document (rename + description) modal --}}
    <flux:modal name="file-modal" wire:model="showFileModal" class="max-w-md">
        <form wire:submit="saveFile" class="space-y-6">
            <flux:heading size="lg">{{ __('Edit document') }}</flux:heading>
            <flux:input wire:model="editFileName" :label="__('File name')" required data-test="file-name-input" />
            <flux:textarea wire:model="editFileDescription" :label="__('Description')" rows="3"
                :placeholder="__('Optional note about this document…')" data-test="file-description-input" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showFileModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="file-save-submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-explorer.folder-dialogs :members="$this->memberOptions" />
</section>
