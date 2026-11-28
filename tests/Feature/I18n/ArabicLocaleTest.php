<?php

use App\Support\Locales;

it('labels Arabic in native script', function () {
    expect(Locales::label('ar'))->toBe('العربية');
});

it('treats Arabic as RTL and others as LTR', function () {
    expect(Locales::isRtl('ar'))->toBeTrue()
        ->and(Locales::dir('ar'))->toBe('rtl')
        ->and(Locales::isRtl('en'))->toBeFalse()
        ->and(Locales::dir('en'))->toBe('ltr')
        ->and(Locales::dir('fr'))->toBe('ltr');
});

it('includes Arabic among supported locales', function () {
    expect(Locales::codes())->toContain('ar')
        ->and(Locales::options())->toHaveKey('ar');
});

it('applies Arabic locale and translates System language', function () {
    Locales::apply('ar');

    expect(app()->getLocale())->toBe('ar')
        ->and(__('System language'))->toBe('لغة النظام')
        ->and(__('Dashboard'))->toBe('لوحة التحكم')
        ->and(Locales::dir())->toBe('rtl');
});
