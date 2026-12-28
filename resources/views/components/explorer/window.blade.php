@props([
    'company',
    'title',
    'tree' => [],
    'current' => null,
    'crumbs' => [],
    'canManage' => false,
    'createAction' => null,
    'folderCount' => 0,
    'fileCount' => 0,
    'emptyText' => '',
    'uploadErrors' => [],
])

{{--
    Cloud-drive style browser for the document repository. Behaviour lives in
    resources/js/file-explorer.js, styling in resources/css/explorer.css.

    Slots: `folders` and `files` hold <x-explorer.folder> / <x-explorer.file>
    items; `actions` adds controls beside the view switch.

    The host uses App\Concerns\ManagesDocumentFolders. On a folder page
    ($current set), `canManage` also enables uploading into it, which needs
    $newFiles, uploadFiles() (returning true once saved), openFileModal() and
    removeFile(). `createAction` is the method that opens the new-folder dialog.
--}}
@php
    $rootUrl = route('documents.index', ['company' => $company->slug]);
    $canUpload = $canManage && $current !== null;
    $confirmFolder = __('Delete this folder and everything inside it? This cannot be undone.');
    $sorts = ['name' => __('Name'), 'modified' => __('Last modified'), 'size' => __('Size')];
    $types = [
        'folder' => __('Folders'),
        'pdf' => __('PDFs'),
        'document' => __('Text documents'),
        'spreadsheet' => __('Spreadsheets'),
        'presentation' => __('Presentations'),
        'image' => __('Images'),
    ];
    $periods = ['1' => __('Today'), '7' => __('Last 7 days'), '30' => __('Last 30 days')];
@endphp

