<?php

namespace App\Support\Reporting;

/**
 * DomPDF reads optional user font mappings from storage/fonts/installed-fonts.json.
 * Those entries OVERRIDE the bundled DejaVu fonts. After a deploy or volume reuse,
 * the JSON can point at missing paths — DomPDF then falls back to Helvetica, which
 * cannot paint Arabic, so invoices render as a nearly empty PDF (~1KB).
 *
 * This helper keeps the font cache directory usable and drops a broken registry
 * before any PDF is built.
 */
final class DomPdfFonts
{
    /** @var list<string> */
    private const DEJAVU_FILES = [
        'DejaVuSans.ttf',
        'DejaVuSans.ufm',
        'DejaVuSans-Bold.ttf',
        'DejaVuSans-Bold.ufm',
        'DejaVuSansMono.ttf',
        'DejaVuSansMono.ufm',
        'DejaVuSansMono-Bold.ttf',
        'DejaVuSansMono-Bold.ufm',
    ];

    private static bool $ready = false;

    public static function ensureReady(): void
    {
        if (self::$ready) {
            return;
        }

        $fontDir = storage_path('fonts');

        if (! is_dir($fontDir)) {
            @mkdir($fontDir, 0775, true);
        }

        self::purgeBrokenUserFontRegistry($fontDir);
        self::seedDejaVuFonts($fontDir);

        self::$ready = true;
    }

    /**
     * Reset the once-per-process guard (tests).
     */
    public static function reset(): void
    {
        self::$ready = false;
    }

    private static function purgeBrokenUserFontRegistry(string $fontDir): void
    {
        $registry = $fontDir.DIRECTORY_SEPARATOR.'installed-fonts.json';

        if (! is_readable($registry)) {
            return;
        }

        $raw = file_get_contents($registry);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($data)) {
            @unlink($registry);

            return;
        }

        foreach ($data as $variants) {
            if (! is_array($variants)) {
                @unlink($registry);

                return;
            }

            foreach ($variants as $variant) {
                if (! is_string($variant) || $variant === '') {
                    @unlink($registry);

                    return;
                }

                $path = basename($variant) === $variant
                    ? $fontDir.DIRECTORY_SEPARATOR.$variant
                    : $variant;

                // DomPDF stores family entries without the .ttf suffix.
                if (! is_readable($path) && ! is_readable($path.'.ttf')) {
                    @unlink($registry);

                    return;
                }
            }
        }
    }

    /**
     * Copy bundled DejaVu files into the writable font dir so Arabic PDFs keep
     * working even when a future user registry is rebuilt there.
     */
    private static function seedDejaVuFonts(string $fontDir): void
    {
        $sourceDir = base_path('vendor/dompdf/dompdf/lib/fonts');

        if (! is_dir($sourceDir)) {
            return;
        }

        foreach (self::DEJAVU_FILES as $file) {
            $target = $fontDir.DIRECTORY_SEPARATOR.$file;

            if (is_readable($target)) {
                continue;
            }

            $source = $sourceDir.DIRECTORY_SEPARATOR.$file;

            if (is_readable($source)) {
                @copy($source, $target);
            }
        }
    }
}
