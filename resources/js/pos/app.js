// Mezan cashier app. Offline-first: the catalog lives on the device, every
// receipt is stored and printed locally, and a queue replays sales, refunds,
// drawer movements and shift closes to the ledger whenever a network exists.

import { PosStore } from './store.js';
import { PosApi, Syncer } from './sync.js';
import { formatCents, lineTotals, parseAmountToCents, receiptTotals, refundDiscount } from './money.js';
import { receiptQr } from './zatca.js';
import { RawPrinter, drawerKick, escapeHtml as e, escposFromCanvas, printHtml, receiptCanvas, receiptHtml, slipHtml } from './printer.js';

const config = window.posConfig;
const t = config.i18n;
const dir = document.documentElement.dir || 'rtl';
const lang = document.documentElement.lang || 'ar';
const root = document.getElementById('pos-app');
const store = new PosStore(`mezan-pos-${config.company}`);
const api = new PosApi(config.base, () => store.get('token'));
const syncer = new Syncer(store, api, (sync) => {
    state.sync = sync;
    if (sync.deviceRevoked && state.boot) {
        forgetDevice();
        return;
    }
    renderBar();
});

const DENOMINATIONS = [50000, 20000, 10000, 5000, 2000, 1000, 500, 100, 50, 25];

const state = {
    boot: null,
    session: null,
    cart: [],
    query: '',
    category: null,
    modal: null,
    sync: syncer.state,
    printer: { mode: 'browser', paper: null, auto: true, drawer: true, baud: 9600 },
    lastReceiptId: null,
};

let rawPrinter = null;
let catalogIndex = { items: new Map(), barcodes: new Map(), skus: new Map() };

// ---------------------------------------------------------------- startup

async function start() {
    await store.open();
    state.printer = { ...state.printer, ...((await store.get('printer')) || {}) };
    state.session = (await store.get('session')) || null;
    state.lastReceiptId = (await store.get('last_receipt')) || null;
    registerWorker();

    const token = await store.get('token');
    if (!token) {
        return renderSetup();
    }

    state.boot = (await store.get('bootstrap')) || null;
    await refreshCatalog({ quiet: Boolean(state.boot) });
    if (!(await store.get('token'))) {
        return;
    }
    if (!state.boot) {
        return renderNotReady();
    }

    indexCatalog();
    render();
    syncer.start();
    setInterval(() => navigator.onLine && syncer.run().then(() => refreshCatalog({ quiet: true })), 5 * 60 * 1000);
    store.prune().catch(() => {});
}

function registerWorker() {
    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register(config.worker, { scope: new URL(config.base + '/').pathname }).catch(() => {});
    }
}

async function refreshCatalog({ quiet = false } = {}) {
    try {
        const boot = await api.get('bootstrap');
        await store.set('bootstrap', boot);
        state.boot = boot;
        adoptServerSession(boot.session);
        indexCatalog();
        if (state.session) {
            render();
        }
    } catch (error) {
        if (error.status === 428) {
            await forgetDevice();
        } else if (!quiet) {
            toast(error.needsLogin ? t.login_to_sync : t.setup_offline, true);
        }
    }
}

/**
 * The register was unpaired or re-paired elsewhere. Unsynced receipts stay
 * in the queue on this device until it is paired again.
 */
async function forgetDevice() {
    await store.delete('token');
    await store.delete('bootstrap');
    state.boot = null;
    toast(t.device_revoked, true);
    renderSetup();
}

/** Storage was cleared but the shift is still open on the server: continue it. */
function adoptServerSession(serverSession) {
    if (!state.session && serverSession?.status === 'open') {
        state.session = {
            id: serverSession.client_uuid,
            opened_at: serverSession.opened_at,
            float_cents: serverSession.opening_float_cents,
            moves: [],
        };
        store.set('session', state.session);
    }
}

function indexCatalog() {
    const items = new Map(state.boot.items.map((item) => [item.id, item]));
    const barcodes = new Map(state.boot.barcodes.map((barcode) => [barcode.code, barcode]));
    const skus = new Map();
    state.boot.items.forEach((item) => item.sku && skus.set(item.sku, item));
    catalogIndex = { items, barcodes, skus };
}

const rateOf = (taxCodeId) => state.boot.tax_codes.find((code) => code.id === taxCodeId)?.rate_basis_points ?? 0;
const inclusive = () => Boolean(state.boot.register.prices_include_tax);
const methodById = (id) => state.boot.payment_methods.find((method) => method.id === id);
const uuid = () => crypto.randomUUID();

// ---------------------------------------------------------------- rendering

function render() {
    if (!state.session) {
        return renderOpenSession();
    }

    root.innerHTML = `
        <header class="pos-bar" id="pos-bar"></header>
        <main class="pos-main">
            <section class="pos-catalog" aria-label="${e(t.catalog)}">
                <div class="pos-search">
                    <input id="pos-search" class="pos-input" type="search" autocomplete="off" inputmode="search"
                        placeholder="${e(t.search_placeholder)}" value="${e(state.query)}" aria-label="${e(t.search_placeholder)}">
                </div>
                <div class="pos-chips" id="pos-chips"></div>
                <div class="pos-grid" id="pos-grid"></div>
            </section>
            <aside class="pos-cart" id="pos-cart" aria-label="${e(t.cart)}"></aside>
        </main>
        <div id="pos-modal"></div>`;
    renderBar();
    renderChips();
    renderGrid();
    renderCart();
    renderModal();
    focusSearch();
}

function renderBar() {
    const bar = document.getElementById('pos-bar');
    if (!bar || !state.boot) {
        return;
    }
    const sync = state.sync;
    let pill = `<span class="pos-pill">${e(t.online)}</span>`;
    if (sync.needsLogin) {
        pill = `<button class="pos-pill pos-pill--error" data-action="login">${e(t.login_to_sync)}</button>`;
    } else if (sync.failed > 0) {
        pill = `<button class="pos-pill pos-pill--error" data-action="sync-panel">${e(t.sync_failed.replace(':count', sync.failed))}</button>`;
    } else if (!sync.online) {
        pill = `<button class="pos-pill pos-pill--offline" data-action="sync-panel">${e(t.offline.replace(':count', sync.pending))}</button>`;
    } else if (sync.pending > 0) {
        pill = `<button class="pos-pill pos-pill--offline" data-action="sync-panel">${e(t.syncing.replace(':count', sync.pending))}</button>`;
    }

    bar.innerHTML = `
        <span class="pos-bar__title">${e(state.boot.company.brand || state.boot.company.name)}</span>
        <span class="pos-bar__meta">${e(state.boot.register.name)} · ${e(state.boot.user.name)}</span>
        <span class="pos-bar__spacer"></span>
        ${pill}
        <button class="pos-iconbtn" data-action="refund">${e(t.refund)}</button>
        <button class="pos-iconbtn" data-action="cash">${e(t.cash_drawer)}</button>
        <button class="pos-iconbtn" data-action="report">${e(t.x_report)}</button>
        <button class="pos-iconbtn" data-action="close">${e(t.close_shift)}</button>
        <button class="pos-iconbtn" data-action="settings" aria-label="${e(t.settings)}">⚙</button>
        <a class="pos-iconbtn" href="${e(config.home)}" style="display:inline-grid;place-items:center;text-decoration:none">${e(t.exit)}</a>`;
}

function renderChips() {
    const chips = document.getElementById('pos-chips');
    if (!chips) {
        return;
    }
    const used = new Set(state.boot.items.map((item) => item.category_id));
    const categories = state.boot.categories.filter((category) => used.has(category.id));
    chips.innerHTML = [
        `<button class="pos-chip" data-action="category" data-id="" aria-pressed="${state.category === null}">${e(t.all_items)}</button>`,
        ...categories.map((category) => `<button class="pos-chip" data-action="category" data-id="${category.id}" aria-pressed="${state.category === category.id}">${e(category.name)}</button>`),
    ].join('');
    chips.hidden = categories.length === 0;
}

