@props([
    'nodes',
    'company',
    'current' => null,
    'expanded' => [],
])

{{-- Navigation-pane folder tree, from App\Support\Documents\FolderTree. Recursive. --}}
<ul class="explorer-tree">
    @foreach ($nodes as $node)
        @php
            $hasChildren = $node['children'] !== [];
            $isOpen = in_array($node['id'], $expanded, true);
        @endphp
        <li wire:key="tree-{{ $node['id'] }}" x-data="{ expanded: @js($isOpen) }">
            <div class="explorer-tree__row" @if ($node['id'] === $current) data-current @endif>
                @if ($hasChildren)
                    <button type="button" class="explorer-tree__toggle" x-on:click="expanded = ! expanded" x-bind:aria-expanded="expanded" aria-label="{{ __('Expand or collapse') }}">
                        <flux:icon.chevron-right variant="micro" class="size-3.5 rtl:rotate-180" />
                    </button>
                @else
                    <span class="explorer-tree__toggle"></span>
                @endif
                <a href="{{ route('documents.show', ['company' => $company->slug, 'folder' => $node['id']]) }}" wire:navigate
                    class="explorer-tree__link" title="{{ $node['name'] }}" @if ($node['id'] === $current) aria-current="page" @endif>
                    <x-explorer.folder-icon class="size-4 shrink-0" />
                    <span class="truncate" dir="auto">{{ $node['name'] }}</span>
                </a>
            </div>
            @if ($hasChildren)
                <div x-show="expanded" @if (! $isOpen) x-cloak @endif>
                    <x-explorer.tree :nodes="$node['children']" :company="$company" :current="$current" :expanded="$expanded" />
                </div>
            @endif
        </li>
    @endforeach
</ul>
