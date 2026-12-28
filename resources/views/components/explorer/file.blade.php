@props(['file', 'company', 'manage' => false])

{{--
    A listed file (needs uploadedBy loaded). Images open in the built-in viewer,
    PDFs in a new tab (the app forbids framing them), the rest download.
--}}
@php
    $download = route('attachments.download', ['company' => $company->slug, 'attachment' => $file->id]);
    $inline = $file->isInlineViewable();
    $isImage = $file->isImage();
    $href = $download.($inline ? '?inline=1' : '');
    $modified = $file->updated_at?->timezone($company->timezone ?: 'UTC');
    // From the stored blob, whose extension survives a rename.
    $group = match (strtolower(pathinfo((string) $file->path, PATHINFO_EXTENSION))) {
        'pdf' => 'pdf',
        'doc', 'docx', 'odt', 'txt' => 'document',
        'xls', 'xlsx', 'ods', 'csv' => 'spreadsheet',
        'ppt', 'pptx' => 'presentation',
        'png', 'jpg', 'jpeg', 'webp', 'gif' => 'image',
        default => 'other',
    };
@endphp

<li {{ $attributes->class('explorer-item explorer-item--file') }}
    wire:key="file-{{ $file->id }}"
    data-explorer-item
    data-key="file-{{ $file->id }}"
    data-id="{{ $file->id }}"
    data-kind="file"
    data-group="{{ $group }}"
    data-opens="{{ $isImage ? 'preview' : ($inline ? 'tab' : 'download') }}"
    data-manage="{{ $manage ? '1' : '0' }}"
    data-download="{{ $download }}"
    data-name="{{ $file->original_filename }}"
    data-modified="{{ $modified?->getTimestamp() ?? 0 }}"
    data-size="{{ (int) $file->size_bytes }}">
    <a href="{{ $href }}" class="explorer-item__link" draggable="false"
        title="{{ $file->original_filename }}{{ $file->description ? ' — '.$file->description : '' }}">
        <x-explorer.file-icon :group="$group" class="explorer-item__icon" />
        <span class="explorer-item__name" dir="auto">{{ $file->original_filename }}</span>
    </a>
    <span class="explorer-item__thumb" aria-hidden="true">
        @if ($isImage)
            <img src="{{ $href }}" alt="" loading="lazy" decoding="async" draggable="false" />
        @else
            <x-explorer.file-icon :group="$group" class="size-14" />
        @endif
    </span>
    <span class="explorer-item__cell explorer-col-owner" dir="auto">{{ $file->uploaded_by_id === auth()->id() ? __('me') : ($file->uploadedBy?->name ?? '—') }}</span>
    <span class="explorer-item__cell explorer-col-modified">{{ $modified?->translatedFormat('j M Y') }}</span>
    <span class="explorer-item__cell explorer-col-size"><bdi dir="ltr">{{ $file->humanSize() }}</bdi></span>
    <button type="button" class="explorer-icon-btn explorer-item__more" x-on:click.stop="openMenuFrom($el)" aria-haspopup="menu" aria-label="{{ __('More actions') }}: {{ $file->original_filename }}">
        <flux:icon.ellipsis-vertical variant="mini" class="size-5" />
    </button>
</li>