function visibleItems() {
    const query = state.query.trim().toLowerCase();

    return state.boot.items.filter((item) => {
        if (state.category !== null && item.category_id !== state.category) {
            return false;
        }

        return !query || item.name.toLowerCase().includes(query) || (item.sku || '').toLowerCase().includes(query);
    });
}

function renderGrid() {
    const grid = document.getElementById('pos-grid');
    if (!grid) {
        return;
    }
    const items = visibleItems().slice(0, 240);
    grid.innerHTML = items.length
        ? items.map((item) => {
            const stock = item.track_inventory ? Number(item.available) : null;
            const stockLine = stock === null ? '' : stock > 0
                ? `<span class="pos-tile__stock">${e(t.available)}: <span class="num">${stock}</span></span>`
                : `<span class="pos-tile__stock pos-tile__stock--out">${e(t.out_of_stock)}</span>`;

            return `<button class="pos-tile" data-action="add" data-id="${item.id}">
                <span class="pos-tile__name">${e(item.name)}</span>
                <span><span class="pos-tile__price num">${formatCents(item.price_cents)}</span> ${stockLine}</span>
            </button>`;
        }).join('')
        : `<div class="pos-empty">${e(t.no_items)}</div>`;
}

function cartTotals() {
    return receiptTotals(state.cart, rateOf, inclusive());
}

function renderCart() {
    const cart = document.getElementById('pos-cart');
    if (!cart) {
        return;
    }
    const totals = cartTotals();
    const lines = state.cart.map((line) => {
        const lineTotal = lineTotals(line, rateOf(line.tax_code_id), inclusive());

        return `<div class="pos-line" role="group">
            <button class="pos-btn--ghost" style="all:unset;cursor:pointer;display:grid;gap:2px" data-action="edit-line" data-key="${line.key}">
                <span class="pos-line__name">${e(line.name)}</span>
                <span class="pos-line__meta"><span class="num">${formatCents(line.unit_price_cents)}</span>${line.discount_cents ? ` · ${e(t.discount)} <span class="num">${formatCents(line.discount_cents)}</span>` : ''}</span>
            </button>
            <span class="pos-line__total num">${formatCents(lineTotal.total)}</span>
            <span class="pos-qty">
                <button data-action="qty" data-key="${line.key}" data-delta="-1" aria-label="${e(t.decrease)}">−</button>
                <span class="num" style="min-width:2.5ch;text-align:center">${line.quantity}</span>
                <button data-action="qty" data-key="${line.key}" data-delta="1" aria-label="${e(t.increase)}">+</button>
            </span>
        </div>`;
    }).join('');

    cart.innerHTML = `
        <div class="pos-cart__head">
            <strong>${e(t.current_sale)}</strong>
            <button class="pos-btn pos-btn--ghost" data-action="clear-cart" ${state.cart.length ? '' : 'disabled'}>${e(t.clear)}</button>
        </div>
        <div class="pos-cart__lines">${lines || `<div class="pos-empty">${e(t.cart_empty)}</div>`}</div>
        <div class="pos-totals">
            <div class="pos-totals__row"><span>${e(inclusive() ? t.net_before_vat : t.subtotal)}</span><span class="num">${formatCents(totals.subtotal_cents)}</span></div>
            <div class="pos-totals__row"><span>${e(t.vat)}</span><span class="num">${formatCents(totals.tax_cents)}</span></div>
            <div class="pos-totals__row pos-totals__grand"><span>${e(t.total)}</span><span class="num">${formatCents(totals.total_cents)}</span></div>
        </div>
        <div class="pos-actions">
            <button class="pos-btn" data-action="reprint" ${state.lastReceiptId ? '' : 'disabled'}>${e(t.reprint)}</button>
            <button class="pos-btn pos-btn--primary" data-action="pay" ${totals.total_cents > 0 ? '' : 'disabled'}>${e(t.pay)} <span class="num">${formatCents(totals.total_cents)}</span></button>
        </div>`;
}

function renderModal() {
    const host = document.getElementById('pos-modal') || root;
    const modal = state.modal;
    const existing = document.querySelector('.pos-modal');
    if (!modal) {
        existing?.remove();
        return;
    }
    const html = MODALS[modal.type](modal);
    const wrapper = existing || document.createElement('div');
    wrapper.className = 'pos-modal';
    wrapper.setAttribute('role', 'dialog');
    wrapper.setAttribute('aria-modal', 'true');
    wrapper.innerHTML = `<div class="pos-dialog ${modal.wide ? 'pos-dialog--wide' : ''}">${html}</div>`;
    if (!existing) {
        host.appendChild(wrapper);
    }
    wrapper.querySelector('[autofocus]')?.focus();
}

function openModal(modal) {
    state.modal = modal;
    renderModal();
}

function closeModal() {
    state.modal = null;
    renderModal();
    focusSearch();
}

function focusSearch() {
    if (!state.modal && matchMedia('(pointer: fine)').matches) {
        document.getElementById('pos-search')?.focus();
    }
}

function toast(message, danger = false) {
    document.querySelector('.pos-toast')?.remove();
    const node = document.createElement('div');
    node.className = `pos-toast${danger ? ' pos-toast--danger' : ''}`;
    node.setAttribute('role', 'status');
    node.textContent = message;
    document.body.appendChild(node);
    setTimeout(() => node.remove(), danger ? 6000 : 2800);
}

// ---------------------------------------------------------------- setup screens

async function renderSetup() {
    root.innerHTML = `<div class="pos-center"><div class="pos-card">
        <h2 style="margin:0">${e(t.setup_title)}</h2>
        <p class="pos-muted" style="margin:0">${e(config.isManager ? t.setup_manager : t.setup_cashier)}</p>
        <div id="pos-registers">${config.isManager ? e(t.loading) : ''}</div>
        <a class="pos-btn" style="display:grid;place-items:center;text-decoration:none" href="${e(config.home)}">${e(t.exit)}</a>
    </div></div>`;
    if (!config.isManager) {
        return;
    }
    try {
        const registers = await api.get('registers');
        document.getElementById('pos-registers').innerHTML = registers.length
            ? `<div class="pos-list" style="display:grid;gap:8px">${registers.map((register) => `
                <button class="pos-btn pos-btn--block" data-action="pair" data-id="${register.id}" style="justify-content:space-between;display:flex;align-items:center">
                    <span>${e(register.name)} <span class="pos-muted num">${e(register.code)}</span></span>
                    <span class="pos-muted">${register.paired_at ? e(t.replaces_device) : e(t.pair)}</span>
                </button>`).join('')}</div>`
            : `<div class="pos-alert">${e(t.no_registers)}</div>`;
    } catch (error) {
        document.getElementById('pos-registers').innerHTML = `<div class="pos-alert pos-alert--danger">${e(t.setup_offline)}</div>`;
    }
}

function renderNotReady() {
    root.innerHTML = `<div class="pos-center"><div class="pos-card">
        <h2 style="margin:0">${e(t.not_ready_title)}</h2>
        <p class="pos-muted" style="margin:0">${e(t.not_ready_body)}</p>
        <button class="pos-btn pos-btn--primary" data-action="reload">${e(t.retry)}</button>
    </div></div>`;
}

