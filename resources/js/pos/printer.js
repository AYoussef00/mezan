// Thermal receipts. Two paths:
//   browser  an 80/58 mm HTML page through the system print dialog (or
//            silently with Chrome --kiosk-printing); works with any driver.
//   usb/serial  raw ESC/POS from Chrome. Arabic is drawn on a canvas and sent
//            as a raster image, because printer code pages shape Arabic
//            inconsistently between models; this also carries the QR and cut.

import qrcode from 'qrcode-generator';
import { formatCents } from './money.js';

export const PAPER = {
    80: { mm: 72, dots: 576 },
    58: { mm: 48, dots: 384 },
};

const ESC = 0x1b;
const GS = 0x1d;

export function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    })[char]);
}

export function qrSvg(payload, cell = 3) {
    if (!payload) {
        return '';
    }
    const qr = qrcode(0, 'M');
    qr.addData(payload, 'Byte');
    qr.make();

    return qr.createSvgTag({ cellSize: cell, margin: 0, scalable: true });
}

/**
 * @param {object} receipt  number, issued_at, kind, lines, totals, payments, change_cents, qr
 * @param {object} ctx      company, register, t (labels), cashier, copy
 */
export function receiptHtml(receipt, ctx) {
    const { company, register, t } = ctx;
    const paper = PAPER[register.paper_width] || PAPER[80];
    const refund = receipt.kind === 'refund';
    const when = new Date(receipt.issued_at).toLocaleString('en-GB', { timeZone: company.timezone, hour12: false });
    const rows = receipt.lines
        .map(
            (line) => `<tr><td class="n">${escapeHtml(line.name)}<div class="m">${line.quantity} × ${formatCents(line.unit_price_cents)}${
                line.discount_cents ? ` − ${formatCents(line.discount_cents)}` : ''
            }</div></td><td class="a">${formatCents(line.total_cents)}</td></tr>`,
        )
        .join('');
    const payments = receipt.payments
        .map((payment) => `<tr><td>${escapeHtml(payment.name)}</td><td class="a">${formatCents(payment.tendered_cents ?? payment.amount_cents)}</td></tr>`)
        .join('');

    return `<!doctype html><html dir="${ctx.dir}" lang="${ctx.lang}"><head><meta charset="utf-8"><title>${escapeHtml(receipt.number)}</title><style>
@page{size:${register.paper_width}mm auto;margin:0}
*{box-sizing:border-box}
body{margin:0;padding:2mm ${(register.paper_width - paper.mm) / 2}mm;width:${register.paper_width}mm;font:${register.paper_width === 58 ? 10 : 11.5}px/1.35 "IBM Plex Sans Arabic","Noto Sans Arabic",Tahoma,sans-serif;color:#000}
h1{font-size:1.35em;margin:0;text-align:center}
.c{text-align:center}.m{font-size:.85em;color:#000}
table{width:100%;border-collapse:collapse}td{vertical-align:top;padding:1px 0}
.a{text-align:end;white-space:nowrap;font-variant-numeric:tabular-nums;padding-inline-start:4px}
hr{border:0;border-top:1px dashed #000;margin:4px 0}
.big td{font-size:1.25em;font-weight:700}
.qr{width:${register.paper_width === 58 ? 30 : 36}mm;margin:6px auto 2px}
.qr svg{width:100%;height:auto;display:block}
.copy{border:1px solid #000;text-align:center;font-weight:700;margin-bottom:4px}
</style></head><body>
${receipt.reprint ? `<div class="copy">${escapeHtml(t.copy)}</div>` : ''}
${company.logo_url && ctx.showLogo ? `<div class="c"><img src="${escapeHtml(company.logo_url)}" style="max-height:16mm;max-width:60%"></div>` : ''}
<h1>${escapeHtml(company.brand || company.name)}</h1>
${company.brand && company.brand !== company.name ? `<div class="c">${escapeHtml(company.name)}</div>` : ''}
${company.address.map((line) => `<div class="c m">${escapeHtml(line)}</div>`).join('')}
${company.vat_number ? `<div class="c">${escapeHtml(t.vat_number)}: <bdi>${escapeHtml(company.vat_number)}</bdi></div>` : ''}
<div class="c" style="font-weight:700;margin-top:3px">${escapeHtml(refund ? t.credit_note : t.simplified_invoice)}</div>
<hr>
<table>
<tr><td>${escapeHtml(t.number)}</td><td class="a"><bdi>${escapeHtml(receipt.number)}</bdi></td></tr>
${refund && receipt.refund_of_number ? `<tr><td>${escapeHtml(t.refund_of)}</td><td class="a"><bdi>${escapeHtml(receipt.refund_of_number)}</bdi></td></tr>` : ''}
<tr><td>${escapeHtml(t.date)}</td><td class="a"><bdi>${escapeHtml(when)}</bdi></td></tr>
<tr><td>${escapeHtml(t.cashier)}</td><td class="a">${escapeHtml(ctx.cashier)} · ${escapeHtml(register.code)}</td></tr>
</table>
<hr><table>${rows}</table><hr>
<table>
<tr><td>${escapeHtml(t.subtotal)}</td><td class="a">${formatCents(receipt.totals.subtotal_cents)}</td></tr>
<tr><td>${escapeHtml(t.vat)}</td><td class="a">${formatCents(receipt.totals.tax_cents)}</td></tr>
<tr class="big"><td>${escapeHtml(refund ? t.refund_total : t.total)}</td><td class="a">${formatCents(receipt.totals.total_cents)} ${escapeHtml(company.currency)}</td></tr>
</table><hr>
<table>${payments}${receipt.change_cents ? `<tr><td>${escapeHtml(t.change)}</td><td class="a">${formatCents(receipt.change_cents)}</td></tr>` : ''}</table>
${receipt.qr ? `<div class="qr">${qrSvg(receipt.qr)}</div>` : ''}
${register.receipt_footer ? `<div class="c m" style="white-space:pre-line">${escapeHtml(register.receipt_footer)}</div>` : ''}
<div class="c m">${escapeHtml(t.thanks)}</div>
</body></html>`;
}

