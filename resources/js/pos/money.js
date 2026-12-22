// Receipt arithmetic, mirrored cent-for-cent from the server
// (TaxCalculator, InclusiveTaxSplit, TaxCode::taxFor). A receipt is printed
// before it syncs, so the device and the ledger must agree on every cent.

export function taxFor(cents, rateBasisPoints) {
    if (!rateBasisPoints) {
        return 0;
    }

    return roundHalfAwayFromZero((cents * rateBasisPoints) / 10000);
}

export function roundHalfAwayFromZero(value) {
    return Math.sign(value) * Math.round(Math.abs(value));
}

export function grossCents(quantity, unitPriceCents) {
    const scaled = BigInt(Math.round(Number(quantity) * 10000));

    return Number((scaled * BigInt(Math.trunc(unitPriceCents))) / 10000n);
}

export function inclusiveSplit(gross, rateBasisPoints) {
    if (gross === 0 || !rateBasisPoints) {
        return { net: gross, tax: 0 };
    }

    const estimatedNet = roundHalfAwayFromZero((gross * 10000) / (10000 + rateBasisPoints));
    const tax = taxFor(estimatedNet, rateBasisPoints);

    return { net: gross - tax, tax };
}

/**
 * @param {{quantity: string|number, unit_price_cents: number, discount_cents?: number}} line
 * @param {number} rateBasisPoints
 * @param {boolean} inclusive
 */
export function lineTotals(line, rateBasisPoints, inclusive) {
    const gross = grossCents(line.quantity, line.unit_price_cents);
    const discount = Math.max(0, Math.min(Math.trunc(line.discount_cents || 0), gross));
    const base = gross - discount;

    if (inclusive) {
        const { net, tax } = inclusiveSplit(base, rateBasisPoints);

        return { subtotal: net, tax, total: base, discount };
    }

    const tax = taxFor(base, rateBasisPoints);

    return { subtotal: base, tax, total: base + tax, discount };
}

/**
 * @param {Array<object>} lines
 * @param {(taxCodeId: number|null) => number} rateOf
 * @param {boolean} inclusive
 */
export function receiptTotals(lines, rateOf, inclusive) {
    let subtotal = 0;
    let tax = 0;
    let discount = 0;

    for (const line of lines) {
        const totals = lineTotals(line, rateOf(line.tax_code_id ?? null), inclusive);
        subtotal += totals.subtotal;
        tax += totals.tax;
        discount += totals.discount;
    }

    return { subtotal_cents: subtotal, tax_cents: tax, total_cents: subtotal + tax, discount_cents: discount };
}

/** A partial refund takes its share of the sold line's discount, as the server does. */
export function refundDiscount(soldDiscountCents, soldQuantity, refundQuantity) {
    if (Number(refundQuantity) === Number(soldQuantity)) {
        return soldDiscountCents;
    }

    return roundHalfAwayFromZero((soldDiscountCents * Number(refundQuantity)) / Number(soldQuantity));
}

/** Latin digits with thousands separators: easier to read at a till than Arabic-Indic. */
export function formatCents(cents) {
    const sign = cents < 0 ? '-' : '';
    const [whole, fraction] = (Math.abs(cents) / 100).toFixed(2).split('.');

    return `${sign}${whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${fraction}`;
}

export function parseAmountToCents(text) {
    const normalized = String(text ?? '')
        .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
        .replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
        .replace(/[,\s٬]/g, '')
        .replace('٫', '.');

    if (!/^\d*(\.\d{0,2})?$/.test(normalized) || normalized === '' || normalized === '.') {
        return null;
    }

    const [whole, fraction = ''] = normalized.split('.');

    return Number(whole || '0') * 100 + Number((fraction + '00').slice(0, 2));
}