function renderOpenSession() {
    root.innerHTML = `<div class="pos-center"><form class="pos-card" data-form="open-session">
        <h2 style="margin:0">${e(t.open_shift)}</h2>
        <p class="pos-muted" style="margin:0">${e(state.boot.register.name)} · ${e(state.boot.user.name)}</p>
        <div class="pos-field">
            <label for="float">${e(t.opening_float)}</label>
            <input id="float" name="float" class="pos-input num" inputmode="decimal" autocomplete="off" placeholder="0.00" autofocus>
            <span class="pos-muted" style="font-size:14px">${e(t.opening_float_help)}</span>
        </div>
        <button class="pos-btn pos-btn--primary" type="submit">${e(t.start_selling)}</button>
        <a class="pos-btn" style="display:grid;place-items:center;text-decoration:none" href="${e(config.home)}">${e(t.exit)}</a>
    </form></div>`;
    root.querySelector('[autofocus]')?.focus();
}

// ---------------------------------------------------------------- cart

function addItem(item, quantity = 1, unitFactor = 1) {
    if (item.track_inventory && Number(item.available) - quantity < 0 && !confirm(t.oversell_confirm.replace(':name', item.name))) {
        return;
    }
    const price = Math.round(item.price_cents * unitFactor);
    const existing = state.cart.find((line) => line.item_id === item.id && line.unit_price_cents === price && !line.discount_cents);
    if (existing) {
        existing.quantity = round4(Number(existing.quantity) + quantity);
    } else {
        state.cart.push({
            key: uuid(),
            item_id: item.id,
            name: item.name,
            quantity,
            unit_price_cents: price,
            discount_cents: 0,
            tax_code_id: item.tax_code_id,
            track_inventory: item.track_inventory,
        });
    }
    renderCart();
}

function round4(value) {
    return Math.round(value * 10000) / 10000;
}

function scan(code) {
    const value = code.trim();
    if (!value) {
        return false;
    }
    const barcode = catalogIndex.barcodes.get(value);
    if (barcode && catalogIndex.items.has(barcode.item_id)) {
        addItem(catalogIndex.items.get(barcode.item_id), 1, Number(barcode.factor) || 1);
        return true;
    }
    const bySku = catalogIndex.skus.get(value);
    if (bySku) {
        addItem(bySku);
        return true;
    }
    const matches = visibleItems();
    if (matches.length === 1) {
        addItem(matches[0]);
        return true;
    }

    return false;
}

// ---------------------------------------------------------------- manager approval

async function verifyPin(pin) {
    const settings = state.boot.register.manager_pin;
    if (!settings || !pin) {
        return false;
    }
    const encoder = new TextEncoder();
    const key = await crypto.subtle.importKey('raw', encoder.encode(pin), 'PBKDF2', false, ['deriveBits']);
    const bits = await crypto.subtle.deriveBits(
        { name: 'PBKDF2', salt: encoder.encode(settings.salt), iterations: settings.iterations, hash: 'SHA-256' },
        key,
        256,
    );
    const hex = Array.from(new Uint8Array(bits), (byte) => byte.toString(16).padStart(2, '0')).join('');

    return hex === settings.hash;
}

/** Resolves true once a manager approves, either signed in or by PIN. */
function requireManager(reason) {
    if (state.boot.user.is_manager) {
        return Promise.resolve(true);
    }
    if (!state.boot.register.manager_pin) {
        toast(t.needs_manager, true);
        return Promise.resolve(false);
    }
    const previous = state.modal;

    return new Promise((resolve) => {
        openModal({ type: 'pin', reason, previous, resolve });
    });
}

// ---------------------------------------------------------------- receipts

async function issueReceipt({ kind, lines, totals, payments, change, refundOf = null, inclusiveFlag }) {
    const serverLast = Math.max(Number(state.boot.register.last_sequence || 0), Number((await store.get('server_sequence')) || 0));
    const sequence = await store.nextSequence(serverLast);
    const number = `${state.boot.register.code}-${String(sequence).padStart(6, '0')}`;
    const id = uuid();
    const issuedAt = new Date().toISOString();
    const receipt = {
        id,
        number,
        kind,
        sequence,
        session_id: state.session.id,
        issued_at: issuedAt,
        prices_include_tax: inclusiveFlag,
        lines,
        totals,
        payments,
        change_cents: change,
        refund_of: refundOf?.id ?? null,
        refund_of_number: refundOf?.number ?? null,
        refunded: {},
        synced: null,
    };
    receipt.qr = receiptQr(state.boot.company, receipt);

    const event = {
        type: kind,
        id,
        session_id: state.session.id,
        sequence,
        issued_at: issuedAt,
        prices_include_tax: inclusiveFlag,
        refund_of: refundOf?.id ?? undefined,
        lines: lines.map((line) => (kind === 'refund'
            ? { line_order: line.line_order, quantity: String(line.quantity) }
            : {
                item_id: line.item_id,
                quantity: String(line.quantity),
                unit_price_cents: line.unit_price_cents,
                discount_cents: line.discount_cents,
                tax_code_id: line.tax_code_id,
            })),
        payments: payments.map((payment) => ({
            method_id: payment.method_id,
            amount_cents: payment.amount_cents,
            tendered_cents: payment.tendered_cents ?? undefined,
            reference: payment.reference || undefined,
        })),
        totals: { subtotal_cents: totals.subtotal_cents, tax_cents: totals.tax_cents, total_cents: totals.total_cents },
        qr: receipt.qr,
    };

    await store.saveReceipt(receipt, event);
    state.lastReceiptId = id;
    await store.set('last_receipt', id);
    syncer.run();

    return receipt;
}

function receiptContext() {
    return {
        company: state.boot.company,
        register: { ...state.boot.register, paper_width: Number(state.printer.paper || state.boot.register.paper_width || 80) },
        t,
        cashier: state.boot.user.name,
        dir,
        lang,
        showLogo: true,
    };
}

async function printReceipt(receipt, { openDrawer = false } = {}) {
    try {
        if (state.printer.mode === 'browser') {
            await printHtml(receiptHtml(receipt, receiptContext()));
            return;
        }
        const canvas = await receiptCanvas(receipt, receiptContext());
        await rawDevice().write(escposFromCanvas(canvas, { drawer: openDrawer && state.printer.drawer }));
    } catch (error) {
        toast(`${t.print_failed} ${error.message || ''}`, true);
    }
}

function rawDevice() {
    if (!rawPrinter || rawPrinter.mode !== state.printer.mode) {
        rawPrinter = new RawPrinter(state.printer.mode, Number(state.printer.baud) || 9600);
    }

    return rawPrinter;
}

async function printSlip(title, rows) {
    const ctx = receiptContext();
    try {
        await printHtml(slipHtml(title, rows, ctx));
    } catch (error) {
        toast(t.print_failed, true);
    }
}

// ---------------------------------------------------------------- shift figures

async function localReport() {
    const receipts = await store.sessionReceipts(state.session.id);
    const sales = receipts.filter((receipt) => receipt.kind === 'sale');
    const refunds = receipts.filter((receipt) => receipt.kind === 'refund');
    const sum = (list, key) => list.reduce((total, receipt) => total + receipt.totals[key], 0);
    const tenders = {};
    let cashNet = 0;
    receipts.forEach((receipt) => {
        const sign = receipt.kind === 'refund' ? -1 : 1;
        receipt.payments.forEach((payment) => {
            tenders[payment.name] = (tenders[payment.name] || 0) + sign * payment.amount_cents;
            if (payment.kind === 'cash') {
                cashNet += sign * payment.amount_cents;
            }
        });
    });
    const moves = state.session.moves || [];
    const cashIn = moves.filter((move) => move.direction === 'in').reduce((total, move) => total + move.amount_cents, 0);
    const cashOut = moves.filter((move) => move.direction === 'out').reduce((total, move) => total + move.amount_cents, 0);

    return {
        salesCount: sales.length,
        sales: sum(sales, 'total_cents'),
        refundsCount: refunds.length,
        refunds: sum(refunds, 'total_cents'),
        tax: sum(sales, 'tax_cents') - sum(refunds, 'tax_cents'),
        tenders,
        cashIn,
        cashOut,
        expectedCash: (state.session.float_cents || 0) + cashNet + cashIn - cashOut,
    };
}

