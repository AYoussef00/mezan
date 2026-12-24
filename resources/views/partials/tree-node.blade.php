{{--
    One node of a coded tree (chart of accounts, cost centers) and its children.
    Expects: $node (id, code, name, group, inactive, frozen, children), $selectedId,
    $select (the Livewire method a click calls with the node id), $openIds (ids
    whose branch starts expanded) and $keyPrefix (changes when the whole tree
    must re-open, e.g. while searching).
--}}
@php($hasChildren = $node['children'] !== [])
@php($isSelected = $selectedId === $node['id'])
<li wire:key="{{ $keyPrefix }}-{{ $node['id'] }}" x-data="{ open: @js(isset($openIds[$node['id']])) }" data-test="tree-node">
    <div
        class="flex items-center gap-1 rounded-md px-1 py-0.5"
        x-bind:class="activeId === {{ $node['id'] }} ? 'bg-accent/10 ring-1 ring-accent/40' : 'hover:bg-muted'"
    >
        @if ($hasChildren)
            <button type="button" x-on:click="open = ! open" class="flex size-5 shrink-0 items-center justify-center text-muted-foreground hover:text-foreground" x-bind:aria-expanded="open" aria-label="{{ __('Expand or collapse') }}">
                <flux:icon.plus-circle x-show="! open" variant="micro" />
                <flux:icon.minus-circle x-show="open" x-cloak variant="micro" />
            </button>
        @else
            <span class="size-5 shrink-0" aria-hidden="true"></span>
        @endif

        <button
            type="button"
            x-on:click="activeId = {{ $node['id'] }}"
            wire:click="{{ $select }}({{ $node['id'] }})"
            @if ($hasChildren) x-on:dblclick="open = ! open" @endif
            class="flex min-w-0 flex-1 items-center gap-2 py-0.5 text-start text-sm"
            data-test="tree-node-select"
        >
            <flux:icon :name="$node['group'] ? 'folder' : 'document-text'" variant="micro" @class(['shrink-0', 'text-amber-500' => $node['group'], 'text-muted-foreground' => ! $node['group']]) />
            <span class="shrink-0 font-mono text-xs text-muted-foreground">{{ $node['code'] }}</span>
            <span
                @class(['truncate', 'font-semibold' => $node['group'], 'text-muted-foreground line-through' => $node['inactive']])
                @unless ($node['group']) x-bind:class="activeId === {{ $node['id'] }} && 'font-semibold'" @endunless
            >{{ $node['name'] }}</span>
            @if ($node['frozen'])
                <flux:icon.lock-closed variant="micro" class="shrink-0 text-rose-500" title="{{ __('Frozen') }}" />
            @endif
        </button>
    </div>

    @if ($hasChildren)
        <ul x-show="open" @unless (isset($openIds[$node['id']])) x-cloak @endunless class="ms-3 border-s border-border ps-2">
            @foreach ($node['children'] as $child)
                @include('partials.tree-node', ['node' => $child])
            @endforeach
        </ul>
    @endif
</li>