/** A two-column thermal slip for X/Z reports. */
export function slipHtml(title, rows, ctx) {
    const { company, register } = ctx;
    const paper = PAPER[register.paper_width] || PAPER[80];

    return `<!doctype html><html dir="${ctx.dir}" lang="${ctx.lang}"><head><meta charset="utf-8"><title>${escapeHtml(title)}</title><style>
@page{size:${register.paper_width}mm auto;margin:0}
body{margin:0;padding:2mm ${(register.paper_width - paper.mm) / 2}mm;width:${register.paper_width}mm;font:11px/1.4 "IBM Plex Sans Arabic","Noto Sans Arabic",Tahoma,sans-serif;color:#000}
h1{font-size:15px;text-align:center;margin:0 0 2px}.c{text-align:center}
table{width:100%;border-collapse:collapse}td{padding:2px 0;border-bottom:1px dotted #000}
td:last-child{text-align:end;white-space:nowrap;font-variant-numeric:tabular-nums}
</style></head><body>
<h1>${escapeHtml(title)}</h1>
<div class="c">${escapeHtml(company.brand || company.name)}</div>
<div class="c">${escapeHtml(register.name)} · ${escapeHtml(register.code)} · ${escapeHtml(ctx.cashier)}</div>
<div class="c">${escapeHtml(new Date().toLocaleString('en-GB', { timeZone: company.timezone, hour12: false }))}</div>
<table>${rows.map(([label, value]) => `<tr><td>${escapeHtml(label)}</td><td>${escapeHtml(value)}</td></tr>`).join('')}</table>
</body></html>`;
}

/** Print an HTML document through a hidden frame, then remove the frame. */
export function printHtml(html) {
    return new Promise((resolve) => {
        const frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:fixed;inset-inline-end:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
        frame.srcdoc = html;
        frame.onload = () => {
            const win = frame.contentWindow;
            const done = () => {
                setTimeout(() => frame.remove(), 500);
                resolve();
            };
            win.addEventListener('afterprint', done, { once: true });
            Promise.all(Array.from(win.document.images).map((img) => (img.complete ? null : new Promise((r) => { img.onload = img.onerror = r; }))))
                .then(() => win.document.fonts?.ready)
                .then(() => {
                    win.focus();
                    win.print();
                    setTimeout(done, 60000);
                });
        };
        document.body.appendChild(frame);
    });
}

/**
 * Draw the receipt onto a canvas the printer's width in dots. Canvas text
 * shaping handles Arabic joining and bidi, which ESC/POS fonts do not.
 */