function reportRows(report) {
    return [
        [t.opened_at, new Date(state.session.opened_at).toLocaleString('en-GB', { hour12: false })],
        [t.sales_count, String(report.salesCount)],
        [t.gross_sales, formatCents(report.sales)],
        [t.refunds_label, `${report.refundsCount} · ${formatCents(report.refunds)}`],
        [t.net_sales, formatCents(report.sales - report.refunds)],
        [t.vat, formatCents(report.tax)],
        ...Object.entries(report.tenders).map(([name, cents]) => [name, formatCents(cents)]),
        [t.opening_float, formatCents(state.session.float_cents || 0)],
        [t.cash_in, formatCents(report.cashIn)],
        [t.cash_out, formatCents(report.cashOut)],
        [t.expected_cash, formatCents(report.expectedCash)],
    ];
}

// ---------------------------------------------------------------- modals

const MODALS = {
    pay(modal) {
        const totals = cartTotals();
        const paid = modal.tenders.reduce((sum, tender) => sum + tender.amount_cents, 0);
        const remaining = Math.max(0, totals.total_cents - paid);
        const change = modal.tenders.reduce((sum, tender) => sum + Math.max(0, (tender.tendered_cents ?? tender.amount_cents) - tender.amount_cents), 0);
        const method = methodById(modal.method_id);
        const quick = method?.kind === 'cash' ? quickCash(remaining) : [];

        return `
            <h2>${e(t.payment)}</h2>
            <div class="pos-summary">
                <div class="pos-totals__row"><span>${e(t.total)}</span><span class="num">${formatCents(totals.total_cents)}</span></div>
                <div class="pos-totals__row"><span>${e(t.paid)}</span><span class="num">${formatCents(paid)}</span></div>
                <div class="pos-totals__row pos-summary__big"><span>${e(remaining > 0 ? t.remaining : t.change)}</span><span class="num">${formatCents(remaining > 0 ? remaining : change)}</span></div>
            </div>
            <div class="pos-tenders">${state.boot.payment_methods.map((option) => `
                <button class="pos-btn pos-tender" data-action="pay-method" data-id="${option.id}" aria-pressed="${option.id === modal.method_id}">${e(option.name)}</button>`).join('')}
            </div>
            ${remaining > 0 ? `
            <div class="pos-field">
                <label for="pay-amount">${e(method?.kind === 'cash' ? t.amount_received : t.amount)}</label>
                <input id="pay-amount" class="pos-input num" inputmode="decimal" autocomplete="off" value="${e(modal.entry)}" placeholder="${formatCents(remaining)}" data-model="entry" autofocus>
            </div>
            ${method && method.kind !== 'cash' ? `<input class="pos-input" placeholder="${e(t.reference_optional)}" data-model="reference" value="${e(modal.reference || '')}">` : ''}
            ${quick.length ? `<div class="pos-quick">${quick.map((cents) => `<button class="pos-btn num" data-action="pay-quick" data-cents="${cents}">${formatCents(cents)}</button>`).join('')}</div>` : ''}
            <button class="pos-btn" data-action="pay-add" ${method ? '' : 'disabled'}>${e(t.add_payment)}</button>` : ''}
            ${modal.tenders.length ? `<ul class="pos-list">${modal.tenders.map((tender, index) => `
                <li><span>${e(methodById(tender.method_id)?.name)}${tender.reference ? ` · ${e(tender.reference)}` : ''}</span>
                <span><span class="num">${formatCents(tender.tendered_cents ?? tender.amount_cents)}</span>
                <button class="pos-btn pos-btn--ghost" style="min-height:32px;padding:0 8px" data-action="pay-remove" data-index="${index}" aria-label="${e(t.remove)}">✕</button></span></li>`).join('')}</ul>` : ''}
            <div class="pos-row">
                <button class="pos-btn" data-action="close-modal">${e(t.cancel)}</button>
                <button class="pos-btn pos-btn--primary" data-action="pay-complete" ${remaining === 0 || (method && parseAmountToCents(modal.entry) >= remaining) || (method && !modal.entry && modal.tenders.length === 0) ? '' : 'disabled'}>${e(t.complete_sale)}</button>
            </div>`;
    },

    line(modal) {
        const line = state.cart.find((candidate) => candidate.key === modal.key);

        return `
            <h2>${e(line.name)}</h2>
            <div class="pos-row">
                <div class="pos-field"><label for="line-qty">${e(t.quantity)}</label>
                    <input id="line-qty" class="pos-input num" inputmode="decimal" value="${line.quantity}" data-model="quantity" autofocus></div>
                <div class="pos-field"><label for="line-discount">${e(t.discount_amount)}</label>
                    <input id="line-discount" class="pos-input num" inputmode="decimal" value="${line.discount_cents ? (line.discount_cents / 100).toFixed(2) : ''}" placeholder="0.00" data-model="discount"></div>
            </div>
            <div class="pos-quick">${[5, 10, 15, 20].map((pct) => `<button class="pos-btn" data-action="line-pct" data-pct="${pct}">${pct}%</button>`).join('')}</div>
            <div class="pos-row">
                <button class="pos-btn pos-btn--danger" data-action="line-remove">${e(t.remove)}</button>
                <button class="pos-btn" data-action="close-modal">${e(t.cancel)}</button>
                <button class="pos-btn pos-btn--primary" data-action="line-save">${e(t.save)}</button>
            </div>`;
    },

    pin(modal) {
        return `
            <h2>${e(t.manager_approval)}</h2>
            <p class="pos-muted" style="margin:0">${e(modal.reason)}</p>
            <input class="pos-input num" type="password" inputmode="numeric" autocomplete="off" maxlength="12" data-model="pin" autofocus aria-label="${e(t.manager_pin)}" placeholder="${e(t.manager_pin)}">
            ${modal.error ? `<div class="pos-alert pos-alert--danger">${e(modal.error)}</div>` : ''}
            <div class="pos-row">
                <button class="pos-btn" data-action="pin-cancel">${e(t.cancel)}</button>
                <button class="pos-btn pos-btn--primary" data-action="pin-ok">${e(t.approve)}</button>
            </div>`;
    },

    refund(modal) {
        if (!modal.receipt) {
            return `
                <h2>${e(t.refund)}</h2>
                <div class="pos-field"><label for="refund-number">${e(t.receipt_number)}</label>
                    <input id="refund-number" class="pos-input num" autocomplete="off" data-model="number" value="${e(modal.number || '')}" placeholder="${e(state.boot.register.code)}-000001" autofocus></div>
                ${modal.error ? `<div class="pos-alert pos-alert--danger">${e(modal.error)}</div>` : ''}
                <div class="pos-row">
                    <button class="pos-btn" data-action="close-modal">${e(t.cancel)}</button>
                    <button class="pos-btn pos-btn--primary" data-action="refund-find">${e(t.find)}</button>
                </div>`;
        }
        const preview = refundPreview(modal);

        return `
            <h2>${e(t.refund)} · <span class="num">${e(modal.receipt.number)}</span></h2>
            <table class="pos-table"><thead><tr><th>${e(t.item)}</th><th class="num">${e(t.sold)}</th><th class="num">${e(t.refund_qty)}</th></tr></thead><tbody>
            ${modal.receipt.lines.map((line) => `<tr>
                <td>${e(line.name)}<div class="pos-muted num" style="font-size:13px">${formatCents(line.unit_price_cents)}</div></td>
                <td class="num">${line.quantity}</td>
                <td class="num"><input class="pos-input num" style="min-height:40px;max-width:110px" inputmode="decimal" data-refund-line="${line.line_order}" value="${modal.quantities[line.line_order] ?? ''}" placeholder="0" ${Number(line.refundable) > 0 ? '' : 'disabled'}>
                <div class="pos-muted" style="font-size:12px">${e(t.max)} ${line.refundable}</div></td>
            </tr>`).join('')}
            </tbody></table>
            <div class="pos-tenders">${state.boot.payment_methods.map((option) => `
                <button class="pos-btn pos-tender" data-action="refund-method" data-id="${option.id}" aria-pressed="${option.id === modal.method_id}">${e(option.name)}</button>`).join('')}
            </div>
            <div class="pos-summary"><div class="pos-totals__row pos-summary__big"><span>${e(t.refund_total)}</span><span class="num">${formatCents(preview.totals.total_cents)}</span></div></div>
            ${modal.error ? `<div class="pos-alert pos-alert--danger">${e(modal.error)}</div>` : ''}
            <div class="pos-row">
                <button class="pos-btn" data-action="close-modal">${e(t.cancel)}</button>
                <button class="pos-btn pos-btn--danger" data-action="refund-complete" ${preview.lines.length && modal.method_id ? '' : 'disabled'}>${e(t.confirm_refund)}</button>
            </div>`;
    },

    cash(modal) {
        const accounts = (state.boot.accounts || []).filter((account) => modal.direction === 'in' ? account.group === 'cash' : true);

        return `
            <h2>${e(t.cash_drawer)}</h2>
            <div class="pos-tenders">
                <button class="pos-btn pos-tender" data-action="cash-direction" data-direction="in" aria-pressed="${modal.direction === 'in'}">${e(t.cash_in)}</button>
                <button class="pos-btn pos-tender" data-action="cash-direction" data-direction="out" aria-pressed="${modal.direction === 'out'}">${e(t.cash_out)}</button>
            </div>
            <div class="pos-field"><label for="cash-amount">${e(t.amount)}</label>
                <input id="cash-amount" class="pos-input num" inputmode="decimal" data-model="amount" value="${e(modal.amount || '')}" autofocus></div>
            <div class="pos-field"><label for="cash-account">${e(modal.direction === 'in' ? t.cash_from : t.cash_to)}</label>
                <select id="cash-account" class="pos-input" data-model="account_id">
                    <option value="">—</option>
                    ${accounts.map((account) => `<option value="${account.id}" ${String(account.id) === String(modal.account_id) ? 'selected' : ''}>${e(account.name)}</option>`).join('')}
                </select></div>
            <div class="pos-field"><label for="cash-reason">${e(t.reason)}</label>
                <input id="cash-reason" class="pos-input" data-model="reason" value="${e(modal.reason || '')}" maxlength="180"></div>
            ${modal.error ? `<div class="pos-alert pos-alert--danger">${e(modal.error)}</div>` : ''}
            <div class="pos-row">
                <button class="pos-btn" data-action="close-modal">${e(t.cancel)}</button>
                <button class="pos-btn pos-btn--primary" data-action="cash-save">${e(t.save)}</button>
            </div>`;
    },

    report(modal) {
        return `
            <h2>${e(t.x_report)}</h2>
            <table class="pos-table"><tbody>${modal.rows.map(([label, value]) => `<tr><td>${e(label)}</td><td class="num">${e(value)}</td></tr>`).join('')}</tbody></table>
            <div class="pos-row">
                <button class="pos-btn" data-action="close-modal">${e(t.close)}</button>
                <button class="pos-btn pos-btn--primary" data-action="report-print">${e(t.print)}</button>
            </div>`;
    },

    close(modal) {
        const counted = modal.mode === 'count'
            ? DENOMINATIONS.reduce((sum, cents) => sum + cents * (Number(modal.counts[cents]) || 0), 0)
            : parseAmountToCents(modal.total) ?? 0;
        const difference = counted - modal.report.expectedCash;
        const cashAccounts = (state.boot.accounts || []).filter((account) => account.group === 'cash');

        return `
            <h2>${e(t.close_shift)}</h2>
            ${modal.blocked ? `<div class="pos-alert pos-alert--danger">${e(modal.blocked)}</div>` : ''}
            <div class="pos-tenders">
                <button class="pos-btn pos-tender" data-action="close-mode" data-mode="count" aria-pressed="${modal.mode === 'count'}">${e(t.count_by_note)}</button>
                <button class="pos-btn pos-tender" data-action="close-mode" data-mode="total" aria-pressed="${modal.mode === 'total'}">${e(t.enter_total)}</button>
            </div>
            ${modal.mode === 'count'
                ? `<div class="pos-quick">${DENOMINATIONS.map((cents) => `<div class="pos-field"><label class="num">${formatCents(cents)}</label>
                    <input class="pos-input num" inputmode="numeric" data-denomination="${cents}" value="${e(modal.counts[cents] || '')}" placeholder="0"></div>`).join('')}</div>`
                : `<input class="pos-input num" inputmode="decimal" data-model="total" value="${e(modal.total || '')}" placeholder="0.00" autofocus>`}
            <div class="pos-summary">
                <div class="pos-totals__row"><span>${e(t.expected_cash)}</span><span class="num">${formatCents(modal.report.expectedCash)}</span></div>
                <div class="pos-totals__row"><span>${e(t.counted_cash)}</span><span class="num">${formatCents(counted)}</span></div>
                <div class="pos-totals__row pos-summary__big"><span>${e(difference < 0 ? t.shortage : difference > 0 ? t.overage : t.balanced)}</span><span class="num">${formatCents(Math.abs(difference))}</span></div>
            </div>
            <div class="pos-row">
                <div class="pos-field"><label for="transfer">${e(t.transfer_amount)}</label>
                    <input id="transfer" class="pos-input num" inputmode="decimal" data-model="transfer" value="${e(modal.transfer || '')}" placeholder="0.00"></div>
                <div class="pos-field"><label for="transfer-account">${e(t.transfer_to)}</label>
                    <select id="transfer-account" class="pos-input" data-model="transfer_account_id"><option value="">—</option>
                    ${cashAccounts.map((account) => `<option value="${account.id}" ${String(account.id) === String(modal.transfer_account_id) ? 'selected' : ''}>${e(account.name)}</option>`).join('')}</select></div>
            </div>
            <input class="pos-input" data-model="notes" value="${e(modal.notes || '')}" placeholder="${e(t.notes_optional)}" maxlength="500">
            ${modal.error ? `<div class="pos-alert pos-alert--danger">${e(modal.error)}</div>` : ''}
            <div class="pos-row">
                <button class="pos-btn" data-action="close-modal">${e(t.cancel)}</button>
                <button class="pos-btn pos-btn--primary" data-action="close-confirm" ${modal.blocked ? 'disabled' : ''}>${e(t.close_and_print)}</button>
            </div>`;
    },

    settings() {
        const printer = state.printer;
        const option = (value, label, current) => `<option value="${value}" ${String(current) === String(value) ? 'selected' : ''}>${e(label)}</option>`;

        return `
            <h2>${e(t.settings)}</h2>
            <div class="pos-row">
                <div class="pos-field"><label for="printer-mode">${e(t.printer)}</label>
                    <select id="printer-mode" class="pos-input" data-setting="mode">
                        ${option('browser', t.printer_browser, printer.mode)}
                        ${RawPrinter.supported('usb') ? option('usb', t.printer_usb, printer.mode) : ''}
                        ${RawPrinter.supported('serial') ? option('serial', t.printer_serial, printer.mode) : ''}
                    </select></div>
                <div class="pos-field"><label for="printer-paper">${e(t.paper)}</label>
                    <select id="printer-paper" class="pos-input" data-setting="paper">
                        ${option('', `${t.register_default} (${state.boot.register.paper_width} mm)`, printer.paper ?? '')}
                        ${option(80, '80 mm', printer.paper)}${option(58, '58 mm', printer.paper)}
                    </select></div>
            </div>
            ${printer.mode === 'serial' ? `<div class="pos-field"><label for="printer-baud">${e(t.baud_rate)}</label>
                <select id="printer-baud" class="pos-input" data-setting="baud">${[9600, 19200, 38400, 115200].map((rate) => option(rate, String(rate), printer.baud)).join('')}</select></div>` : ''}
            <label class="pos-row" style="justify-content:flex-start"><input type="checkbox" data-setting="auto" ${printer.auto ? 'checked' : ''} style="flex:none;width:22px;height:22px"> ${e(t.auto_print)}</label>
            <label class="pos-row" style="justify-content:flex-start"><input type="checkbox" data-setting="drawer" ${printer.drawer ? 'checked' : ''} style="flex:none;width:22px;height:22px"> ${e(t.open_drawer_cash)}</label>
            <p class="pos-muted" style="margin:0;font-size:14px">${e(printer.mode === 'browser' ? t.browser_print_help : t.raw_print_help)}</p>
            <div class="pos-row">
                ${printer.mode !== 'browser' ? `<button class="pos-btn" data-action="printer-connect">${e(t.connect_printer)}</button>` : ''}
                <button class="pos-btn" data-action="printer-test">${e(t.test_print)}</button>
                ${printer.mode !== 'browser' ? `<button class="pos-btn" data-action="drawer-open">${e(t.open_drawer)}</button>` : ''}
            </div>
            <hr style="border:0;border-top:1px solid var(--line);width:100%">
            <div class="pos-row">
                <button class="pos-btn" data-action="refresh-catalog">${e(t.refresh_catalog)}</button>
                ${state.boot.user.is_manager ? `<button class="pos-btn pos-btn--danger" data-action="unpair">${e(t.unpair)}</button>` : ''}
            </div>
            <button class="pos-btn pos-btn--primary" data-action="close-modal">${e(t.done)}</button>`;
    },

    sync(modal) {
        return `
            <h2>${e(t.sync_status)}</h2>
            ${modal.entries.length ? `<ul class="pos-list">${modal.entries.map((entry) => `
                <li><span>${e(t.events[entry.event.type] || entry.event.type)} ${entry.event.sequence ? `<span class="num">#${entry.event.sequence}</span>` : ''}
                ${entry.message ? `<div class="pos-muted" style="font-size:13px">${e(entry.message)}</div>` : ''}</span>
                <span class="${entry.status === 'error' ? 'pos-tile__stock--out' : 'pos-muted'}">${e(entry.status === 'error' ? t.refused : t.waiting)}</span></li>`).join('')}</ul>`
                : `<p class="pos-muted">${e(t.all_synced)}</p>`}
            <div class="pos-row">
                <button class="pos-btn" data-action="close-modal">${e(t.close)}</button>
                <button class="pos-btn pos-btn--primary" data-action="sync-retry">${e(t.sync_now)}</button>
            </div>`;
    },
};

function quickCash(remaining) {
    const options = new Set([remaining]);
    [500, 1000, 5000, 10000, 20000, 50000].forEach((step) => {
        const rounded = Math.ceil(remaining / step) * step;
        if (rounded > remaining) {
            options.add(rounded);
        }
    });

    return [...options].sort((a, b) => a - b).slice(0, 4);
}

function refundPreview(modal) {
    const lines = [];
    for (const line of modal.receipt.lines) {
        const quantity = Number(modal.quantities[line.line_order] || 0);
        if (quantity > 0 && quantity <= Number(line.refundable)) {
            lines.push({
                line_order: line.line_order,
                item_id: line.item_id,
                name: line.name,
                quantity,
                unit_price_cents: line.unit_price_cents,
                discount_cents: refundDiscount(line.discount_cents, line.quantity, quantity),
                tax_code_id: line.tax_code_id,
            });
        }
    }

    return { lines, totals: receiptTotals(lines, rateOf, Boolean(modal.receipt.prices_include_tax)) };
}

function withLineTotals(lines, inclusiveFlag) {
    return lines.map((line) => ({ ...line, total_cents: lineTotals(line, rateOf(line.tax_code_id), inclusiveFlag).total }));
}

// ---------------------------------------------------------------- actions

const ACTIONS = {
    reload: () => location.reload(),
    login: () => window.open(config.login, '_blank', 'noopener'),
    async pair(target) {
        try {
            const { token } = await api.post('pair', { register_id: Number(target.dataset.id), label: navigator.userAgent.slice(0, 100) });
            await store.set('token', token);
            await store.delete('bootstrap');
            location.reload();
        } catch (error) {
            toast(error.message || t.setup_offline, true);
        }
    },
    category(target) {
        state.category = target.dataset.id ? Number(target.dataset.id) : null;
        renderChips();
        renderGrid();
        focusSearch();
    },
    add(target) {
        addItem(catalogIndex.items.get(Number(target.dataset.id)));
        focusSearch();
    },
    qty(target) {
        const line = state.cart.find((candidate) => candidate.key === target.dataset.key);
        line.quantity = round4(Number(line.quantity) + Number(target.dataset.delta));
        if (line.quantity <= 0) {
            state.cart = state.cart.filter((candidate) => candidate !== line);
        }
        renderCart();
    },
    'edit-line': (target) => openModal({ type: 'line', key: target.dataset.key }),
    'line-pct'(target) {
        const line = state.cart.find((candidate) => candidate.key === state.modal.key);
        const gross = lineTotals({ ...line, discount_cents: 0 }, 0, true).total;
        document.querySelector('[data-model="discount"]').value = ((gross * Number(target.dataset.pct)) / 10000).toFixed(2);
    },
    async 'line-save'() {
        const line = state.cart.find((candidate) => candidate.key === state.modal.key);
        const quantity = Number(document.querySelector('[data-model="quantity"]').value.replace(',', '.'));
        const discount = parseAmountToCents(document.querySelector('[data-model="discount"]').value || '0') ?? 0;
        if (!(quantity > 0)) {
            return toast(t.invalid_quantity, true);
        }
        const gross = lineTotals({ ...line, quantity, discount_cents: 0 }, 0, true).total;
        if (discount > gross) {
            return toast(t.discount_too_large, true);
        }
        const limit = Number(state.boot.register.max_discount_pct || 0);
        if (discount > 0 && discount > Math.floor((gross * limit) / 100) && !(await requireManager(t.approve_discount))) {
            return;
        }
        Object.assign(line, { quantity: round4(quantity), discount_cents: discount });
        closeModal();
        renderCart();
    },
    'line-remove'() {
        state.cart = state.cart.filter((line) => line.key !== state.modal.key);
        closeModal();
        renderCart();
    },
    'clear-cart'() {
        if (state.cart.length && confirm(t.clear_confirm)) {
            state.cart = [];
            renderCart();
        }
    },
    pay() {
        const cash = state.boot.payment_methods.find((method) => method.kind === 'cash');
        openModal({ type: 'pay', tenders: [], method_id: cash?.id ?? state.boot.payment_methods[0]?.id, entry: '' });
    },
    'pay-method'(target) {
        state.modal.method_id = Number(target.dataset.id);
        state.modal.entry = '';
        renderModal();
    },
    'pay-quick'(target) {
        state.modal.entry = (Number(target.dataset.cents) / 100).toFixed(2);
        ACTIONS['pay-add']();
    },
    'pay-add'() {
        const modal = state.modal;
        const totals = cartTotals();
        const paid = modal.tenders.reduce((sum, tender) => sum + tender.amount_cents, 0);
        const remaining = totals.total_cents - paid;
        const method = methodById(modal.method_id);
        const entered = modal.entry ? parseAmountToCents(modal.entry) : remaining;
        if (!method || !entered || entered <= 0 || remaining <= 0) {
            return toast(t.invalid_amount, true);
        }
        if (method.kind !== 'cash' && entered > remaining) {
            return toast(t.card_exceeds, true);
        }
        modal.tenders.push({
            method_id: method.id,
            name: method.name,
            kind: method.kind,
            amount_cents: Math.min(entered, remaining),
            tendered_cents: method.kind === 'cash' ? entered : null,
            reference: method.kind === 'cash' ? null : (modal.reference || null),
        });
        modal.entry = '';
        modal.reference = '';
        renderModal();
    },
    'pay-remove'(target) {
        state.modal.tenders.splice(Number(target.dataset.index), 1);
        renderModal();
    },
    async 'pay-complete'() {
        const modal = state.modal;
        const totals = cartTotals();
        if (modal.tenders.reduce((sum, tender) => sum + tender.amount_cents, 0) < totals.total_cents) {
            ACTIONS['pay-add']();
        }
        const paid = modal.tenders.reduce((sum, tender) => sum + tender.amount_cents, 0);
        if (paid !== totals.total_cents) {
            return;
        }
        const change = modal.tenders.reduce((sum, tender) => sum + Math.max(0, (tender.tendered_cents ?? tender.amount_cents) - tender.amount_cents), 0);
        const lines = withLineTotals(state.cart.map((line, index) => ({ ...line, line_order: index })), inclusive());
        const receipt = await issueReceipt({
            kind: 'sale',
            lines,
            totals,
            payments: modal.tenders,
            change,
            inclusiveFlag: inclusive(),
        });
        decrementLocalStock(lines);
        state.cart = [];
        closeModal();
        renderCart();
        renderGrid();
        if (change > 0) {
            toast(`${t.change}: ${formatCents(change)}`);
        }
        const cashPaid = modal.tenders.some((tender) => tender.kind === 'cash');
        if (state.printer.auto) {
            printReceipt(receipt, { openDrawer: cashPaid });
        } else if (cashPaid && state.printer.drawer && state.printer.mode !== 'browser') {
            rawDevice().write(drawerKick()).catch(() => {});
        }
    },
    async reprint() {
        const receipt = await store.receipt(state.lastReceiptId);
        if (receipt) {
            printReceipt({ ...receipt, reprint: true });
        }
    },
    'pin-cancel'() {
        const { resolve, previous } = state.modal;
        state.modal = previous;
        renderModal();
        resolve(false);
    },
    async 'pin-ok'() {
        const modal = state.modal;
        const pin = document.querySelector('[data-model="pin"]').value;
        if (await verifyPin(pin)) {
            state.modal = modal.previous;
            renderModal();
            modal.resolve(true);
        } else {
            modal.error = t.wrong_pin;
            renderModal();
        }
    },
    refund: () => openModal({ type: 'refund', quantities: {}, receipt: null }),
    async 'refund-find'() {
        const modal = state.modal;
        const number = (document.querySelector('[data-model="number"]').value || '').trim();
        modal.number = number;
        let receipt = await store.receiptByNumber(number);
        if (receipt && receipt.kind === 'sale') {
            receipt = {
                id: receipt.id,
                number: receipt.number,
                prices_include_tax: receipt.prices_include_tax,
                lines: receipt.lines.map((line) => ({
                    ...line,
                    refundable: round4(Number(line.quantity) - Number(receipt.refunded?.[line.line_order] || 0)),
                })),
                payments: receipt.payments,
                local: true,
            };
        } else {
            try {
                receipt = await api.get(`receipts/${encodeURIComponent(number)}`);
            } catch (error) {
                modal.error = error.status === 404 ? t.receipt_not_found : t.refund_needs_network;
                return renderModal();
            }
        }
        modal.receipt = receipt;
        modal.error = null;
        const original = receipt.payments?.[0];
        modal.method_id = original?.method_id ?? original?.payment_method_id ?? state.boot.payment_methods[0]?.id;
        renderModal();
    },
    'refund-method'(target) {
        state.modal.method_id = Number(target.dataset.id);
        renderModal();
    },
    async 'refund-complete'() {
        const modal = state.modal;
        const preview = refundPreview(modal);
        if (!preview.lines.length || !(await requireManager(t.approve_refund))) {
            return;
        }
        const method = methodById(modal.method_id);
        const lines = withLineTotals(preview.lines, Boolean(modal.receipt.prices_include_tax));
        const receipt = await issueReceipt({
            kind: 'refund',
            lines,
            totals: preview.totals,
            payments: [{ method_id: method.id, name: method.name, kind: method.kind, amount_cents: preview.totals.total_cents, tendered_cents: null }],
            change: 0,
            refundOf: { id: modal.receipt.id, number: modal.receipt.number },
            inclusiveFlag: Boolean(modal.receipt.prices_include_tax),
        });
        if (modal.receipt.local) {
            const original = await store.receipt(modal.receipt.id);
            preview.lines.forEach((line) => {
                original.refunded[line.line_order] = round4(Number(original.refunded[line.line_order] || 0) + line.quantity);
            });
            await store.putReceipt(original);
        }
        closeModal();
        toast(t.refund_done);
        printReceipt(receipt, { openDrawer: method.kind === 'cash' });
    },
    cash: () => openModal({ type: 'cash', direction: 'out' }),
    'cash-direction'(target) {
        state.modal.direction = target.dataset.direction;
        state.modal.account_id = '';
        renderModal();
    },
    async 'cash-save'() {
        const modal = state.modal;
        const amount = parseAmountToCents(modal.amount);
        if (!amount || !modal.account_id || !(modal.reason || '').trim()) {
            modal.error = t.cash_incomplete;
            return renderModal();
        }
        if (modal.direction === 'out' && !(await requireManager(t.approve_cash_out))) {
            return;
        }
        const event = {
            type: 'cash',
            id: uuid(),
            session_id: state.session.id,
            direction: modal.direction,
            amount_cents: amount,
            account_id: Number(modal.account_id),
            reason: modal.reason.trim(),
            at: new Date().toISOString(),
        };
        await store.enqueue(event);
        state.session.moves = [...(state.session.moves || []), { direction: modal.direction, amount_cents: amount }];
        await store.set('session', state.session);
        closeModal();
        toast(t.saved);
        syncer.run();
        if (state.printer.mode !== 'browser' && state.printer.drawer) {
            rawDevice().write(drawerKick()).catch(() => {});
        }
    },
    async report() {
        openModal({ type: 'report', rows: reportRows(await localReport()) });
    },
    'report-print'() {
        printSlip(t.x_report, state.modal.rows);
    },
    async close() {
        const entries = await store.queued();
        const refused = entries.filter((entry) => entry.status === 'error' && entry.event.session_id === state.session.id);
        openModal({
            type: 'close',
            wide: true,
            mode: 'count',
            counts: {},
            report: await localReport(),
            blocked: refused.length ? t.close_blocked.replace(':count', refused.length) : null,
        });
    },
    'close-mode'(target) {
        state.modal.mode = target.dataset.mode;
        renderModal();
    },
    async 'close-confirm'() {
        const modal = state.modal;
        const counted = modal.mode === 'count'
            ? DENOMINATIONS.reduce((sum, cents) => sum + cents * (Number(modal.counts[cents]) || 0), 0)
            : parseAmountToCents(modal.total) ?? 0;
        const transfer = parseAmountToCents(modal.transfer || '0') ?? 0;
        if (transfer > 0 && !modal.transfer_account_id) {
            modal.error = t.transfer_account_required;
            return renderModal();
        }
        if (transfer > counted) {
            modal.error = t.transfer_exceeds;
            return renderModal();
        }
        if (!confirm(t.close_confirm)) {
            return;
        }
        const closedAt = new Date().toISOString();
        await store.enqueue({
            type: 'session_close',
            id: state.session.id,
            at: closedAt,
            counted_cents: counted,
            breakdown: modal.mode === 'count' ? modal.counts : null,
            transfer_cents: transfer,
            transfer_account_id: transfer > 0 ? Number(modal.transfer_account_id) : null,
            notes: modal.notes || null,
        });
        const rows = [
            ...reportRows(modal.report),
            [t.counted_cash, formatCents(counted)],
            [counted - modal.report.expectedCash < 0 ? t.shortage : t.overage, formatCents(Math.abs(counted - modal.report.expectedCash))],
            [t.transfer_amount, formatCents(transfer)],
            [t.closed_at, new Date(closedAt).toLocaleString('en-GB', { hour12: false })],
        ];
        state.session = null;
        await store.delete('session');
        state.modal = null;
        syncer.run();
        printSlip(t.z_report, rows);
        render();
    },
    settings: () => openModal({ type: 'settings' }),
    async 'printer-connect'() {
        try {
            rawPrinter = null;
            await rawDevice().connect(true);
            toast(t.printer_connected);
        } catch (error) {
            toast(`${t.print_failed} ${error.message || ''}`, true);
        }
    },
    async 'printer-test'() {
        const sample = {
            number: `${state.boot.register.code}-TEST`,
            kind: 'sale',
            issued_at: new Date().toISOString(),
            lines: withLineTotals([{ name: t.test_item, quantity: 1, unit_price_cents: 1150, discount_cents: 0, tax_code_id: state.boot.items[0]?.tax_code_id ?? null }], inclusive()),
            totals: receiptTotals([{ quantity: 1, unit_price_cents: 1150, discount_cents: 0, tax_code_id: state.boot.items[0]?.tax_code_id ?? null }], rateOf, inclusive()),
            payments: [{ name: t.test_item, amount_cents: 1150 }],
            change_cents: 0,
            qr: null,
            reprint: true,
        };
        await printReceipt(sample);
    },
    'drawer-open'() {
        rawDevice().write(drawerKick()).catch((error) => toast(`${t.print_failed} ${error.message || ''}`, true));
    },
    async 'refresh-catalog'() {
        await syncer.run();
        await refreshCatalog();
        toast(t.catalog_updated);
    },
    async unpair() {
        if (!confirm(t.unpair_confirm)) {
            return;
        }
        if ((await store.queued()).length > 0) {
            return toast(t.unpair_pending, true);
        }
        await store.delete('token');
        await store.delete('bootstrap');
        location.reload();
    },
    async 'sync-panel'() {
        openModal({ type: 'sync', entries: await store.queued() });
    },
    async 'sync-retry'() {
        await syncer.retryFailed();
        state.modal.entries = await store.queued();
        renderModal();
    },
    'close-modal': () => closeModal(),
};

function decrementLocalStock(lines) {
    lines.forEach((line) => {
        const item = catalogIndex.items.get(line.item_id);
        if (item?.track_inventory) {
            item.available = String(round4(Number(item.available) - Number(line.quantity)));
        }
    });
    store.set('bootstrap', state.boot);
}

// ---------------------------------------------------------------- events

root.addEventListener('click', (event) => {
    const target = event.target.closest('[data-action]');
    if (!target || target.disabled) {
        return;
    }
    const action = ACTIONS[target.dataset.action];
    if (action) {
        event.preventDefault();
        Promise.resolve(action(target)).catch((error) => toast(error.message || String(error), true));
    }
});

document.addEventListener('click', (event) => {
    if (event.target.classList?.contains('pos-modal') && state.modal?.type !== 'pin') {
        closeModal();
    }
});

root.addEventListener('input', (event) => {
    const target = event.target;
    if (target.id === 'pos-search') {
        state.query = target.value;
        renderGrid();
        return;
    }
    if (!state.modal) {
        return;
    }
    if (target.dataset.model) {
        state.modal[target.dataset.model] = target.value;
        if (state.modal.type === 'pay' && target.dataset.model === 'entry') {
            const button = document.querySelector('[data-action="pay-complete"]');
            const remaining = cartTotals().total_cents - state.modal.tenders.reduce((sum, tender) => sum + tender.amount_cents, 0);
            if (button) {
                button.disabled = !(remaining <= 0 || (parseAmountToCents(target.value) ?? 0) >= remaining || (!target.value && state.modal.tenders.length === 0));
            }
        }
        if (state.modal.type === 'close' && target.dataset.model === 'total') {
            rerenderKeepingFocus(target);
        }
    }
    if (target.dataset.refundLine !== undefined) {
        state.modal.quantities[target.dataset.refundLine] = target.value;
        rerenderKeepingFocus(target);
    }
    if (target.dataset.denomination) {
        state.modal.counts[target.dataset.denomination] = target.value;
        rerenderKeepingFocus(target);
    }
});

root.addEventListener('change', async (event) => {
    const target = event.target;
    if (target.dataset.model && state.modal) {
        state.modal[target.dataset.model] = target.value;
    }
    if (target.dataset.setting) {
        const key = target.dataset.setting;
        const value = target.type === 'checkbox' ? target.checked : target.value;
        state.printer = { ...state.printer, [key]: key === 'paper' ? (value ? Number(value) : null) : value };
        await store.set('printer', state.printer);
        rawPrinter = null;
        renderModal();
    }
});

root.addEventListener('submit', async (event) => {
    if (event.target.dataset.form !== 'open-session') {
        return;
    }
    event.preventDefault();
    const float = parseAmountToCents(event.target.elements.float.value || '0');
    if (float === null) {
        return toast(t.invalid_amount, true);
    }
    const session = { id: uuid(), opened_at: new Date().toISOString(), float_cents: float, moves: [] };
    await store.enqueue({ type: 'session_open', id: session.id, at: session.opened_at, float_cents: float });
    await store.set('session', session);
    state.session = session;
    render();
    syncer.run();
});

root.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && state.modal && state.modal.type !== 'pin') {
        closeModal();
        return;
    }
    if (event.key !== 'Enter') {
        return;
    }
    if (event.target.id === 'pos-search') {
        event.preventDefault();
        if (scan(event.target.value)) {
            event.target.value = '';
            state.query = '';
            renderGrid();
        } else {
            toast(t.not_found, true);
        }
        return;
    }
    const submit = {
        pay: 'pay-complete',
        pin: 'pin-ok',
        refund: state.modal?.receipt ? null : 'refund-find',
        line: 'line-save',
        cash: 'cash-save',
    }[state.modal?.type];
    if (submit) {
        event.preventDefault();
        if (state.modal.type === 'pay' && state.modal.entry) {
            ACTIONS['pay-add']();
            return;
        }
        document.querySelector(`[data-action="${submit}"]`)?.click();
    }
});

function rerenderKeepingFocus(input) {
    const selector = input.dataset.refundLine !== undefined
        ? `[data-refund-line="${input.dataset.refundLine}"]`
        : input.dataset.denomination ? `[data-denomination="${input.dataset.denomination}"]` : `[data-model="${input.dataset.model}"]`;
    const caret = input.selectionStart;
    renderModal();
    const next = document.querySelector(selector);
    if (next) {
        next.focus();
        try {
            next.setSelectionRange(caret, caret);
        } catch {
            // number-like inputs without selection support
        }
    }
}

start().catch((error) => {
    root.innerHTML = `<div class="pos-center"><div class="pos-card"><h2 style="margin:0">${e(t.start_failed)}</h2><p class="pos-muted">${e(error.message)}</p>
        <button class="pos-btn pos-btn--primary" data-action="reload">${e(t.retry)}</button></div></div>`;
});
