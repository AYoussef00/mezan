<?php

use App\Support\Reporting\ArabicPdfText;

it('leaves latin-only text unchanged', function () {
    expect(ArabicPdfText::shape('Acme Corp EST-000002'))->toBe('Acme Corp EST-000002');
});

it('shapes arabic into connected presentation forms', function () {
    $source = 'شركة بصمة';
    $shaped = ArabicPdfText::shape($source);

    expect($shaped)->not->toBe($source)
        ->and($shaped)->not->toContain('ش') // isolated letter form replaced
        ->and(preg_match('/\p{Arabic}/u', $shaped))->toBe(1);
});

it('keeps western amounts intact next to an arabic currency symbol', function () {
    $shaped = ArabicPdfText::shape('ر.س97,520.00');

    expect($shaped)->toContain('97,520.00')
        ->and($shaped)->not->toContain('00.520,97');
});

it('shapes arabic text nodes inside html without touching tags or attributes', function () {
    $html = '<div class="company-name" data-name="شركة">شركة بصمة</div><img src="data:image/png;base64,abc">';
    $out = ArabicPdfText::shapeHtml($html);

    expect($out)->toContain('class="company-name"')
        ->and($out)->toContain('data-name="شركة"')
        ->and($out)->toContain('data:image/png;base64,abc')
        ->and($out)->not->toContain('>شركة بصمة<');
});

it('returns html unchanged when there is no arabic', function () {
    $html = '<p>Hello ESTIMATE</p>';

    expect(ArabicPdfText::shapeHtml($html))->toBe($html);
});
