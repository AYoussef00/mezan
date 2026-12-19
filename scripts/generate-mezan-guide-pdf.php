<?php

/**
 * Print the Arabic beginner guide to docs/guides/mezan.pdf.
 *
 * Usage:
 *   php scripts/generate-mezan-guide-pdf.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$html = $root.'/docs/guides/mezan.html';
$out = $root.'/docs/guides/mezan.pdf';

$chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
if (! is_file($chrome)) {
    fwrite(STDERR, "Google Chrome is required to print the Arabic guide.\n");
    exit(1);
}

if (! is_file($html)) {
    fwrite(STDERR, "Missing {$html}\n");
    exit(1);
}

$command = sprintf(
    '%s --headless --disable-gpu --no-pdf-header-footer --print-to-pdf=%s %s',
    escapeshellarg($chrome),
    escapeshellarg($out),
    escapeshellarg('file://'.$html),
);

passthru($command, $status);

if ($status !== 0 || ! is_file($out)) {
    fwrite(STDERR, "Failed to write {$out}\n");
    exit(1);
}

echo $out.PHP_EOL;
echo filesize($out).PHP_EOL;