export async function receiptCanvas(receipt, ctx) {
    const { company, register, t } = ctx;
    const width = (PAPER[register.paper_width] || PAPER[80]).dots;
    const scale = width / 576;
    const size = Math.round(24 * scale);
    const family = '"IBM Plex Sans Arabic","Noto Sans Arabic",Tahoma,sans-serif';
    const rtl = ctx.dir === 'rtl';
    const ops = [];
    let y = 0;
    const gap = Math.round(6 * scale);

    const text = (value, { align = 'center', bold = false, big = false } = {}) => {
        const font = `${bold ? '700' : '400'} ${big ? Math.round(size * 1.35) : size}px ${family}`;
        ops.push({ kind: 'text', value: String(value), align, font, y });
        y += Math.round((big ? size * 1.35 : size) * 1.35);
    };
    const pair = (left, right, { bold = false, big = false } = {}) => {
        const font = `${bold ? '700' : '400'} ${big ? Math.round(size * 1.25) : size}px ${family}`;
        ops.push({ kind: 'pair', start: String(left), end: String(right), font, y });
        y += Math.round((big ? size * 1.25 : size) * 1.35);
    };
    const rule = () => {
        ops.push({ kind: 'rule', y: y + gap / 2 });
        y += gap * 2;
    };

    if (receipt.reprint) {
        text(t.copy, { bold: true });
    }
    text(company.brand || company.name, { bold: true, big: true });
    company.address.forEach((line) => text(line));
    if (company.vat_number) {
        text(`${t.vat_number}: ${company.vat_number}`);
    }
    text(receipt.kind === 'refund' ? t.credit_note : t.simplified_invoice, { bold: true });
    rule();
    pair(t.number, receipt.number);
    if (receipt.kind === 'refund' && receipt.refund_of_number) {
        pair(t.refund_of, receipt.refund_of_number);
    }
    pair(t.date, new Date(receipt.issued_at).toLocaleString('en-GB', { timeZone: company.timezone, hour12: false }));
    pair(t.cashier, `${ctx.cashier} · ${register.code}`);
    rule();
    receipt.lines.forEach((line) => {
        pair(line.name, formatCents(line.total_cents));
        text(`${line.quantity} × ${formatCents(line.unit_price_cents)}${line.discount_cents ? ` − ${formatCents(line.discount_cents)}` : ''}`, { align: 'start' });
    });
    rule();
    pair(t.subtotal, formatCents(receipt.totals.subtotal_cents));
    pair(t.vat, formatCents(receipt.totals.tax_cents));
    pair(receipt.kind === 'refund' ? t.refund_total : t.total, `${formatCents(receipt.totals.total_cents)} ${company.currency}`, { bold: true, big: true });
    rule();
    receipt.payments.forEach((payment) => pair(payment.name, formatCents(payment.tendered_cents ?? payment.amount_cents)));
    if (receipt.change_cents) {
        pair(t.change, formatCents(receipt.change_cents));
    }

    let qr = null;
    if (receipt.qr) {
        qr = qrcode(0, 'M');
        qr.addData(receipt.qr, 'Byte');
        qr.make();
        const cell = Math.max(2, Math.floor((width * 0.5) / qr.getModuleCount()));
        ops.push({ kind: 'qr', y: y + gap, cell });
        y += qr.getModuleCount() * cell + gap * 3;
    }
    if (register.receipt_footer) {
        String(register.receipt_footer).split('\n').forEach((line) => text(line));
    }
    text(t.thanks);
    y += gap * 4;

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = Math.ceil(y);
    const g = canvas.getContext('2d');
    await document.fonts?.ready;
    g.fillStyle = '#fff';
    g.fillRect(0, 0, canvas.width, canvas.height);
    g.fillStyle = '#000';
    g.textBaseline = 'top';
    g.direction = rtl ? 'rtl' : 'ltr';
    const startX = rtl ? width - 4 : 4;
    const endX = rtl ? 4 : width - 4;

    for (const op of ops) {
        if (op.kind === 'rule') {
            g.fillRect(0, op.y, width, Math.max(1, Math.round(2 * scale)));
        } else if (op.kind === 'qr') {
            const total = qr.getModuleCount() * op.cell;
            const x0 = Math.round((width - total) / 2);
            for (let row = 0; row < qr.getModuleCount(); row++) {
                for (let col = 0; col < qr.getModuleCount(); col++) {
                    if (qr.isDark(row, col)) {
                        g.fillRect(x0 + col * op.cell, op.y + row * op.cell, op.cell, op.cell);
                    }
                }
            }
        } else if (op.kind === 'text') {
            g.font = op.font;
            g.textAlign = op.align === 'center' ? 'center' : 'start';
            g.fillText(op.value, op.align === 'center' ? width / 2 : startX, op.y, width - 8);
        } else {
            g.font = op.font;
            g.textAlign = 'start';
            const endWidth = g.measureText(op.end).width;
            g.fillText(op.start, startX, op.y, width - endWidth - 24);
            g.textAlign = 'end';
            g.fillText(op.end, endX, op.y);
        }
    }

    return canvas;
}

