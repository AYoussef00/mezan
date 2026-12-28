@props(['group'])

@php
    $color = match ($group) {
        'pdf' => '#EA4335',
        'document' => '#4285F4',
        'spreadsheet' => '#0F9D58',
        'presentation' => '#F4A300',
        'image' => '#A142F4',
        default => '#5F6368',
    };
@endphp

<svg {{ $attributes }} viewBox="0 0 24 24" fill="none" aria-hidden="true">
    <rect x="2" y="2" width="20" height="20" rx="3" fill="{{ $color }}" />
    @switch($group)
        @case('pdf')
            <text x="12" y="15.2" text-anchor="middle" direction="ltr" font-family="Arial, sans-serif" font-size="8" font-weight="700" fill="#fff">PDF</text>
            @break
        @case('spreadsheet')
            <path d="M6 7h12v10H6V7Zm0 3.3h12M6 13.7h12M12 7v10" stroke="#fff" stroke-width="1.6" />
            @break
        @case('presentation')
            <path d="M6 8h12v8H6z" stroke="#fff" stroke-width="1.8" />
            @break
        @case('image')
            <path d="m5.5 17 4-5.2 2.8 3.5 2-2.5 4.2 4.2h-13Z" fill="#fff" />
            <circle cx="15.5" cy="8.5" r="1.5" fill="#fff" />
            @break
        @default
            <path d="M6.5 8h11M6.5 12h11M6.5 16h7" stroke="#fff" stroke-width="1.8" />
    @endswitch
</svg>
