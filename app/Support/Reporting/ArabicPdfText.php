<?php

namespace App\Support\Reporting;

use ArPHP\I18N\Arabic;
use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;

/**
 * DomPDF draws text left-to-right and does not shape Arabic joining forms, so
 * Arabic comes out reversed and disconnected. Ar-PHP's utf8Glyphs() converts
 * each run into presentation-form glyphs in visual order that DomPDF can paint.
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

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        $loaded = $dom->loadHTML(
            '<?xml encoding="UTF-8">'.$html,
            LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return $html;
        }

        $arabic = new Arabic;
        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('//text()') ?: [] as $node) {
            if (! $node instanceof DOMText) {
                continue;
            }

            $value = $node->nodeValue;
            if ($value === null || $value === '' || ! preg_match(self::ARABIC, $value)) {
                continue;
            }

            $parent = $node->parentNode;
            if ($parent instanceof DOMElement && in_array(strtolower($parent->nodeName), ['script', 'style'], true)) {
                continue;
            }

            $node->nodeValue = self::shape($value, $arabic);
        }

        $out = $dom->saveHTML();

        return $out === false ? $html : $out;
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
