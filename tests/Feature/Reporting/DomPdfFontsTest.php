<?php

use App\Support\Reporting\ArabicPdfText;
use App\Support\Reporting\DomPdfFonts;
use Barryvdh\DomPDF\Facade\Pdf;

it('replaces a broken user font registry with vendor dejavu paths', function () {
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

    DomPdfFonts::prepare();

    $data = json_decode((string) file_get_contents($registry), true);

    expect($data['dejavu sans']['normal'])->toEndWith('/DejaVuSans')
        ->and(is_readable($data['dejavu sans']['normal'].'.ttf'))->toBeTrue()
        ->and(is_readable(DomPdfFonts::vendorFontDir().'/DejaVuSans.ttf'))->toBeTrue();
});

it('renders arabic text larger than a blank helvetica pdf', function () {
    DomPdfFonts::prepare();

    $shaped = ArabicPdfText::shape('شركة بصمة للأعمال الإدارية');
    $html = '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:16px}</style></head><body><p>'.$shaped.'</p><p>INV-000033</p></body></html>';

    $bytes = Pdf::setOption(DomPdfFonts::runtimeOptions())->loadHTML($html)->output();

    // Helvetica + Arabic collapses to ~1KB with no visible glyphs.
    expect(strlen($bytes))->toBeGreaterThan(50_000)
        ->and(substr($bytes, 0, 5))->toBe('%PDF-');
});

it('recovers when storage fonts override dejavu with empty files', function () {
    $dir = storage_path('fonts');
    if (! is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    file_put_contents($dir.'/installed-fonts.json', json_encode([
        'dejavu sans' => ['normal' => 'DejaVuSans', 'bold' => 'DejaVuSans-Bold'],
    ]));
    file_put_contents($dir.'/DejaVuSans.ttf', '');
    file_put_contents($dir.'/DejaVuSans-Bold.ttf', '');

    DomPdfFonts::prepare();

    $shaped = ArabicPdfText::shape('فاتورة INV-000001');
    $html = '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:16px}</style></head><body><p>'.$shaped.'</p></body></html>';
    $bytes = Pdf::setOption(DomPdfFonts::runtimeOptions())->loadHTML($html)->output();

    $data = json_decode((string) file_get_contents($dir.'/installed-fonts.json'), true);

    expect($data['dejavu sans']['normal'])->toEndWith('/DejaVuSans')
        ->and(strlen($bytes))->toBeGreaterThan(50_000);
});
