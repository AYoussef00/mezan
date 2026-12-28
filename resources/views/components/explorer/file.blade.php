@props(['file', 'company'])

{{-- A file in the explorer pane. PDFs and images open in a new tab; the rest download. --}}
@php
    $download = route('attachments.download', ['company' => $company->slug, 'attachment' => $file->id]);
    $inline = $file->isInlineViewable();
    $modified = $file->updated_at?->timezone($company->timezone ?: 'UTC');
    // From the stored blob, whose extension survives a rename.
    $extension = strtolower(pathinfo((string) $file->path, PATHINFO_EXTENSION));
    $type = $extension === '' ? __('File') : __(':type file', ['type' => strtoupper($extension)]);
@endphp

<a href="{{ $download }}{{ $inline ? '?inline=1' : '' }}"
    {{ $attributes->class('explorer-item') }}
    role="option" aria-selected="false" draggable="false"
    title="{{ $file->original_filename }}{{ $file->description ? ' — '.$file->description : '' }}"
    wire:key="file-{{ $file->id }}"
    data-explorer-item
    data-key="file-{{ $file->id }}"
    data-id="{{ $file->id }}"
    data-kind="file"
    data-opens="{{ $inline ? 'tab' : 'download' }}"
    data-download="{{ $download }}"
    data-name="{{ $file->original_filename }}"
    data-type="{{ $type }}"
    data-modified="{{ $modified?->getTimestamp() ?? 0 }}"
    data-size="{{ (int) $file->size_bytes }}"
    data-size-label="{{ $file->humanSize() }}">
    <span class="explorer-item__main">
        <x-explorer.file-icon :extension="$extension" class="explorer-item__icon" />
        <span class="explorer-item__text">
            <span class="explorer-item__name" dir="auto">{{ $file->original_filename }}</span>
            @if ($file->description)
                <span class="explorer-item__note" dir="auto">{{ $file->description }}</span>
            @endif
        </span>
    </span>
    <span class="explorer-item__cell explorer-col-modified"><bdi dir="ltr">{{ $modified?->format('Y-m-d H:i') }}</bdi></span>
    <span class="explorer-item__cell explorer-col-type">{{ $type }}</span>
    <span class="explorer-item__cell explorer-col-size"><bdi dir="ltr">{{ $file->humanSize() }}</bdi></span>
</a>
