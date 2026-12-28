@props([
    'company',
    'title',
    'subtitle' => null,
    'shared' => false,
    'tree' => [],
    'current' => null,
    'crumbs' => [],
    'canManage' => false,
    'count' => 0,
    'emptyText' => '',
])

{{--
    Desktop-style explorer window for the document repository. Behaviour lives in
    resources/js/file-explorer.js, styling under "File explorer" in app.css.

    The slot holds <x-explorer.folder> / <x-explorer.file> items. Named slots:
    `create` (first toolbar buttons), `manage` (folder menu at the toolbar's end),
    `background` (menu entries for a right-click on empty space) and `notice`.

    `canManage` enables uploading, renaming and deleting files: the host then
    needs $newFiles, uploadFiles(), openFileModal() and removeFile().
--}}
@php
    $rootUrl = route('documents.index', ['company' => $company->slug]);
    $parent = $crumbs === [] ? null : $crumbs[array_key_last($crumbs)];
    $upUrl = $parent !== null && $parent['visible']
        ? route('documents.show', ['company' => $company->slug, 'folder' => $parent['id']])
        : $rootUrl;
    $columns = ['name' => __('Name'), 'modified' => __('Date modified'), 'type' => __('Type'), 'size' => __('Size')];
@endphp

<div class="explorer" data-view="icons" data-test="file-explorer"
    x-data="fileExplorer(@js(['canManage' => $canManage, 'confirmDelete' => __('Remove this document?')]))"
    x-bind:data-view="view">

    {{-- Title bar --}}
    <header class="explorer-title">
        <x-explorer.folder-icon class="size-5 shrink-0" />
        <h1 class="truncate" dir="auto">{{ $title }}</h1>
        @if ($shared)
            <flux:badge size="sm" color="zinc">{{ __('Shared') }}</flux:badge>
        @endif
        @if ($subtitle)
            <span class="hidden truncate text-xs text-muted-foreground sm:block">{{ $subtitle }}</span>
        @endif
    </header>

    {{-- Navigation, address bar and search --}}
    <div class="explorer-nav">
        <div class="flex shrink-0 items-center">
            <button type="button" class="explorer-btn" x-on:click="window.history.back()" title="{{ __('Back') }}" aria-label="{{ __('Back') }}">
                <flux:icon.arrow-left variant="mini" class="size-4 rtl:rotate-180" />
            </button>
            <button type="button" class="explorer-btn" x-on:click="window.history.forward()" title="{{ __('Forward') }}" aria-label="{{ __('Forward') }}">
                <flux:icon.arrow-right variant="mini" class="size-4 rtl:rotate-180" />
            </button>
            @if ($current !== null)
                <a href="{{ $upUrl }}" wire:navigate class="explorer-btn" title="{{ __('Up one level') }}" aria-label="{{ __('Up one level') }}" data-test="explorer-up">
                    <flux:icon.arrow-up variant="mini" class="size-4" />
                </a>
            @else
                <button type="button" class="explorer-btn" disabled aria-label="{{ __('Up one level') }}">
                    <flux:icon.arrow-up variant="mini" class="size-4" />
                </button>
            @endif
            <button type="button" class="explorer-btn" wire:click="$refresh" title="{{ __('Refresh') }}" aria-label="{{ __('Refresh') }}">
                <flux:icon.arrow-path variant="mini" class="size-4" wire:loading.class="animate-spin" wire:target="$refresh" />
            </button>
        </div>

        <nav class="explorer-address" aria-label="{{ __('Breadcrumb') }}">
            <x-explorer.folder-icon class="size-4 shrink-0" />
            <a href="{{ $rootUrl }}" wire:navigate class="explorer-crumb" @if ($current === null) aria-current="page" @endif>{{ __('Documents') }}</a>
            @foreach ($crumbs as $crumb)
                <flux:icon.chevron-right variant="micro" class="size-3.5 shrink-0 rtl:rotate-180" />
                @if ($crumb['visible'])
                    <a href="{{ route('documents.show', ['company' => $company->slug, 'folder' => $crumb['id']]) }}" wire:navigate class="explorer-crumb" dir="auto">{{ $crumb['name'] }}</a>
                @else
                    <span class="explorer-crumb">{{ $crumb['name'] }}</span>
                @endif
            @endforeach
            @if ($current !== null)
                <flux:icon.chevron-right variant="micro" class="size-3.5 shrink-0 rtl:rotate-180" />
                <span class="explorer-crumb font-medium" aria-current="page" dir="auto">{{ $title }}</span>
            @endif
        </nav>

        <label class="explorer-search">
            <flux:icon.magnifying-glass variant="micro" class="size-4 shrink-0 text-muted-foreground" />
            <input type="search" x-model="search" placeholder="{{ __('Search this folder') }}" aria-label="{{ __('Search this folder') }}" data-test="explorer-search" />
        </label>
    </div>

    {{-- Command bar --}}
    <div class="explorer-commands">
        {{ $create ?? '' }}

        @if ($canManage)
            <button type="button" class="explorer-btn" x-on:click="$refs.picker.click()" x-bind:disabled="uploading" data-test="document-upload">
                <flux:icon.arrow-up-tray variant="mini" class="size-4" /> {{ __('Upload') }}
            </button>
            <input type="file" multiple class="hidden" x-ref="picker" aria-label="{{ __('Add documents') }}"
                accept=".pdf,image/*,.doc,.docx,.xls,.xlsx,.csv,.txt,.ppt,.pptx,.odt,.ods"
                x-on:change="upload($event.target.files); $event.target.value = ''" data-test="document-input" />
        @endif

        <span class="explorer-divider"></span>

        <button type="button" class="explorer-btn" x-on:click="open()" x-bind:disabled="! selected">
            <flux:icon.arrow-top-right-on-square variant="mini" class="size-4" /> {{ __('Open item') }}
        </button>
        @if ($current !== null)
            <button type="button" class="explorer-btn" x-on:click="download()" x-bind:disabled="selected?.kind !== 'file'">
                <flux:icon.arrow-down-tray variant="mini" class="size-4" /> {{ __('Download') }}
            </button>
        @endif
        @if ($canManage)
            <button type="button" class="explorer-btn" x-on:click="rename()" x-bind:disabled="selected?.kind !== 'file'" data-test="document-edit">
                <flux:icon.pencil-square variant="mini" class="size-4" /> {{ __('Rename') }}
            </button>
            <button type="button" class="explorer-btn" x-on:click="remove()" x-bind:disabled="selected?.kind !== 'file'" data-test="document-remove">
                <flux:icon.trash variant="mini" class="size-4" /> {{ __('Delete') }}
            </button>
        @endif

        <div class="ms-auto flex items-center gap-0.5">
            <flux:dropdown align="end">
                <button type="button" class="explorer-btn">
                    <flux:icon.arrows-up-down variant="mini" class="size-4" /> {{ __('Sort') }}
                </button>
                <flux:menu>
                    @foreach ($columns as $column => $label)
                        <flux:menu.item x-on:click="sortBy('{{ $column }}')">
                            {{ $label }} <span class="ms-auto ps-4" x-text="sortMark('{{ $column }}')"></span>
                        </flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
            <button type="button" class="explorer-btn" x-on:click="setView('details')" x-bind:aria-pressed="view === 'details'" title="{{ __('Details view') }}" aria-label="{{ __('Details view') }}" data-test="view-details">
                <flux:icon.list-bullet variant="mini" class="size-4" />
            </button>
            <button type="button" class="explorer-btn" x-on:click="setView('icons')" x-bind:aria-pressed="view === 'icons'" title="{{ __('Large icons') }}" aria-label="{{ __('Large icons') }}" data-test="view-icons">
                <flux:icon.squares-2x2 variant="mini" class="size-4" />
            </button>
            {{ $manage ?? '' }}
        </div>
    </div>

    {{ $notice ?? '' }}
    <p class="explorer-notice" x-show="uploadFailed" x-cloak role="alert">{{ __('Upload failed. Check the file size and type, then try again.') }}</p>

    <div class="explorer-body">
        <aside class="explorer-sidebar" aria-label="{{ __('Folder tree') }}">
            <div class="explorer-tree__row" @if ($current === null) data-current @endif>
                <a href="{{ $rootUrl }}" wire:navigate class="explorer-tree__link ps-2">
                    <flux:icon.building-office variant="mini" class="size-4 shrink-0 text-sky-600 dark:text-sky-400" />
                    <span class="truncate font-medium">{{ __('Documents') }}</span>
                </a>
            </div>
            <x-explorer.tree :nodes="$tree" :company="$company" :current="$current"
                :expanded="[...array_column($crumbs, 'id'), $current]" />
        </aside>

        <div class="explorer-pane"
            x-on:pointerdown="onPointerDown($event)"
            x-on:click="onClick($event)"
            x-on:dblclick="onDoubleClick($event)"
            x-on:contextmenu="openMenu($event)"
            x-on:scroll="closeMenu()"
            x-on:dragover="onDragOver($event)"
            x-on:dragleave="onDragLeave($event)"
            x-on:drop="onDrop($event)">

            <div class="explorer-columns">
                @foreach ($columns as $column => $label)
                    <button type="button" class="explorer-col-{{ $column }}" x-on:click.stop="sortBy('{{ $column }}')">
                        {{ $label }} <span x-text="sortMark('{{ $column }}')"></span>
                    </button>
                @endforeach
            </div>

            <div class="explorer-items" role="listbox" aria-label="{{ $title }}" tabindex="{{ $count > 0 ? -1 : 0 }}"
                x-on:keydown="onKey($event)" x-on:focusin="onFocus($event)" data-test="folder-files">
                {{ $slot }}
            </div>

            @if ($count === 0)
                <div class="explorer-empty">
                    <x-explorer.folder-icon class="size-16 opacity-50" />
                    <p>{{ $emptyText }}</p>
                    @if ($canManage)
                        <p class="text-xs">{{ __('Drag & drop files here, or click to browse') }}</p>
                        <p class="text-xs">{{ __('PDF, images, Office or text files up to 10 MB each.') }}</p>
                        <button type="button" class="explorer-btn border border-border" x-on:click="$refs.picker.click()" x-bind:disabled="uploading">
                            <flux:icon.arrow-up-tray variant="mini" class="size-4" /> {{ __('Upload') }}
                        </button>
                    @endif
                </div>
            @endif

            <p class="explorer-empty" x-show="noMatches" x-cloak>{{ __('Nothing here matches your search.') }}</p>

            <div class="explorer-drop" x-show="dragging" x-cloak>
                <flux:icon.arrow-up-tray class="size-8" />
                {{ __('Drop files here to upload') }}
            </div>
        </div>
    </div>

    {{-- Status bar --}}
    <footer class="explorer-status">
        <span>{{ trans_choice(':count item|:count items', $count, ['count' => $count]) }}</span>
        <span class="flex min-w-0 items-center gap-2" x-show="selected" x-cloak>
            <span class="explorer-divider"></span>
            <bdi class="truncate" x-text="selected?.name"></bdi>
            <bdi class="shrink-0" dir="ltr" x-text="selected?.sizeLabel"></bdi>
        </span>
        <span class="ms-auto flex items-center gap-2" x-show="uploading" x-cloak role="status">
            {{ __('Uploading…') }}
            <span class="explorer-progress"><span x-bind:style="{ width: progress + '%' }"></span></span>
        </span>
    </footer>

    {{-- Right-click menu --}}
    <div class="explorer-menu" x-ref="menu" x-show="menu.open" x-cloak data-escape-guard role="menu"
        x-bind:style="{ left: menu.x + 'px', top: menu.y + 'px' }"
        x-on:click="closeMenu()"
        x-on:contextmenu.prevent
        x-on:click.outside="closeMenu()"
        x-on:keydown.escape.window="closeMenu()"
        x-on:resize.window="closeMenu()">
        <div x-show="selected">
            <button type="button" role="menuitem" x-on:click="open()"><flux:icon.arrow-top-right-on-square variant="mini" class="size-4" /> {{ __('Open item') }}</button>
        </div>
        <div x-show="selected?.kind === 'file'">
            <button type="button" role="menuitem" x-on:click="download()"><flux:icon.arrow-down-tray variant="mini" class="size-4" /> {{ __('Download') }}</button>
            @if ($canManage)
                <hr />
                <button type="button" role="menuitem" x-on:click="rename()"><flux:icon.pencil-square variant="mini" class="size-4" /> {{ __('Rename') }}</button>
                <button type="button" role="menuitem" class="text-destructive" x-on:click="remove()"><flux:icon.trash variant="mini" class="size-4" /> {{ __('Delete') }}</button>
            @endif
        </div>
        <div x-show="! selected">
            {{ $background ?? '' }}
            @if ($canManage)
                <button type="button" role="menuitem" x-on:click="$refs.picker.click()"><flux:icon.arrow-up-tray variant="mini" class="size-4" /> {{ __('Upload') }}</button>
            @endif
            <button type="button" role="menuitem" wire:click="$refresh"><flux:icon.arrow-path variant="mini" class="size-4" /> {{ __('Refresh') }}</button>
        </div>
    </div>
</div>
