@props(['extension'])

@php
    $color = match ($extension) {
        'pdf' => '#D93025',
        'doc', 'docx', 'odt' => '#2B579A',
        'xls', 'xlsx', 'ods', 'csv' => '#1E7145',
        'ppt', 'pptx' => '#C8431F',
        'png', 'jpg', 'jpeg', 'webp', 'gif' => '#7B4FC9',
        default => '#6B7280',
    };
@endphp

<svg {{ $attributes }} viewBox="0 0 48 48" fill="none" aria-hidden="true">
    <path d="M10 6a3 3 0 0 1 3-3h16l10 10v29a3 3 0 0 1-3 3H13a3 3 0 0 1-3-3V6Z" fill="#fff" stroke="#B8BCC4" stroke-width="1.5" />
    <path d="M29 3v7a3 3 0 0 0 3 3h7L29 3Z" fill="#E3E6EB" stroke="#B8BCC4" stroke-width="1.5" stroke-linejoin="round" />
    <path d="M16 18h16M16 22h11" stroke="#CDD1D8" stroke-width="1.5" stroke-linecap="round" />
    <rect x="5" y="27" width="32" height="13" rx="2" fill="{{ $color }}" />
    <text x="21" y="37" text-anchor="middle" direction="ltr" font-family="Segoe UI, Arial, sans-serif" font-size="9.5" font-weight="700" fill="#fff">{{ strtoupper($extension) }}</text>
</svg>
