@props(['createAction' => null, 'canUpload' => false])

{{-- The "+ New" button. Rendered in the side panel and, on small screens, above the list. --}}
<flux:dropdown align="start" {{ $attributes }}>
    <button type="button" class="explorer-new" data-test="new-button">
        <flux:icon.plus class="size-6" /> {{ __('New') }}
    </button>
    <flux:menu class="min-w-56">
        @if ($createAction)
            <flux:menu.item icon="folder-plus" wire:click="{{ $createAction }}" data-test="new-folder-button">{{ __('New folder') }}</flux:menu.item>
            <flux:menu.separator />
        @endif
        @if ($canUpload)
            <flux:menu.item icon="arrow-up-tray" x-on:click="$refs.picker.click()" data-test="document-upload">{{ __('File upload') }}</flux:menu.item>
        @else
            <flux:menu.item icon="arrow-up-tray" disabled>{{ __('File upload') }}</flux:menu.item>
            <p class="px-2 pb-1 text-xs text-muted-foreground">{{ __('Open a folder first to upload files.') }}</p>
        @endif
    </flux:menu>
</flux:dropdown>
