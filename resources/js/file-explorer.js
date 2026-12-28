/**
 * Cloud-drive style browser for the document repository: click selects,
 * double-click opens, every item has a "more" menu (also on right-click), and
 * files dropped on the page upload straight away with a progress panel.
 * Markup lives in <x-explorer.window> and friends.
 *
 * Items are server-rendered <li>s carrying data-* attributes. Sorting, filters
 * and selection are written onto those elements by apply(), which runs again
 * after every Livewire morph because the morph restores the server's markup.
 */

const STORAGE_KEY = 'mezan:explorer';
const SORTS = ['name', 'modified', 'size'];
const VIEWS = ['grid', 'list'];
const DAY = 86400;

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

/** Order two items; folders always come before files. */
export function compareItems(a, b, { by = 'name', dir = 'asc' } = {}) {
    if (a.kind !== b.kind) {
        return a.kind === 'folder' ? -1 : 1;
    }

    const result = (by === 'name' ? 0 : a[by] - b[by]) || collator.compare(a.name, b.name);

    return dir === 'desc' ? -result : result;
}

/**
 * Whether an item passes the search text and filter chips. `modified` is a
 * number of days back; 1 means since midnight. Times are unix seconds.
 */
export function passesFilters(item, { search = '', type = '', modified = '' } = {}, now = new Date()) {
    if (!item.name.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase())) {
        return false;
    }

    if (type && item.group !== type) {
        return false;
    }

    if (modified) {
        const midnight = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime() / 1000;

        return item.modified >= midnight - (Number(modified) - 1) * DAY;
    }

    return true;
}

/**
 * The index an arrow/Home/End key moves to, or null when the key doesn't move.
 * `boxes` holds each item's { x, y }, so rows of different widths work.
 */
export function nextIndex(key, boxes, index, rtl = false) {
    const last = boxes.length - 1;
    const vertical = key === 'ArrowDown' || key === 'ArrowUp';
    const step = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1 }[key];

    if (last < 0 || (!vertical && !step && key !== 'Home' && key !== 'End')) {
        return null;
    }

    if (key === 'End') {
        return last;
    }

    if (key === 'Home' || index < 0) {
        return 0;
    }

    if (step) {
        return Math.max(0, Math.min(last, index + step));
    }

    const from = boxes[index];
    const sign = key === 'ArrowDown' ? 1 : -1;
    let best = index;
    let bestScore = Infinity;

    boxes.forEach((box, i) => {
        const rows = (box.y - from.y) * sign;
        // Nearest row first, then the nearest column within it.
        const score = Math.round(rows) * 10000 + Math.abs(box.x - from.x);
        if (rows > 4 && score < bestScore) {
            best = i;
            bestScore = score;
        }
    });

    return best;
}

function readPreferences() {
    let saved = {};
    try {
        saved = JSON.parse(window.localStorage.getItem(STORAGE_KEY)) ?? {};
    } catch (e) {
        /* storage unavailable or unreadable: use the defaults */
    }

    return {
        view: VIEWS.includes(saved.view) ? saved.view : 'grid',
        by: SORTS.includes(saved.by) ? saved.by : 'name',
        dir: saved.dir === 'desc' ? 'desc' : 'asc',
    };
}

const linkOf = (el) => el.querySelector('a');

function describe(el) {
    const data = el.dataset;

    return {
        key: data.key,
        id: Number(data.id),
        kind: data.kind,
        group: data.group,
        name: data.name,
        modified: Number(data.modified),
        size: Number(data.size),
        opens: data.opens,
        manage: data.manage === '1',
        href: linkOf(el).getAttribute('href'),
        download: data.download ?? '',
    };
}

