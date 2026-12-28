<?php

namespace App\Concerns;

use App\Actions\Documents\DeleteDocumentFolder;
use App\Actions\Documents\SaveDocumentFolder;
use App\Models\DocumentFolder;
use App\Models\Membership;
use App\Support\Documents\FolderTree;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Rename, share and delete for the document repository pages, acting either on
 * a folder listed on the page (by id) or on the folder the page is showing.
 *
 * The host component provides `public Company $company`.
 */
trait ManagesDocumentFolders
{
    /** The listed folder an open dialog is about; null means the page's own folder. */
    #[Locked]
    public ?int $targetFolderId = null;

    public bool $showRenameModal = false;

    public string $renameName = '';

    public bool $showShareModal = false;

    /** @var array<int, int> */
    public array $shareMemberIds = [];

    /** Drop cached folder lists after a change. */
    abstract protected function forgetFolders(): void;

    protected function currentFolder(): ?DocumentFolder
    {
        return null;
    }

    protected function membership(): ?Membership
    {
        return Auth::user()?->companyMembership($this->company);
    }

    /** The signed-in member, for per-item permission checks while rendering. */
    #[Computed]
    public function viewer(): Membership
    {
        return $this->membership() ?? abort(403);
    }

    /**
     * @return array{0: DocumentFolder, 1: Membership}
     */
    protected function manageableFolder(?int $id): array
    {
        $folder = $id === null
            ? $this->currentFolder()
            : DocumentFolder::query()->where('company_id', $this->company->id)->find($id);
        abort_if($folder === null, 404);

        $membership = $this->membership();
        abort_unless($membership !== null && $folder->isManageableBy($membership), 403);

        return [$folder, $membership];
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

    /**
     * Members who can be granted view access (everyone but the creator, who
     * always has it). Empty until the share dialog is open.
     *
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function memberOptions(): array
    {
        if (! $this->showShareModal) {
            return [];
        }

        [$folder] = $this->manageableFolder($this->targetFolderId);

        return Membership::query()
            ->where('company_id', $this->company->id)
            ->where('id', '!=', $folder->created_by_member_id)
            ->with('user')
            ->get()
            ->map(fn (Membership $m) => ['id' => $m->id, 'name' => $m->user?->name ?? __('Unknown member')])
            ->sortBy('name')
            ->values()
            ->all();
    }

    public function openRenameModal(?int $id = null): void
    {
        [$folder] = $this->manageableFolder($id);

        $this->targetFolderId = $id;
        $this->renameName = $folder->name;
        $this->showRenameModal = true;
    }

    public function rename(SaveDocumentFolder $action): void
    {
        [$folder, $membership] = $this->manageableFolder($this->targetFolderId);
        $this->validate(['renameName' => ['required', 'string', 'max:255']]);

        $action->handle(['name' => $this->renameName], $folder, $membership);

        $this->showRenameModal = false;
        $this->targetFolderId = null;
        $this->forgetFolders();

        Flux::toast(variant: 'success', text: __('Folder renamed.'));
    }

    public function openShareModal(?int $id = null): void
    {
        [$folder] = $this->manageableFolder($id);

        $this->targetFolderId = $id;
        $this->shareMemberIds = array_map('intval', $folder->viewer_member_ids ?? []);
        $this->showShareModal = true;
    }

    public function saveSharing(SaveDocumentFolder $action): void
    {
        [$folder, $membership] = $this->manageableFolder($this->targetFolderId);

        $action->handle([
            'name' => $folder->name,
            'viewer_member_ids' => $this->shareMemberIds,
        ], $folder, $membership);

        $this->showShareModal = false;
        $this->targetFolderId = null;
        $this->forgetFolders();

        Flux::toast(variant: 'success', text: __('Sharing updated.'));
    }

    /** Delete a folder listed on the page, staying on the page. */
    public function deleteListedFolder(int $id, DeleteDocumentFolder $action): void
    {
        [$folder, $membership] = $this->manageableFolder($id);

        $action->handle($folder, $membership);
        $this->forgetFolders();

        Flux::toast(variant: 'success', text: __('Folder deleted.'));
    }
}
