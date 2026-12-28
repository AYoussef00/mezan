@props(['members' => []])

{{-- Rename and share dialogs for App\Concerns\ManagesDocumentFolders. --}}
<div>
    <flux:modal name="rename-modal" wire:model="showRenameModal" class="max-w-md">
        <form wire:submit="rename" class="space-y-6">
            <flux:heading size="lg">{{ __('Rename folder') }}</flux:heading>
            <flux:input wire:model="renameName" :label="__('Folder name')" required data-test="rename-input" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showRenameModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="rename-submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="share-modal" wire:model="showShareModal" class="max-w-md">
        <form wire:submit="saveSharing" class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Share folder') }}</flux:heading>
                <flux:text>{{ __('Choose who else may view this folder and its documents. Owners and admins always have access.') }}</flux:text>
            </div>

            <div class="space-y-2">
                @forelse ($members as $member)
                    <flux:checkbox wire:key="share-member-{{ $member['id'] }}" wire:model="shareMemberIds" :value="$member['id']" :label="$member['name']" data-test="share-member-checkbox" />
                @empty
                    <flux:text class="text-sm text-muted-foreground">{{ __('No other members to share with.') }}</flux:text>
                @endforelse
            </div>

            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showShareModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="share-submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
