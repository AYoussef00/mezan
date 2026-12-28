@props(['folder', 'company', 'manage' => false])

{{-- A listed folder. Needs createdBy, children_count and attachments_count loaded. --}}
@php
    $modified = $folder->updated_at?->timezone($company->timezone ?: 'UTC');
    $contents = trans_choice(':count subfolder|:count subfolders', $folder->children_count, ['count' => $folder->children_count])
        .' · '.trans_choice(':count file|:count files', $folder->attachments_count, ['count' => $folder->attachments_count]);
@endphp

<li {{ $attributes->class('explorer-item explorer-item--folder') }}
    wire:key="folder-{{ $folder->id }}"
    data-explorer-item
    data-key="folder-{{ $folder->id }}"
    data-id="{{ $folder->id }}"
    data-kind="folder"
    data-group="folder"
    data-opens="folder"
    data-manage="{{ $manage ? '1' : '0' }}"
    data-name="{{ $folder->name }}"
    data-modified="{{ $modified?->getTimestamp() ?? 0 }}"
    data-size="0">
    <a href="{{ route('documents.show', ['company' => $company->slug, 'folder' => $folder->id]) }}"
        class="explorer-item__link" draggable="false" title="{{ $folder->name }} — {{ $contents }}">
        <x-explorer.folder-icon :shared="! empty($folder->viewer_member_ids)" class="explorer-item__icon" />
        <span class="explorer-item__name" dir="auto">{{ $folder->name }}</span>
        @if (! empty($folder->viewer_member_ids))
            <span class="sr-only">{{ __('Shared') }}</span>
        @endif
    </a>
    <span class="explorer-item__cell explorer-col-owner" dir="auto">{{ $folder->created_by_user_id === auth()->id() ? __('me') : ($folder->createdBy?->name ?? '—') }}</span>
    <span class="explorer-item__cell explorer-col-modified">{{ $modified?->translatedFormat('j M Y') }}</span>
    <span class="explorer-item__cell explorer-col-size">—</span>
    <button type="button" class="explorer-icon-btn explorer-item__more" x-on:click.stop="openMenuFrom($el)" aria-haspopup="menu" aria-label="{{ __('More actions') }}: {{ $folder->name }}">
        <flux:icon.ellipsis-vertical variant="mini" class="size-5" />
    </button>
</li>