/** ESC/POS bytes: init, raster image in bands, feed, partial cut, optional drawer kick. */
export function escposFromCanvas(canvas, { cut = true, drawer = false } = {}) {
    const g = canvas.getContext('2d');
    const { width, height } = canvas;
    const bytesPerRow = Math.ceil(width / 8);
    const pixels = g.getImageData(0, 0, width, height).data;
    const chunks = [Uint8Array.of(ESC, 0x40)];

    if (drawer) {
        chunks.push(drawerKick());
    }

    for (let top = 0; top < height; top += 128) {
        const rows = Math.min(128, height - top);
        const band = new Uint8Array(8 + bytesPerRow * rows);
        band.set([GS, 0x76, 0x30, 0x00, bytesPerRow & 0xff, bytesPerRow >> 8, rows & 0xff, rows >> 8]);
        for (let y = 0; y < rows; y++) {
            for (let x = 0; x < width; x++) {
                const i = ((top + y) * width + x) * 4;
                const luminance = 0.299 * pixels[i] + 0.587 * pixels[i + 1] + 0.114 * pixels[i + 2];
                if (luminance < 160) {
                    band[8 + y * bytesPerRow + (x >> 3)] |= 0x80 >> (x & 7);
                }
            }
        }
        chunks.push(band);
    }

    chunks.push(Uint8Array.of(ESC, 0x64, 0x04));
    if (cut) {
        chunks.push(Uint8Array.of(GS, 0x56, 0x42, 0x00));
    }

    return concat(chunks);
}

export function drawerKick() {
    return Uint8Array.of(ESC, 0x70, 0x00, 0x19, 0xfa);
}

function concat(chunks) {
    const out = new Uint8Array(chunks.reduce((sum, chunk) => sum + chunk.length, 0));
    let offset = 0;
    for (const chunk of chunks) {
        out.set(chunk, offset);
        offset += chunk.length;
    }

    return out;
}

/** A raw printer connection over WebUSB or Web Serial, remembered by the browser. */
export class RawPrinter {
    constructor(mode, baudRate = 9600) {
        this.mode = mode;
        this.baudRate = baudRate;
        this.device = null;
        this.endpoint = null;
        this.port = null;
    }

    static supported(mode) {
        return mode === 'usb' ? 'usb' in navigator : mode === 'serial' ? 'serial' in navigator : false;
    }

    async connect(prompt = false) {
        if (this.mode === 'usb') {
            const known = await navigator.usb.getDevices();
            this.device = known[0] || (prompt ? await navigator.usb.requestDevice({ filters: [] }) : null);
            if (!this.device) {
                return false;
            }
            await this.device.open();
            if (!this.device.configuration) {
                await this.device.selectConfiguration(1);
            }
            for (const iface of this.device.configuration.interfaces) {
                const alternate = iface.alternates[0];
                const out = alternate.endpoints.find((endpoint) => endpoint.direction === 'out' && endpoint.type === 'bulk');
                if (out) {
                    await this.device.claimInterface(iface.interfaceNumber);
                    this.endpoint = out.endpointNumber;
                    return true;
                }
            }
            throw new Error('No bulk OUT endpoint');
        }

        const known = await navigator.serial.getPorts();
        this.port = known[0] || (prompt ? await navigator.serial.requestPort() : null);
        if (!this.port) {
            return false;
        }
        if (!this.port.writable) {
            await this.port.open({ baudRate: this.baudRate });
        }

        return true;
    }

    async write(bytes) {
        if (!(this.device || this.port) && !(await this.connect(false))) {
            throw new Error('Printer not connected');
        }

        if (this.mode === 'usb') {
            for (let offset = 0; offset < bytes.length; offset += 16384) {
                await this.device.transferOut(this.endpoint, bytes.slice(offset, offset + 16384));
            }
            return;
        }

        const writer = this.port.writable.getWriter();
        try {
            await writer.write(bytes);
        } finally {
            writer.releaseLock();
        }
    }
}
