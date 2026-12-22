// ZATCA simplified-invoice QR (TLV tags 1-5), byte-identical to the
// server's TlvQrEncoder so the QR printed offline is the one the ledger keeps.

const encoder = new TextEncoder();

export function tlv(fields) {
    const values = [
        fields.seller_name,
        fields.vat_number,
        fields.timestamp,
        fields.invoice_total,
        fields.vat_total,
    ];
    const parts = [];

    values.forEach((value, index) => {
        const bytes = encoder.encode(String(value ?? ''));
        if (bytes.length > 255) {
            throw new RangeError(`TLV tag ${index + 1} exceeds 255 bytes`);
        }
        parts.push(index + 1, bytes.length, ...bytes);
    });

    return toBase64(Uint8Array.from(parts));
}

export function decodeTlv(base64) {
    const bytes = fromBase64(base64);
    const tags = {};
    const decoder = new TextDecoder();
    let offset = 0;

    while (offset + 2 <= bytes.length) {
        const tag = bytes[offset];
        const length = bytes[offset + 1];
        offset += 2;
        tags[tag] = decoder.decode(bytes.slice(offset, offset + length));
        offset += length;
    }

    return tags;
}

/** Local wall-clock time with a Z suffix, the format the server's QR uses. */
export function qrTimestamp(date, timeZone = 'Asia/Riyadh') {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', {
            timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        })
            .formatToParts(date)
            .map((part) => [part.type, part.value]),
    );

    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}:${parts.second}Z`;
}

export function receiptQr(company, receipt) {
    if (!company.vat_number || String(company.vat_number).length !== 15) {
        return null;
    }

    return tlv({
        seller_name: company.name,
        vat_number: company.vat_number,
        timestamp: qrTimestamp(new Date(receipt.issued_at), company.timezone),
        invoice_total: (receipt.totals.total_cents / 100).toFixed(2),
        vat_total: (receipt.totals.tax_cents / 100).toFixed(2),
    });
}

function toBase64(bytes) {
    let binary = '';
    bytes.forEach((byte) => {
        binary += String.fromCharCode(byte);
    });

    return btoa(binary);
}

function fromBase64(base64) {
    return Uint8Array.from(atob(base64), (char) => char.charCodeAt(0));
}