<div class="explorer" data-view="grid" data-test="file-explorer"
    x-data="fileExplorer(@js(['canUpload' => $canUpload, 'confirmFile' => __('Remove this document?'), 'confirmFolder' => $confirmFolder]))"
    x-bind:data-view="view">

    <aside class="explorer-side">
        <x-explorer.new-menu :create-action="$createAction" :can-upload="$canUpload" />

        <nav class="explorer-side__tree" aria-label="{{ __('Folder tree') }}">
            <div class="explorer-tree__row" @if ($current === null) data-current @endif>
                <a href="{{ $rootUrl }}" wire:navigate class="explorer-tree__link ps-3">
                    <flux:icon.archive-box variant="mini" class="size-5 shrink-0" />
                    <span class="truncate">{{ __('Documents') }}</span>
                </a>
            </div>
            <x-explorer.tree :nodes="$tree" :company="$company" :current="$current"
                :expanded="[...array_column($crumbs, 'id'), $current]" />
        </nav>
    </aside>

    <div class="explorer-main">
        <label class="explorer-search">
            <flux:icon.magnifying-glass variant="mini" class="size-5 shrink-0" />
            <input type="search" x-model="search" placeholder="{{ __('Search this folder') }}" aria-label="{{ __('Search this folder') }}" data-test="explorer-search" />
        </label>

        <div class="explorer-panel"
            x-on:dragover="onDragOver($event)"
            x-on:dragleave="onDragLeave($event)"
            x-on:drop="onDrop($event)">

            {{-- Path, with the current folder's own menu on its name --}}
            <div class="explorer-heading">
                <nav class="explorer-path" aria-label="{{ __('Breadcrumb') }}">
                    @if ($current !== null)
                        <a href="{{ $rootUrl }}" wire:navigate class="explorer-crumb">{{ __('Documents') }}</a>
                        @foreach ($crumbs as $crumb)
                            <flux:icon.chevron-right variant="mini" class="size-5 shrink-0 text-muted-foreground rtl:rotate-180" />
                            @if ($crumb['visible'])
                                <a href="{{ route('documents.show', ['company' => $company->slug, 'folder' => $crumb['id']]) }}" wire:navigate class="explorer-crumb" dir="auto">{{ $crumb['name'] }}</a>
                            @else
                                <span class="explorer-crumb">{{ $crumb['name'] }}</span>
                            @endif
                        @endforeach
                        <flux:icon.chevron-right variant="mini" class="size-5 shrink-0 text-muted-foreground rtl:rotate-180" />
                    @endif

                    @if ($canUpload)
                        <flux:dropdown align="start">
                            <button type="button" class="explorer-crumb" data-test="folder-actions-menu">
                                <h1 class="truncate" dir="auto">{{ $title }}</h1>
                                <flux:icon.chevron-down variant="micro" class="size-4 shrink-0" />
                            </button>
                            <flux:menu>
                                <flux:menu.item icon="pencil" wire:click="openRenameModal" data-test="rename-folder-button">{{ __('Rename') }}</flux:menu.item>
                                <flux:menu.item icon="user-plus" wire:click="openShareModal" data-test="share-folder-button">{{ __('Share') }}</flux:menu.item>
                                <flux:menu.separator />
                                <flux:menu.item icon="trash" variant="danger" wire:click="deleteFolder" wire:confirm="{{ $confirmFolder }}" data-test="delete-folder-button">{{ __('Delete folder') }}</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    @else
                        <h1 class="explorer-crumb truncate" dir="auto">{{ $title }}</h1>
                    @endif
                </nav>

                <div class="flex shrink-0 items-center gap-2">
                    {{ $actions ?? '' }}
                    <div class="explorer-switch">
                        <button type="button" x-on:click="setView('list')" x-bind:aria-pressed="view === 'list'" title="{{ __('List view') }}" aria-label="{{ __('List view') }}" data-test="view-list">
                            <flux:icon.bars-3 variant="mini" class="size-5" />
                        </button>
                        <button type="button" x-on:click="setView('grid')" x-bind:aria-pressed="view === 'grid'" title="{{ __('Grid view') }}" aria-label="{{ __('Grid view') }}" data-test="view-grid">
                            <flux:icon.squares-2x2 variant="mini" class="size-5" />
                        </button>
                    </div>
                </div>
            </div>

            {{-- Filter chips, replaced by actions while something is selected --}}
            <div class="explorer-bar">
                <div class="explorer-chips" x-show="! selected">
                    <x-explorer.new-menu class="lg:hidden" :create-action="$createAction" :can-upload="$canUpload" />
                    @if ($current !== null)
                        <flux:dropdown align="start">
                            <button type="button" class="explorer-chip" x-bind:data-active="type !== ''">
                                <span x-text="@js((object) $types)[type] ?? @js(__('Type'))">{{ __('Type') }}</span>
                                <flux:icon.chevron-down variant="micro" class="size-4" />
                            </button>
                            <flux:menu>
                                @foreach ($types as $value => $label)
                                    <flux:menu.item x-on:click="type = type === '{{ $value }}' ? '' : '{{ $value }}'">{{ $label }}</flux:menu.item>
                                @endforeach
                            </flux:menu>
                        </flux:dropdown>
                    @endif
                    <flux:dropdown align="start">
                        <button type="button" class="explorer-chip" x-bind:data-active="modified !== ''">
                            <span x-text="@js((object) $periods)[modified] ?? @js(__('Modified'))">{{ __('Modified') }}</span>
                            <flux:icon.chevron-down variant="micro" class="size-4" />
                        </button>
                        <flux:menu>
                            @foreach ($periods as $value => $label)
                                <flux:menu.item x-on:click="modified = modified === '{{ $value }}' ? '' : '{{ $value }}'">{{ $label }}</flux:menu.item>
                            @endforeach
                        </flux:menu>
                    </flux:dropdown>
                    <button type="button" class="explorer-link" x-show="type || modified" x-cloak x-on:click="clearFilters()">{{ __('Clear filters') }}</button>

                    <flux:dropdown align="end" class="explorer-sort ms-auto">
                        <button type="button" class="explorer-link" aria-label="{{ __('Sort') }}">
                            <span x-text="@js($sorts)[by] + ' ' + sortMark(by)">{{ __('Name') }}</span>
                        </button>
                        <flux:menu>
                            @foreach ($sorts as $value => $label)
                                <flux:menu.item x-on:click="sortBy('{{ $value }}')">{{ $label }} <span class="ms-auto ps-4" x-text="sortMark('{{ $value }}')"></span></flux:menu.item>
                            @endforeach
                        </flux:menu>
                    </flux:dropdown>
                </div>

                <div class="explorer-selection" x-show="selected" x-cloak>
                    <button type="button" class="explorer-icon-btn" x-on:click="select(null)" title="{{ __('Clear selection') }}" aria-label="{{ __('Clear selection') }}">
                        <flux:icon.x-mark variant="mini" class="size-5" />
                    </button>
                    <span class="min-w-0 truncate" role="status"><bdi x-text="selected?.name"></bdi></span>
                    <span class="explorer-selection__actions">
                        <button type="button" class="explorer-icon-btn" x-show="selected?.kind === 'folder' && selected?.manage" x-on:click="share()" title="{{ __('Share') }}" aria-label="{{ __('Share') }}">
                            <flux:icon.user-plus variant="mini" class="size-5" />
                        </button>
                        <button type="button" class="explorer-icon-btn" x-show="selected?.kind === 'file'" x-on:click="download()" title="{{ __('Download') }}" aria-label="{{ __('Download') }}">
                            <flux:icon.arrow-down-tray variant="mini" class="size-5" />
                        </button>
                        <button type="button" class="explorer-icon-btn" x-show="selected?.manage" x-on:click="rename()" title="{{ __('Rename') }}" aria-label="{{ __('Rename') }}">
                            <flux:icon.pencil variant="mini" class="size-5" />
                        </button>
                        <button type="button" class="explorer-icon-btn" x-show="selected?.manage" x-on:click="remove()" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}">
                            <flux:icon.trash variant="mini" class="size-5" />
                        </button>
                    </span>
                </div>
            </div>

            <div class="explorer-scroll" data-test="folder-files"
                x-on:click="onClick($event)"
                x-on:dblclick="onDoubleClick($event)"
                x-on:contextmenu="openMenu($event)"
                x-on:keydown="onKey($event)"
                x-on:focusin="onFocus($event)"
                x-on:scroll="closeMenu()">
                @if ($folderCount + $fileCount > 0)
                    <div class="explorer-columns" x-show="! noMatches">
                        <button type="button" x-on:click="sortBy('name')">{{ __('Name') }} <span x-text="sortMark('name')"></span></button>
                        <span class="explorer-col-owner">{{ __('Owner') }}</span>
                        <button type="button" class="explorer-col-modified" x-on:click="sortBy('modified')">{{ __('Last modified') }} <span x-text="sortMark('modified')"></span></button>
                        <button type="button" class="explorer-col-size" x-on:click="sortBy('size')">{{ __('Size') }} <span x-text="sortMark('size')"></span></button>
                        <span></span>
                    </div>
                @endif

                <h2 class="explorer-section" x-show="shownFolders > 0" x-cloak>{{ __('Folders') }}</h2>
                <ul class="explorer-items explorer-items--folders" aria-label="{{ __('Folders') }}">{{ $folders ?? '' }}</ul>

                <h2 class="explorer-section" x-show="shownFiles > 0" x-cloak>{{ __('Files') }}</h2>
                <ul class="explorer-items explorer-items--files" aria-label="{{ __('Files') }}">{{ $files ?? '' }}</ul>

                @if ($folderCount + $fileCount === 0)
                    <div class="explorer-empty">
                        <span class="explorer-empty__art"><flux:icon.cloud-arrow-up class="size-16" /></span>
                        <p class="text-lg text-foreground">{{ $emptyText }}</p>
                        @if ($canUpload)
                            <p>{{ __('Drag files here or use the New button.') }}</p>
                            <p class="text-xs">{{ __('PDF, images, Office or text files up to 10 MB each.') }}</p>
                        @endif
                    </div>
                @endif

                <div class="explorer-empty" x-show="noMatches" x-cloak>
                    <p>{{ __('Nothing here matches your search.') }}</p>
                    <button type="button" class="explorer-link" x-on:click.stop="clearFilters()">{{ __('Clear filters') }}</button>
                </div>
            </div>

            <div class="explorer-drop" x-show="dragging" x-cloak>
                <span>{{ __('Drop files to upload them to :folder', ['folder' => $title]) }}</span>
            </div>
        </div>
    </div>

    @if ($canUpload)
        <input type="file" multiple class="hidden" x-ref="picker" aria-label="{{ __('Add documents') }}"
            accept=".pdf,image/*,.doc,.docx,.xls,.xlsx,.csv,.txt,.ppt,.pptx,.odt,.ods"
            x-on:change="upload($event.target.files); $event.target.value = ''" data-test="document-input" />

        {{-- Upload progress --}}
        <section class="explorer-transfer" x-show="transfer.state" x-cloak role="status" data-test="upload-panel">
            <header>
                <span x-show="transfer.state === 'uploading'">{{ __('Uploading…') }} <bdi dir="ltr" x-text="transfer.progress + '%'"></bdi></span>
                <span x-show="transfer.state === 'done'">{{ __('Documents uploaded.') }}</span>
                <span x-show="transfer.state === 'rejected' || transfer.state === 'failed'">{{ __('Upload failed') }}</span>
                <button type="button" class="explorer-icon-btn" x-show="transfer.state !== 'uploading'" x-on:click="transfer.state = ''" aria-label="{{ __('Close') }}">
                    <flux:icon.x-mark variant="mini" class="size-5" />
                </button>
            </header>
            <div class="explorer-transfer__bar" x-show="transfer.state === 'uploading'"><span x-bind:style="{ width: transfer.progress + '%' }"></span></div>
            <ul>
                <template x-for="(name, index) in transfer.files" x-bind:key="index">
                    <li>
                        <bdi class="truncate" x-text="name"></bdi>
                        <flux:icon.check-circle variant="mini" class="size-5 shrink-0 text-green-600" x-show="transfer.state === 'done'" />
                    </li>
                </template>
            </ul>
            <div class="explorer-transfer__errors" x-show="transfer.state === 'rejected'">
                @foreach (\Illuminate\Support\Arr::flatten($uploadErrors) as $message)
                    <p dir="auto">{{ $message }}</p>
                @endforeach
            </div>
            <p class="explorer-transfer__errors" x-show="transfer.state === 'failed'">{{ __('Upload failed. Check the file size and type, then try again.') }}</p>
        </section>
    @endif

    {{-- Item menu: the ⋮ button and right-click --}}
    <div class="explorer-menu" x-ref="menu" x-show="menu.open" x-cloak data-escape-guard role="menu"
        x-bind:style="{ left: menu.x + 'px', top: menu.y + 'px' }"
        x-on:click="closeMenu()"
        x-on:contextmenu.prevent
        x-on:click.outside="closeMenu()"
        x-on:keydown.escape.window="closeMenu()"
        x-on:resize.window="closeMenu()">
        <div x-show="selected">
            <button type="button" role="menuitem" x-on:click="open()"><flux:icon.arrow-top-right-on-square variant="mini" class="size-5" /> {{ __('Open item') }}</button>
            <button type="button" role="menuitem" x-show="selected?.kind === 'file'" x-on:click="download()"><flux:icon.arrow-down-tray variant="mini" class="size-5" /> {{ __('Download') }}</button>
            <div x-show="selected?.manage">
                <button type="button" role="menuitem" x-on:click="rename()"><flux:icon.pencil variant="mini" class="size-5" /> {{ __('Rename') }}</button>
                <button type="button" role="menuitem" x-show="selected?.kind === 'folder'" x-on:click="share()"><flux:icon.user-plus variant="mini" class="size-5" /> {{ __('Share') }}</button>
                <hr />
                <button type="button" role="menuitem" x-on:click="remove()"><flux:icon.trash variant="mini" class="size-5" /> {{ __('Delete') }}</button>
            </div>
        </div>
        <div x-show="! selected">
            @if ($createAction)
                <button type="button" role="menuitem" wire:click="{{ $createAction }}"><flux:icon.folder-plus variant="mini" class="size-5" /> {{ __('New folder') }}</button>
            @endif
            @if ($canUpload)
                <button type="button" role="menuitem" x-on:click="$refs.picker.click()"><flux:icon.arrow-up-tray variant="mini" class="size-5" /> {{ __('File upload') }}</button>
            @endif
            <button type="button" role="menuitem" wire:click="$refresh"><flux:icon.arrow-path variant="mini" class="size-5" /> {{ __('Refresh') }}</button>
        </div>
    </div>

    {{-- Image viewer --}}
    <dialog class="explorer-viewer" x-ref="viewer" wire:ignore.self x-on:close="viewing = null" x-on:click.self="$el.close()" aria-label="{{ __('Preview') }}">
        <header>
            <button type="button" class="explorer-icon-btn" x-on:click="$refs.viewer.close()" aria-label="{{ __('Close') }}"><flux:icon.x-mark class="size-6" /></button>
            <bdi class="truncate" x-text="viewing?.name"></bdi>
            <button type="button" class="explorer-icon-btn ms-auto" x-on:click="download(viewing)" title="{{ __('Download') }}" aria-label="{{ __('Download') }}"><flux:icon.arrow-down-tray class="size-6" /></button>
        </header>
        <template x-if="viewing">
            <img x-bind:src="viewing.href" x-bind:alt="viewing.name" />
        </template>
    </dialog>
</div>
