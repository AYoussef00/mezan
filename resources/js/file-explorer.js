/**
 * Desktop-style file explorer for the document repository: click selects,
 * double-click opens, right-click shows a menu, files dropped on the pane
 * upload straight away. Markup lives in <x-explorer.window> and friends.
 *
 * Items are server-rendered links carrying data-* attributes. Sorting, search
 * and selection are written onto those elements by apply(), which runs again
 * after every Livewire morph because the morph restores the server's markup.
 */

const STORAGE_KEY = 'mezan:explorer';
const SORTS = ['name', 'modified', 'type', 'size'];
const VIEWS = ['icons', 'details'];

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

/** Order two items; folders always come before files. */
export function compareItems(a, b, { by = 'name', dir = 'asc' } = {}) {
    if (a.kind !== b.kind) {
        return a.kind === 'folder' ? -1 : 1;
    }

    let result = 0;
    if (by === 'modified' || by === 'size') {
        result = a[by] - b[by];
    } else if (by === 'type') {
        result = collator.compare(a.type, b.type);
    }

    if (result === 0) {
        result = collator.compare(a.name, b.name);
    }

    return dir === 'desc' ? -result : result;
}

/** Whether a name contains the search text, ignoring case and outer spaces. */
export function matchesSearch(name, search) {
    return name.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase());
}

/** The index an arrow/Home/End key moves to, or null when the key doesn't move. */
export function nextIndex(key, { index, count, columns = 1, rtl = false }) {
    if (count === 0) {
        return null;
    }

    const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
    const backward = rtl ? 'ArrowRight' : 'ArrowLeft';
    let target;

    if (key === 'Home') {
        target = 0;
    } else if (key === 'End') {
        target = count - 1;
    } else if (key === forward) {
        target = index + 1;
    } else if (key === backward) {
        target = index - 1;
    } else if (key === 'ArrowDown') {
        target = index + columns;
    } else if (key === 'ArrowUp') {
        target = index - columns;
    } else {
        return null;
    }

    if (index < 0) {
        return key === 'End' ? count - 1 : 0;
    }

    return target < 0 || target >= count ? index : target;
}

function readPreferences() {
    try {
        const saved = JSON.parse(window.localStorage.getItem(STORAGE_KEY)) ?? {};

        return {
            view: VIEWS.includes(saved.view) ? saved.view : 'icons',
            by: SORTS.includes(saved.by) ? saved.by : 'name',
            dir: saved.dir === 'desc' ? 'desc' : 'asc',
        };
    } catch (e) {
        return { view: 'icons', by: 'name', dir: 'asc' };
    }
}

function describe(el) {
    const data = el.dataset;

    return {
        key: data.key,
        id: Number(data.id),
        kind: data.kind,
        name: data.name,
        type: data.type,
        modified: Number(data.modified),
        size: Number(data.size),
        sizeLabel: data.sizeLabel ?? '',
        opens: data.opens,
        href: el.getAttribute('href'),
        download: data.download ?? '',
    };
}

