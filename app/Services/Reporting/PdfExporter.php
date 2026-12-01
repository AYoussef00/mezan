<?php

namespace App\Services\Reporting;

use App\Support\Reporting\ArabicPdfText;
use App\Support\Reporting\DomPdfFonts;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Renders a Blade view to a PDF and returns a BinaryFileResponse.
 *
 * Livewire actions can't return a plain Response whose body is raw binary —
 * the framework tries to JSON-encode it and fails on non-UTF-8 bytes. Writing
 * the PDF to a temp file and returning response()->download() avoids that
 * because Livewire forwards BinaryFileResponse directly to the client.
 */
class PdfExporter
{
    /**
     * Render a Blade view to raw PDF bytes — for attaching to emails or storing.
     *
     * @param  array<string, mixed>  $data
     */
    public function raw(string $view, array $data): string
    {
        return $this->render($view, $data);
    }

    public function download(string $view, array $data, string $filename): BinaryFileResponse
    {
        $tmp = $this->tempFile();

        try {
            if (file_put_contents($tmp, $this->render($view, $data)) === false) {
                throw new \RuntimeException('Could not write the PDF to a temporary file.');
            }
        } catch (\Throwable $e) {
            @unlink($tmp);

            throw $e;
        }

        return response()
            ->download($tmp, $filename, ['Content-Type' => 'application/pdf'])
            ->deleteFileAfterSend(true);
    }

    /**
     * Download already-rendered PDF bytes (e.g. an official-template slip from
     * FPDI rather than a Blade view) through the same Livewire-safe
     * BinaryFileResponse path as download().
     */
    public function downloadRaw(string $pdfBytes, string $filename): BinaryFileResponse
    {
        $tmp = $this->tempFile();

        if (file_put_contents($tmp, $pdfBytes) === false) {
            @unlink($tmp);

            throw new \RuntimeException('Could not write the PDF to a temporary file.');
        }

        return response()
            ->download($tmp, $filename, ['Content-Type' => 'application/pdf'])
            ->deleteFileAfterSend(true);
    }

    /** A guaranteed temp path (tempnam returning false fails loud, not later). */
    private function tempFile(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pdf-');

        if ($tmp === false) {
            throw new \RuntimeException('Could not create a temporary file for the PDF.');
        }

        return $tmp;
    }

    /**
     * Renders a Blade view to a PDF and returns it inline so the browser opens
     * its own PDF viewer (and print dialog) rather than downloading the file.
     */
    public function inline(string $view, array $data, string $filename): Response
    {
        return new Response($this->render($view, $data), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Shape Arabic text for DomPDF, load fonts safely, and return PDF bytes.
     *
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, array $data): string
    {
        DomPdfFonts::prepare();

        $rawHtml = view($view, $data)->render();
        $html = ArabicPdfText::shapeHtml($rawHtml);

        $bytes = Pdf::setOption(DomPdfFonts::runtimeOptions())
            ->loadHTML($html)
            ->output();

        // Tiny PDFs are blank pages (fonts missing or HTML emptied during Arabic shaping).
        if (strlen($bytes) < 5_000) {
            Log::error('DomPDF produced a suspiciously small PDF.', [
                'bytes' => strlen($bytes),
                'view' => $view,
                'raw_html_bytes' => strlen($rawHtml),
                'shaped_html_bytes' => strlen($html),
                'vendor_font' => DomPdfFonts::vendorFontDir().'/DejaVuSans.ttf',
                'vendor_font_readable' => is_readable(DomPdfFonts::vendorFontDir().'/DejaVuSans.ttf'),
                'registry' => storage_path('fonts/installed-fonts.json'),
                'registry_readable' => is_readable(storage_path('fonts/installed-fonts.json')),
            ]);
        }

        return $bytes;
    }
}
