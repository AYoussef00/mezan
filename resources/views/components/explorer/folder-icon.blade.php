@props(['shared' => false])

<svg {{ $attributes->class('explorer-folder-icon') }} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
    <path d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8l-2-2Z" />
    @if ($shared)
        <path d="M15 13.2a1.9 1.9 0 1 0 0-3.8 1.9 1.9 0 0 0 0 3.8Zm0 .9c-1.4 0-3.9.7-3.9 2.1v.9h7.8v-.9c0-1.4-2.5-2.1-3.9-2.1Z" fill="var(--explorer-panel, #fff)" />
    @endif
</svg>
