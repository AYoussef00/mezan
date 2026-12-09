<?php

use App\Services\Zatca\TlvQrEncoder;

it('encodes and decodes the five required ZATCA TLV tags', function () {
    $encoder = new TlvQrEncoder;

    $payload = $encoder->encode([
        'seller_name' => 'MEZAN Trading',
        'vat_number' => '300000000000003',
        'timestamp' => '2026-11-28T20:00:00Z',
        'invoice_total' => '115.00',
        'vat_total' => '15.00',
    ]);

    expect($payload)->not->toBeEmpty();

    $tags = $encoder->decode($payload);

    expect($tags[1])->toBe('MEZAN Trading')
        ->and($tags[2])->toBe('300000000000003')
        ->and($tags[3])->toBe('2026-11-28T20:00:00Z')
        ->and($tags[4])->toBe('115.00')
        ->and($tags[5])->toBe('15.00')
        ->and($tags)->not->toHaveKey(6);
});

it('includes invoice hash as tag 6 when provided', function () {
    $encoder = new TlvQrEncoder;
    $hash = base64_encode(hash('sha256', 'xml', true));

    $tags = $encoder->decode($encoder->encode([
        'seller_name' => 'MEZAN',
        'vat_number' => '300000000000003',
        'timestamp' => '2026-11-28T20:00:00Z',
        'invoice_total' => '100.00',
        'vat_total' => '15.00',
        'invoice_hash' => $hash,
    ]));

    expect($tags[6])->toBe($hash);
});
