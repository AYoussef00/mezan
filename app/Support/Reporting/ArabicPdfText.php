<?php

namespace App\Support\Reporting;

use ArPHP\I18N\Arabic;

/**
 * DomPDF draws text left-to-right and does not shape Arabic joining forms, so
 * Arabic comes out reversed and disconnected. Ar-PHP's utf8Glyphs() converts
 * each run into presentation-form glyphs in visual order that DomPDF can paint.
 *
 * HTML shaping intentionally avoids DOMDocument: on some production libxml/PHP
 * builds, loadHTML/saveHTML corrupts or empties UTF-8 bodies and DomPDF then
 * emits a ~1KB blank page even when DejaVu fonts are present.
 */
final class ArabicPdfText
{
    private const ARABIC = '/\p{Arabic}/u';

    /**
     * Soft wrap length for Ar-PHP's line splitter. DomPDF still wraps visually;
     * a large value avoids mid-phrase newlines inside table cells.
     */
    private const MAX_CHARS = 600;

    public static function shapeHtml(string $html): string
    {
        if ($html === '' || ! preg_match(self::ARABIC, $html)) {
            return $html;
        }

        $arabic = new Arabic;

        // Leave <style>/<script> blocks untouched; shape text between tags only.
        $parts = preg_split(
            '/(<(?:style|script)\b[^>]*>.*?<\/(?:style|script)>)/is',
            $html,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        if ($parts === false) {
            return $html;
        }

        $out = '';

        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }

            // Captured style/script blocks sit in odd indexes when the split
            // pattern matches; also detect by tag prefix for safety.
            if (preg_match('/^<(?:style|script)\b/i', $part) === 1) {
                $out .= $part;

                continue;
            }

            $out .= preg_replace_callback(
                '/>([^<]+)</u',
                function (array $m) use ($arabic): string {
                    $text = $m[1];

                    if ($text === '' || ! preg_match(self::ARABIC, $text)) {
                        return $m[0];
                    }

                    return '>'.self::shape($text, $arabic).'<';
                },
                $part
            ) ?? $part;
        }

        // If shaping somehow destroyed the markup, fall back to the original.
        if ($out === '' || ! str_contains($out, '<')) {
            return $html;
        }

        return $out;
    }

    public static function shape(string $text, ?Arabic $arabic = null): string
    {
        if ($text === '' || ! preg_match(self::ARABIC, $text)) {
            return $text;
        }

        $arabic ??= new Arabic;

        // Wrap Western number runs in LRI…PDI so Ar-PHP's BiDi does not reverse
        // amounts next to Arabic currency (ر.س97,520.00 → 00.520,97…).
        $protected = preg_replace(
            '/(\d{1,3}(?:,\d{3})*(?:\.\d+)?|\d+(?:\.\d+)?)/u',
            "\u{2066}$1\u{2069}",
            $text
        ) ?? $text;

        // Ar-PHP 7 still calls ord() on multi-byte UTF-8 codepoints.
        $level = error_reporting();
        error_reporting($level & ~E_DEPRECATED);

        try {
            $shaped = $arabic->utf8Glyphs($protected, self::MAX_CHARS, false, false);
        } finally {
            error_reporting($level);
        }

        return str_replace(
            ["\u{2066}", "\u{2069}", "\u{202A}", "\u{202B}", "\u{202C}", "\u{200E}", "\u{200F}"],
            '',
            $shaped
        );
    }
}
