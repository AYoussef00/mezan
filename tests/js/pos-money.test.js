import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    formatCents,
    grossCents,
    inclusiveSplit,
    lineTotals,
    parseAmountToCents,
    receiptTotals,
    refundDiscount,
    taxFor,
} from '../../resources/js/pos/money.js';
import { decodeTlv, qrTimestamp, receiptQr, tlv } from '../../resources/js/pos/zatca.js';

// [gross, rate bp, net, tax, taxFor(gross)] from InclusiveTaxSplit::split and TaxCode::taxFor.
const SERVER = [
    [1, 1500, 1, 0, 0], [7, 1500, 6, 1, 1], [99, 1500, 86, 13, 15], [115, 1500, 100, 15, 17],
    [1150, 1500, 1000, 150, 173], [2300, 1500, 2000, 300, 345], [1999, 1500, 1738, 261, 300],
    [12345, 1500, 10735, 1610, 1852], [100001, 1500, 86957, 13044, 15000], [333333, 1500, 289855, 43478, 50000],
    [1, 500, 1, 0, 0], [7, 500, 7, 0, 0], [99, 500, 94, 5, 5], [115, 500, 109, 6, 6],
    [1150, 500, 1095, 55, 58], [2300, 500, 2190, 110, 115], [1999, 500, 1904, 95, 100],
    [12345, 500, 11757, 588, 617], [100001, 500, 95239, 4762, 5000], [333333, 500, 317460, 15873, 16667],
    [1, 1250, 1, 0, 0], [7, 1250, 6, 1, 1], [99, 1250, 88, 11, 12], [115, 1250, 102, 13, 14],
    [1150, 1250, 1022, 128, 144], [2300, 1250, 2044, 256, 288], [1999, 1250, 1777, 222, 250],
    [12345, 1250, 10973, 1372, 1543], [100001, 1250, 88890, 11111, 12500], [333333, 1250, 296296, 37037, 41667],
];

test('inclusive split and tax match the server cent for cent', () => {
    for (const [gross, rate, net, tax, exclusiveTax] of SERVER) {
        assert.deepEqual(inclusiveSplit(gross, rate), { net, tax }, `split ${gross} @ ${rate}`);
        assert.equal(taxFor(gross, rate), exclusiveTax, `taxFor ${gross} @ ${rate}`);
    }
});

test('gross truncates fractional quantities like the server', () => {
    assert.equal(grossCents('2', 1150), 2300);
    assert.equal(grossCents('0.333', 1000), 333);
    assert.equal(grossCents('1.5', 999), 1498);
});

test('line and receipt totals: inclusive keeps the shelf price as the total', () => {
    const line = { quantity: '2', unit_price_cents: 1150, discount_cents: 0 };
    assert.deepEqual(lineTotals(line, 1500, true), { subtotal: 2000, tax: 300, total: 2300, discount: 0 });
    assert.deepEqual(lineTotals(line, 1500, false), { subtotal: 2300, tax: 345, total: 2645, discount: 0 });

    const totals = receiptTotals(
        [line, { quantity: '1', unit_price_cents: 500, discount_cents: 100, tax_code_id: 9 }],
        (id) => (id === 9 ? 0 : 1500),
        true,
    );
    assert.deepEqual(totals, { subtotal_cents: 2400, tax_cents: 300, total_cents: 2700, discount_cents: 100 });
});

test('a discount never exceeds the line', () => {
    assert.equal(lineTotals({ quantity: '1', unit_price_cents: 500, discount_cents: 900 }, 1500, true).total, 0);
});

test('partial refunds take their share of the discount', () => {
    assert.equal(refundDiscount(300, '3', '3'), 300);
    assert.equal(refundDiscount(100, '3', '1'), 33);
    assert.equal(refundDiscount(250, '2', '1'), 125);
});

test('amounts accept Arabic-Indic digits and reject junk', () => {
    assert.equal(parseAmountToCents('١٢٫٥'), 1250);
    assert.equal(parseAmountToCents('1,234.5'), 123450);
    assert.equal(parseAmountToCents('7'), 700);
    assert.equal(parseAmountToCents('1.234'), null);
    assert.equal(parseAmountToCents('abc'), null);
    assert.equal(formatCents(123450), '1,234.50');
    assert.equal(formatCents(-5), '-0.05');
});

test('the ZATCA QR is byte-identical to the server encoder', () => {
    const fields = {
        seller_name: 'مقهى الميزان',
        vat_number: '300000000000003',
        timestamp: '2026-12-21T09:05:00Z',
        invoice_total: '23.00',
        vat_total: '3.00',
    };
    const server = 'ARfZhdmC2YfZiSDYp9mE2YXZitiy2KfZhgIPMzAwMDAwMDAwMDAwMDAzAxQyMDI2LTEyLTIxVDA5OjA1OjAwWgQFMjMuMDAFBDMuMDA=';

    assert.equal(tlv(fields), server);
    assert.deepEqual(decodeTlv(server), { 1: fields.seller_name, 2: fields.vat_number, 3: fields.timestamp, 4: '23.00', 5: '3.00' });
});

test('the QR timestamp is Riyadh wall-clock time', () => {
    assert.equal(qrTimestamp(new Date('2026-12-21T06:05:00Z'), 'Asia/Riyadh'), '2026-12-21T09:05:00Z');
});

test('no QR without a 15-digit VAT number', () => {
    const receipt = { issued_at: '2026-12-21T06:05:00Z', totals: { total_cents: 2300, tax_cents: 300 } };
    assert.equal(receiptQr({ name: 'X', vat_number: null, timezone: 'Asia/Riyadh' }, receipt), null);
    assert.equal(receiptQr({ name: 'X', vat_number: '123', timezone: 'Asia/Riyadh' }, receipt), null);
    assert.ok(receiptQr({ name: 'X', vat_number: '300000000000003', timezone: 'Asia/Riyadh' }, receipt));
});
