<?php

namespace App\Services\Zatca;

use TCPDF2DBarcode;

/**
 * Renders a ZATCA TLV payload as a PNG data-URI for DomPDF invoices.
 */
final class QrImageEncoder
{
    public function dataUri(string $tlvBase64, int $moduleSize = 4): ?string
    {
        if ($tlvBase64 === '') {
            return null;
        }

        if (! class_exists(TCPDF2DBarcode::class)) {
            return null;
        }

        $barcode = new TCPDF2DBarcode($tlvBase64, 'QRCODE,M');
        $png = $barcode->getBarcodePngData($moduleSize, $moduleSize, [0, 0, 0]);

        if (! is_string($png) || $png === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
