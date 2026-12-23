<?php

use App\Services\Zatca\InvoiceHashCalculator;

/*
| Fixed vectors for BR-KSA-26 (XML Implementation Standard v1.2, §13.3.1):
| the PIH is SHA-256 to a binary object, then base64 of that binary object.
| The first-invoice PIH is the literal the standard gives, which is base64
| of the hex text of sha256("0"), and is never derived from the formula.
*/

const SHA256_OF_ZERO_HEX = '5feceb66ffc86f38d952786c6d696c79c2dbc239dd4e91b46729d73a27fb57e9';

/**
 * @return array<int, array{xml: string, hex: string, base64: string, legacy: string}>
 */
function pihVectors(): array
{
    $xml = fn (int $n) => '<?xml version="1.0" encoding="UTF-8"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cbc:ID>INV-'.$n.'</cbc:ID></Invoice>';

    return [
        1 => [
            'xml' => $xml(1),
            'hex' => '02b58ac9b1e09040f0345cf16ab2c439e837cbca9a733ebf83df3302e2be0a50',
            'base64' => 'ArWKybHgkEDwNFzxarLEOeg3y8qacz6/g98zAuK+ClA=',
            'legacy' => 'MDJiNThhYzliMWUwOTA0MGYwMzQ1Y2YxNmFiMmM0MzllODM3Y2JjYTlhNzMzZWJmODNkZjMzMDJlMmJlMGE1MA==',
        ],
        2 => [
            'xml' => $xml(2),
            'hex' => 'a55833a6dd9a23a09b6893ee0d7bdafd4342cb260ffdf8b00d7afbf20b2f2083',
            'base64' => 'pVgzpt2aI6CbaJPuDXva/UNCyyYP/fiwDXr78gsvIIM=',
            'legacy' => 'YTU1ODMzYTZkZDlhMjNhMDliNjg5M2VlMGQ3YmRhZmQ0MzQyY2IyNjBmZmRmOGIwMGQ3YWZiZjIwYjJmMjA4Mw==',
        ],
        3 => [
            'xml' => $xml(3),
            'hex' => 'cf693b5b75f36c9f33cad8c1f5610ba77d9e6b30c935e579ac25f272987ad656',
            'base64' => 'z2k7W3XzbJ8zytjB9WELp32eazDJNeV5rCXycph61lY=',
            'legacy' => 'Y2Y2OTNiNWI3NWYzNmM5ZjMzY2FkOGMxZjU2MTBiYTc3ZDllNmIzMGM5MzVlNTc5YWMyNWYyNzI5ODdhZDY1Ng==',
        ],
    ];
}

it('keeps the official first-invoice PIH as the literal base64 of the hex text of sha256("0")', function () {
    $hashes = new InvoiceHashCalculator;

    expect(hash('sha256', '0'))->toBe(SHA256_OF_ZERO_HEX)
        ->and(InvoiceHashCalculator::BOOTSTRAP_PIH)->toBe(base64_encode(SHA256_OF_ZERO_HEX))
        ->and(strlen(InvoiceHashCalculator::BOOTSTRAP_PIH))->toBe(88)
        ->and(InvoiceHashCalculator::BOOTSTRAP_PIH)->not->toBe(base64_encode(hash('sha256', '0', true)))
        ->and($hashes->isLegacyHexEncoded(InvoiceHashCalculator::BOOTSTRAP_PIH))->toBeFalse()
        ->and($hashes->chainHeadAsPreviousInvoiceHash(InvoiceHashCalculator::BOOTSTRAP_PIH))->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH);
});

it('hashes each vector to the exact raw digest bytes and their base64 form', function () {
    $hashes = new InvoiceHashCalculator;

    foreach (pihVectors() as $vector) {
        $raw = $hashes->rawDigest($vector['xml']);

        expect(strlen($raw))->toBe(32)
            ->and(bin2hex($raw))->toBe($vector['hex'])
            ->and($hashes->hash($vector['xml']))->toBe($vector['base64'])
            ->and(strlen($vector['base64']))->toBe(44);
    }
});

it('chains three invoices so each PIH is the previous invoice hash, base64 of the raw digest', function () {
    $hashes = new InvoiceHashCalculator;
    $vectors = pihVectors();

    $pih = [1 => InvoiceHashCalculator::BOOTSTRAP_PIH];
    $pih[2] = $hashes->previousInvoiceHashFor($hashes->hash($vectors[1]['xml']));
    $pih[3] = $hashes->previousInvoiceHashFor($hashes->hash($vectors[2]['xml']));

    expect($pih[2])->toBe('ArWKybHgkEDwNFzxarLEOeg3y8qacz6/g98zAuK+ClA=')
        ->and($pih[3])->toBe('pVgzpt2aI6CbaJPuDXva/UNCyyYP/fiwDXr78gsvIIM=')
        ->and(bin2hex((string) base64_decode($pih[2], true)))->toBe($vectors[1]['hex'])
        ->and(bin2hex((string) base64_decode($pih[3], true)))->toBe($vectors[2]['hex'])
        ->and($pih[2])->not->toBe($vectors[1]['legacy'])
        ->and($pih[3])->not->toBe($vectors[2]['legacy']);
});

it('reads a legacy base64(hex) chain head as the same digest in BR-KSA-26 form', function () {
    $hashes = new InvoiceHashCalculator;

    foreach (pihVectors() as $vector) {
        expect($hashes->isLegacyHexEncoded($vector['legacy']))->toBeTrue()
            ->and($hashes->chainHeadAsPreviousInvoiceHash($vector['legacy']))->toBe($vector['base64'])
            ->and($hashes->isLegacyHexEncoded($vector['base64']))->toBeFalse()
            ->and($hashes->chainHeadAsPreviousInvoiceHash($vector['base64']))->toBe($vector['base64']);
    }
});

it('leaves chain heads it does not recognise untouched rather than guessing', function () {
    $hashes = new InvoiceHashCalculator;
    $notHex = base64_encode(str_repeat('z', 64));

    foreach (['previous-pih', $notHex, base64_encode(str_repeat('a', 63))] as $head) {
        expect($hashes->isLegacyHexEncoded($head))->toBeFalse()
            ->and($hashes->chainHeadAsPreviousInvoiceHash($head))->toBe($head);
    }
});

it('derives a PIH only from a 32-byte SHA-256 invoice hash', function () {
    $hashes = new InvoiceHashCalculator;

    expect(fn () => $hashes->previousInvoiceHashFor(pihVectors()[1]['legacy']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $hashes->previousInvoiceHashFor('not base64!'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $hashes->previousInvoiceHashFor(InvoiceHashCalculator::BOOTSTRAP_PIH))->toThrow(InvalidArgumentException::class);
});
