@props(['folder', 'company'])

{{-- A folder in the explorer pane. Needs children_count and attachments_count. --}}
@php
    $modified = $folder->updated_at?->timezone($company->timezone ?: 'UTC');
    $contents = trans_choice(':count subfolder|:count subfolders', $folder->children_count, ['count' => $folder->children_count])
        .' · '.trans_choice(':count file|:count files', $folder->attachments_count, ['count' => $folder->attachments_count]);
@endphp

<a href="{{ route('documents.show', ['company' => $company->slug, 'folder' => $folder->id]) }}"
    {{ $attributes->class('explorer-item') }}
    role="option" aria-selected="false" draggable="false"
    title="{{ $folder->name }} — {{ $contents }}"
    wire:key="folder-{{ $folder->id }}"
    data-explorer-item
    data-key="folder-{{ $folder->id }}"
    data-id="{{ $folder->id }}"
    data-kind="folder"
    data-opens="folder"
    data-name="{{ $folder->name }}"
    data-type="{{ __('File folder') }}"
    data-modified="{{ $modified?->getTimestamp() ?? 0 }}"
    data-size="0">
    <span class="explorer-item__main">
        <x-explorer.folder-icon class="explorer-item__icon" />
        <span class="explorer-item__text">
            <span class="explorer-item__name" dir="auto">{{ $folder->name }}</span>
            @if (! empty($folder->viewer_member_ids))
                <span class="explorer-item__note"><flux:icon.user-group variant="micro" class="inline size-3" /> {{ __('Shared') }}</span>
            @endif
        </span>
    </span>
    <span class="explorer-item__cell explorer-col-modified"><bdi dir="ltr">{{ $modified?->format('Y-m-d H:i') }}</bdi></span>
    <span class="explorer-item__cell explorer-col-type">{{ __('File folder') }}</span>
    <span class="explorer-item__cell explorer-col-size"></span>
</a>
