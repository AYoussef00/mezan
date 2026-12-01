<?php

use App\Support\Reporting\ArabicPdfText;
use App\Support\Reporting\DomPdfFonts;
use Barryvdh\DomPDF\Facade\Pdf;

beforeEach(function () {
    DomPdfFonts::reset();
});

it('purges a user font registry that points at missing files', function () {
    $dir = storage_path('fonts');
    if (! is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $registry = $dir.'/installed-fonts.json';
    file_put_contents($registry, json_encode([
        'dejavu sans' => [
            'normal' => 'MissingDejaVuSans',
        ],
    ]));

    DomPdfFonts::ensureReady();

    expect(file_exists($registry))->toBeFalse()
        ->and(is_readable($dir.'/DejaVuSans.ttf'))->toBeTrue();
});

it('renders arabic text larger than a blank helvetica pdf', function () {
    DomPdfFonts::ensureReady();

    $shaped = ArabicPdfText::shape('شركة بصمة للأعمال الإدارية');
    $html = '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:16px}</style></head><body><p>'.$shaped.'</p><p>INV-000033</p></body></html>';

    $bytes = Pdf::loadHTML($html)->setOption(['defaultFont' => 'DejaVu Sans'])->output();

    // Helvetica + Arabic collapses to ~1KB with no visible glyphs.
    expect(strlen($bytes))->toBeGreaterThan(50_000)
        ->and(substr($bytes, 0, 5))->toBe('%PDF-');
});
