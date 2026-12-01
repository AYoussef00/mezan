<?php

namespace App\Support\Reporting;

/**
 * DomPDF reads optional user font mappings from storage/fonts/installed-fonts.json.
 * Those entries OVERRIDE the bundled DejaVu fonts. On production (persistent
 * storage volume + FrankenPHP workers) a stale registry makes DomPDF fall back
 * to Helvetica, which cannot paint Arabic — invoices open as a blank white page.
 *
 * Call {@see prepare()} before every PDF render: wipe the registry, ensure a
 * writable metrics cache, and rebuild the Dompdf container binding so workers
 * never reuse a FontMetrics table loaded from a bad registry.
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

    /**
     * Absolute path to DomPDF's bundled font files (read-only in containers).
     */
    public static function vendorFontDir(): string
    {
        return base_path('vendor/dompdf/dompdf/lib/fonts');
    }

    /**
     * Writable cache for .ufm.json metrics (persistent volume).
     */
    public static function cacheDir(): string
    {
        return storage_path('fonts');
    }

    /**
     * Prepare font dirs and drop any cached Dompdf instance for this request.
     */
    public static function prepare(): void
    {
        $cacheDir = self::cacheDir();

        if (! is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }

        // Always drop the user registry so bundled DejaVu wins. A "valid-looking"
        // JSON that overrides DejaVu with missing/empty files causes blank PDFs.
        @unlink($cacheDir.DIRECTORY_SEPARATOR.'installed-fonts.json');

        self::seedDejaVuFonts($cacheDir);
        self::assertDejaVuAvailable();

        // FrankenPHP / long-lived workers keep the Dompdf singleton (and its
        // FontMetrics table) across requests — force a clean instance.
        if (function_exists('app') && app()->bound('dompdf')) {
            app()->forgetInstance('dompdf');
            app()->forgetInstance('dompdf.wrapper');
            app()->forgetInstance('dompdf.options');
        }
    }

    /**
     * Options that must win over config/dompdf.php defaults for Arabic PDFs.
     *
     * @return array<string, mixed>
     */
    public static function runtimeOptions(): array
    {
        return [
            'defaultFont' => 'DejaVu Sans',
            // Read TTFs from the package (always present after composer install).
            'fontDir' => self::vendorFontDir(),
            // Write metric caches to the writable volume — never override fonts.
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
        // No process-wide memo anymore; kept for existing tests.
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

            // Re-copy when missing, empty, or truncated vs the vendor original.
            if (! is_readable($target) || (filesize($target) ?: 0) < $sourceSize) {
                @copy($source, $target);
            }
        }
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