export function fileExplorer({ canManage = false, confirmDelete = '' } = {}) {
    return {
        ...readPreferences(),
        search: '',
        selected: null,
        noMatches: false,
        menu: { open: false, x: 0, y: 0 },
        dragging: false,
        uploading: false,
        progress: 0,
        uploadFailed: false,
        pressedSelected: false,

        init() {
            this.apply();
            this.$watch('search', () => this.apply());
            this.unhook = window.Livewire.hook('morphed', ({ component }) => {
                if (component.id === this.$wire.$id) {
                    this.apply();
                }
            });
        },

        destroy() {
            this.unhook?.();
        },

        elements() {
            return [...this.$root.querySelectorAll('[data-explorer-item]')];
        },

        /** Items as displayed: filtered and in sort order. */
        shown() {
            return this.elements()
                .filter((el) => !el.hidden)
                .sort((a, b) => Number(a.style.order) - Number(b.style.order));
        },

        apply() {
            const items = this.elements().map((el) => ({ el, data: describe(el) }));
            items.sort((a, b) => compareItems(a.data, b.data, { by: this.by, dir: this.dir }));

            let shown = 0;
            let selected = null;

            items.forEach(({ el, data }, index) => {
                const visible = matchesSearch(data.name, this.search);
                const isSelected = visible && data.key === this.selected?.key;

                el.style.order = index;
                el.hidden = !visible;
                el.setAttribute('aria-selected', String(isSelected));

                shown += visible ? 1 : 0;
                selected = isSelected ? data : selected;
            });

            this.selected = selected;
            this.noMatches = items.length > 0 && shown === 0;
        },

        remember() {
            try {
                window.localStorage.setItem(
                    STORAGE_KEY,
                    JSON.stringify({ view: this.view, by: this.by, dir: this.dir }),
                );
            } catch (e) {
                /* storage unavailable: the choice lasts for this page only */
            }
        },

        setView(view) {
            this.view = view;
            this.remember();
        },

        sortBy(by) {
            this.dir = this.by === by && this.dir === 'asc' ? 'desc' : 'asc';
            this.by = by;
            this.remember();
            this.apply();
        },

        sortMark(by) {
            if (this.by !== by) {
                return '';
            }

            return this.dir === 'asc' ? '↑' : '↓';
        },

        // --- selection and opening ---------------------------------------------

        itemFrom(event) {
            return event.target.closest?.('[data-explorer-item]') ?? null;
        },

        select(el) {
            this.selected = el ? describe(el) : null;
            this.apply();
        },

        /** Runs before focus moves, so a tap can tell "already selected" apart. */
        onPointerDown(event) {
            const el = this.itemFrom(event);
            this.pressedSelected = el !== null && el.dataset.key === this.selected?.key;
        },

        onFocus(event) {
            const el = this.itemFrom(event);
            if (el && el.dataset.key !== this.selected?.key) {
                this.select(el);
            }
        },

        onClick(event) {
            const el = this.itemFrom(event);

            // Ctrl/Cmd/Shift-click keeps the browser's "open in new tab/window".
            if (el && (event.ctrlKey || event.metaKey || event.shiftKey)) {
                return;
            }

            if (el) {
                event.preventDefault();
            }
            this.select(el);

            // Touch has no double-click: a second tap on a selected item opens it.
            if (el && event.pointerType === 'touch' && this.pressedSelected) {
                this.open();
            }
        },

        onDoubleClick(event) {
            if (this.itemFrom(event) && event.pointerType !== 'touch') {
                event.preventDefault();
                this.open();
            }
        },

        open() {
            const item = this.selected;
            if (!item) {
                return;
            }

            if (item.opens === 'folder') {
                window.Livewire.navigate(item.href);
            } else if (item.opens === 'tab') {
                window.open(item.href, '_blank', 'noopener');
            } else {
                window.location.assign(item.href);
            }
        },

        download() {
            if (this.selected?.download) {
                window.location.assign(this.selected.download);
            }
        },

        rename() {
            if (canManage && this.selected?.kind === 'file') {
                this.$wire.openFileModal(this.selected.id);
            }
        },

        remove() {
            if (canManage && this.selected?.kind === 'file' && window.confirm(confirmDelete)) {
                this.$wire.removeFile(this.selected.id);
            }
        },

        onKey(event) {
            if (event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }

            const actions = {
                Enter: () => this.open(),
                F2: () => this.rename(),
                Delete: () => this.remove(),
                Escape: () => this.select(null),
            };

            if (actions[event.key]) {
                if (this.selected) {
                    event.preventDefault();
                    actions[event.key]();
                }

                return;
            }

            const items = this.shown();
            const target = nextIndex(event.key, {
                index: items.findIndex((el) => el.dataset.key === this.selected?.key),
                count: items.length,
                columns: items.filter((el) => el.offsetTop === items[0].offsetTop).length,
                rtl: getComputedStyle(this.$root).direction === 'rtl',
            });

            if (target !== null) {
                event.preventDefault();
                items[target].focus();
            }
        },

        // --- context menu --------------------------------------------------------

        openMenu(event) {
            event.preventDefault();
            this.select(this.itemFrom(event));
            this.menu = { open: true, x: event.clientX, y: event.clientY };

            this.$nextTick(() => {
                const box = this.$refs.menu.getBoundingClientRect();
                const rtl = getComputedStyle(this.$root).direction === 'rtl';
                const x = rtl ? event.clientX - box.width : event.clientX;

                this.menu.x = Math.max(8, Math.min(x, window.innerWidth - box.width - 8));
                this.menu.y = Math.max(8, Math.min(event.clientY, window.innerHeight - box.height - 8));
            });
        },

        closeMenu() {
            this.menu.open = false;
        },

        // --- upload ----------------------------------------------------------------

        hasFiles(event) {
            return canManage && [...(event.dataTransfer?.types ?? [])].includes('Files');
        },

        onDragOver(event) {
            if (this.hasFiles(event)) {
                event.preventDefault();
                this.dragging = true;
            }
        },

        onDragLeave(event) {
            if (!event.currentTarget.contains(event.relatedTarget)) {
                this.dragging = false;
            }
        },

        onDrop(event) {
            if (this.hasFiles(event)) {
                event.preventDefault();
                this.dragging = false;
                this.upload(event.dataTransfer.files);
            }
        },

        upload(fileList) {
            const files = [...fileList];
            if (!canManage || this.uploading || files.length === 0) {
                return;
            }

            this.uploading = true;
            this.uploadFailed = false;
            this.progress = 0;

            const done = () => {
                this.uploading = false;
            };

            // append = false: a rejected batch must not block the next one.
            this.$wire.uploadMultiple(
                'newFiles',
                files,
                () => this.$wire.uploadFiles().finally(done),
                () => {
                    done();
                    this.uploadFailed = true;
                },
                (event) => {
                    this.progress = event.detail.progress;
                },
                done,
                false,
            );
        },
    };
}