export function fileExplorer({ canUpload = false, confirmFile = '', confirmFolder = '' } = {}) {
    // Batches dropped while another is still uploading.
    const waiting = [];

    return {
        ...readPreferences(),
        search: '',
        type: '',
        modified: '',
        selected: null,
        shownFolders: 0,
        shownFiles: 0,
        noMatches: false,
        menu: { open: false, x: 0, y: 0 },
        viewing: null,
        dragging: false,
        // state: '' | uploading | done | rejected (by validation) | failed (in transit)
        transfer: { state: '', progress: 0, files: [] },

        init() {
            this.apply();
            ['search', 'type', 'modified'].forEach((name) => this.$watch(name, () => this.apply()));
            this.unhook = window.Livewire.hook('morphed', ({ component }) => {
                if (component.id === this.$wire.$id) {
                    this.apply();
                }
            });
        },

        destroy() {
            this.unhook?.();
        },

        isRtl() {
            return getComputedStyle(this.$root).direction === 'rtl';
        },

        elements() {
            return [...this.$root.querySelectorAll('[data-explorer-item]')];
        },

        apply() {
            const items = this.elements().map((el) => ({ el, data: describe(el) }));
            items.sort((a, b) => compareItems(a.data, b.data, { by: this.by, dir: this.dir }));

            const shown = { folder: 0, file: 0 };
            let selected = null;

            items.forEach(({ el, data }, index) => {
                const visible = passesFilters(data, this);
                const isSelected = visible && data.key === this.selected?.key;

                el.style.order = index;
                el.hidden = !visible;
                el.toggleAttribute('data-selected', isSelected);

                shown[data.kind] += visible ? 1 : 0;
                selected = isSelected ? data : selected;
            });

            this.selected = selected;
            this.shownFolders = shown.folder;
            this.shownFiles = shown.file;
            this.noMatches = items.length > 0 && shown.folder + shown.file === 0;
        },

        clearFilters() {
            this.search = '';
            this.type = '';
            this.modified = '';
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

            // Touch opens on a single tap; its actions are behind the "more" button.
            if (el && event.pointerType === 'touch') {
                this.open();
            }
        },

        onDoubleClick(event) {
            if (this.itemFrom(event) && !event.target.closest('button') && event.pointerType !== 'touch') {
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
            } else if (item.opens === 'preview') {
                this.viewing = item;
                this.$refs.viewer.showModal();
            } else if (item.opens === 'tab') {
                window.open(item.href, '_blank', 'noopener');
            } else {
                window.location.assign(item.href);
            }
        },

        download(item = this.selected) {
            if (item?.download) {
                window.location.assign(item.download);
            }
        },

        rename() {
            const item = this.selected;
            if (item?.manage) {
                item.kind === 'folder' ? this.$wire.openRenameModal(item.id) : this.$wire.openFileModal(item.id);
            }
        },

        share() {
            const item = this.selected;
            if (item?.manage && item.kind === 'folder') {
                this.$wire.openShareModal(item.id);
            }
        },

        remove() {
            const item = this.selected;
            if (!item?.manage || !window.confirm(item.kind === 'folder' ? confirmFolder : confirmFile)) {
                return;
            }

            item.kind === 'folder' ? this.$wire.deleteListedFolder(item.id) : this.$wire.removeFile(item.id);
        },

        onKey(event) {
            // Keys on an item's "more" button belong to the button.
            if (event.ctrlKey || event.metaKey || event.altKey || event.target.closest('button')) {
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

            const items = this.elements()
                .filter((el) => !el.hidden)
                .sort((a, b) => Number(a.style.order) - Number(b.style.order));
            const boxes = items.map((el) => {
                const box = el.getBoundingClientRect();

                return { x: box.left + box.width / 2, y: box.top };
            });
            const index = items.findIndex((el) => el.dataset.key === this.selected?.key);
            const target = nextIndex(event.key, boxes, index, this.isRtl());

            if (target !== null) {
                event.preventDefault();
                linkOf(items[target]).focus();
            }
        },

        // --- item menu -------------------------------------------------------------

        openMenu(event) {
            event.preventDefault();
            this.select(this.itemFrom(event));
            this.showMenuAt(event.clientX, event.clientY);
        },

        openMenuFrom(button) {
            const box = button.getBoundingClientRect();
            this.select(button.closest('[data-explorer-item]'));
            this.showMenuAt(this.isRtl() ? box.right : box.left, box.bottom + 4);
        },

        showMenuAt(x, y) {
            this.menu = { open: true, x, y };

            // Shown a tick later; keep it inside the window once it has a size.
            const place = () => {
                const box = this.$refs.menu.getBoundingClientRect();
                if (box.width === 0) {
                    return this.menu.open && requestAnimationFrame(place);
                }

                const left = this.isRtl() ? x - box.width : x;
                this.menu.x = Math.max(8, Math.min(left, window.innerWidth - box.width - 8));
                this.menu.y = Math.max(8, Math.min(y, window.innerHeight - box.height - 8));
            };
            this.$nextTick(place);
        },

        closeMenu() {
            this.menu.open = false;
        },

        // --- upload ----------------------------------------------------------------

        onDragOver(event) {
            if (![...(event.dataTransfer?.types ?? [])].includes('Files')) {
                return;
            }

            // Always handled: otherwise the browser would open the dropped file.
            event.preventDefault();
            this.dragging = canUpload;
            if (!canUpload) {
                event.dataTransfer.dropEffect = 'none';
            }
        },

        onDragLeave(event) {
            if (!event.currentTarget.contains(event.relatedTarget)) {
                this.dragging = false;
            }
        },

        onDrop(event) {
            event.preventDefault();
            this.dragging = false;
            this.upload(event.dataTransfer.files);
        },

        upload(fileList) {
            const files = [...fileList];
            if (!canUpload || files.length === 0) {
                return;
            }

            waiting.push(files);
            if (this.transfer.state !== 'uploading') {
                this.sendNext();
            }
        },

        sendNext() {
            const files = waiting.shift();
            this.transfer = { state: 'uploading', progress: 0, files: files.map((file) => file.name) };

            const settle = (state) => {
                this.transfer.state = state;
                if (waiting.length > 0) {
                    this.sendNext();
                }
            };

            // append = false: a rejected batch must not block the next one.
            this.$wire.uploadMultiple(
                'newFiles',
                files,
                () => this.$wire.uploadFiles().then(
                    (saved) => settle(saved === true ? 'done' : 'rejected'),
                    () => settle('failed'),
                ),
                () => settle('failed'),
                (event) => {
                    this.transfer.progress = event.detail.progress;
                },
                () => settle(''),
                false,
            );
        },
    };
}
