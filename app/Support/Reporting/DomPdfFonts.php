<?php

namespace App\Support\Reporting;

/**
 * DomPDF optional user font mappings in storage/fonts/installed-fonts.json
 * OVERRIDE bundled DejaVu. A stale registry (or pointing fontDir at the
 * read-only vendor tree) makes DomPDF fall back to Helvetica → blank Arabic
 * PDFs, or fatals when it cannot write metrics.
 *
 * {@see prepare()} clears bad state and registers DejaVu with absolute paths
 * to the vendor TTFs while keeping fontDir/fontCache on the writable volume.
 */
final class DomPdfFonts
{
    /** @var list<string> */
    private const DEJAVU_FILES = [
        'DejaVuSans.ttf',
        'DejaVuSans.ufm',
        'DejaVuSans-Bold.ttf',
        'DejaVuSans-Bold.ufm',
        'DejaVuSans-Oblique.ttf',
        'DejaVuSans-Oblique.ufm',
        'DejaVuSans-BoldOblique.ttf',
        'DejaVuSans-BoldOblique.ufm',
        'DejaVuSansMono.ttf',
        'DejaVuSansMono.ufm',
        'DejaVuSansMono-Bold.ttf',
        'DejaVuSansMono-Bold.ufm',
        'DejaVuSansMono-Oblique.ttf',
        'DejaVuSansMono-Oblique.ufm',
        'DejaVuSansMono-BoldOblique.ttf',
        'DejaVuSansMono-BoldOblique.ufm',
    ];

    public static function vendorFontDir(): string
    {
        return base_path('vendor/dompdf/dompdf/lib/fonts');
    }

    public static function cacheDir(): string
    {
        return storage_path('fonts');
    }

    public static function prepare(): void
    {
        $cacheDir = self::cacheDir();
        $vendorDir = self::vendorFontDir();

        if (! is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }

        // Never keep a user registry that can override DejaVu with missing files.
        @unlink($cacheDir.DIRECTORY_SEPARATOR.'installed-fonts.json');
        // If a previous attempt pointed fontDir at vendor, drop a registry there too.
        @unlink($vendorDir.DIRECTORY_SEPARATOR.'installed-fonts.json');

        foreach (glob($cacheDir.DIRECTORY_SEPARATOR.'*.ufm.json') ?: [] as $stale) {
            @unlink($stale);
        }

        self::seedDejaVuFonts($cacheDir);
        self::assertDejaVuAvailable();
        self::writeVendorPathRegistry($cacheDir, $vendorDir);

        if (function_exists('app') && app()->bound('dompdf')) {
            app()->forgetInstance('dompdf');
            app()->forgetInstance('dompdf.wrapper');
            app()->forgetInstance('dompdf.options');
        }
    }

    /**
     * Keep fontDir on the writable storage volume (DomPDF may write caches /
     * registries there). Do NOT point fontDir at vendor — it is often read-only
     * on production and causes a 500 when DomPDF tries to save font data.
     *
     * @return array<string, mixed>
     */
    public static function runtimeOptions(): array
    {
        return [
            'defaultFont' => 'DejaVu Sans',
            'fontDir' => self::cacheDir(),
            'fontCache' => self::cacheDir(),
        ];
    }

    /**
     * @deprecated Use {@see prepare()}
     */
    public static function ensureReady(): void
    {
        self::prepare();
    }

    public static function reset(): void
    {
        // Kept for tests; prepare() is idempotent per request.
    }

    private static function seedDejaVuFonts(string $cacheDir): void
    {
        $sourceDir = self::vendorFontDir();

        if (! is_dir($sourceDir)) {
            return;
        }

        foreach (self::DEJAVU_FILES as $file) {
            $source = $sourceDir.DIRECTORY_SEPARATOR.$file;

            if (! is_readable($source)) {
                continue;
            }

            $target = $cacheDir.DIRECTORY_SEPARATOR.$file;
            $sourceSize = filesize($source) ?: 0;

            if (! is_readable($target) || (filesize($target) ?: 0) < $sourceSize) {
                @copy($source, $target);
            }
        }
    }

    /**
     * Register DejaVu with absolute vendor paths so userFonts override cannot
     * point at empty/missing basenames under storage/fonts.
     */
    private static function writeVendorPathRegistry(string $cacheDir, string $vendorDir): void
    {
        // Only require the faces every invoice uses. Oblique files are optional
        // on slim vendor trees — requiring them previously skipped the registry
        // entirely and DomPDF fell back to Helvetica (blank Arabic PDFs).
        $families = [
            'dejavu sans' => [
                'normal' => $vendorDir.'/DejaVuSans',
                'bold' => $vendorDir.'/DejaVuSans-Bold',
            ],
            'dejavu sans mono' => [
                'normal' => $vendorDir.'/DejaVuSansMono',
                'bold' => $vendorDir.'/DejaVuSansMono-Bold',
            ],
        ];

        foreach (['DejaVuSans-Oblique', 'DejaVuSans-BoldOblique'] as $optional) {
            if (is_readable($vendorDir.'/'.$optional.'.ttf')) {
                $key = str_contains($optional, 'Bold') ? 'bold_italic' : 'italic';
                $families['dejavu sans'][$key] = $vendorDir.'/'.$optional;
            }
        }

        foreach (['DejaVuSansMono-Oblique', 'DejaVuSansMono-BoldOblique'] as $optional) {
            if (is_readable($vendorDir.'/'.$optional.'.ttf')) {
                $key = str_contains($optional, 'Bold') ? 'bold_italic' : 'italic';
                $families['dejavu sans mono'][$key] = $vendorDir.'/'.$optional;
            }
        }

        foreach ($families as $variants) {
            foreach ($variants as $path) {
                if (! is_readable($path.'.ttf')) {
                    return;
                }
            }
        }

        @file_put_contents(
            $cacheDir.DIRECTORY_SEPARATOR.'installed-fonts.json',
            json_encode($families, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    private static function assertDejaVuAvailable(): void
    {
        $path = self::vendorFontDir().DIRECTORY_SEPARATOR.'DejaVuSans.ttf';

        if (! is_readable($path) || (filesize($path) ?: 0) < 100_000) {
            throw new \RuntimeException(
                'DomPDF DejaVu Sans font is missing. Run composer install so vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf is present.'
            );
        }
    }
}
