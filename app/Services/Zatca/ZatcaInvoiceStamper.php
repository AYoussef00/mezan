<?php

namespace App\Services\Zatca;

use DOMDocument;
use DOMXPath;

/**
 * Signs UBL XML (XAdES), builds the phase-2 TLV QR, and embeds the QR reference.
 */
final class ZatcaInvoiceStamper
{
    public function __construct(
        private readonly XadesInvoiceSigner $signer,
        private readonly TlvQrEncoder $qr,
    ) {}

    /**
     * @param  array{seller_name: string, vat_number: string, timestamp: string, invoice_total: string, vat_total: string}  $qrFields
     * @return array{xml: string, invoice_hash: string, qr: string, signature_value: string}
     */
    public function stamp(string $unsignedXml, string $privateKeyPem, string $certificatePem, array $qrFields, bool $simplified): array
    {
        $signed = $this->signer->sign($unsignedXml, $privateKeyPem, $certificatePem);

        $qr = $this->qr->encode($qrFields + [
            'invoice_hash' => $signed['invoice_hash'],
            'signature' => $signed['signature_value'],
            'public_key' => $this->publicKeyDer($certificatePem),
            'certificate_signature' => $simplified ? $this->certificateSignature($certificatePem) : null,
        ]);

        return [
            'xml' => $this->embedQrReference($signed['xml'], $qr),
            'invoice_hash' => $signed['invoice_hash'],
            'qr' => $qr,
            'signature_value' => $signed['signature_value'],
        ];
    }

    /**
     * QR tag 8: DER-encoded SubjectPublicKeyInfo of the signing certificate.
     */
    public function publicKeyDer(string $certificatePem): ?string
    {
        $public = openssl_pkey_get_public($certificatePem);
        if ($public === false) {
            return null;
        }

        $pem = (string) (openssl_pkey_get_details($public)['key'] ?? '');
        $body = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $pem) ?? '';
        $der = base64_decode($body, true);

        return is_string($der) && $der !== '' ? $der : null;
    }

    /**
     * QR tag 9 (simplified only): the CA's signature over the certificate, raw DER bytes.
     */
    public function certificateSignature(string $certificatePem): ?string
    {
        $body = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $certificatePem) ?? '';
        $der = base64_decode($body, true);
        if (! is_string($der) || $der === '') {
            return null;
        }

        // Certificate ::= SEQUENCE { tbsCertificate, signatureAlgorithm, signatureValue BIT STRING }
        $offset = 0;
        $this->readHeader($der, $offset);
        foreach ([0, 1] as $_) {
            [, $length] = $this->readHeader($der, $offset);
            $offset += $length;
        }

        [$tag, $length] = $this->readHeader($der, $offset);
        if ($tag !== 0x03 || $length < 2) {
            return null;
        }

        // Skip the BIT STRING "unused bits" byte.
        return substr($der, $offset + 1, $length - 1);
    }

    public function embedQrReference(string $xml, string $qrPayload): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;
        if (! @$doc->loadXML($xml) || $doc->documentElement === null) {
            return $xml;
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        foreach (iterator_to_array($xpath->query("//cac:AdditionalDocumentReference[cbc:ID='QR']") ?: []) as $existing) {
            $existing->parentNode?->removeChild($existing);
        }

        $qrRef = $doc->createElement('cac:AdditionalDocumentReference');
        $qrRef->appendChild($doc->createElement('cbc:ID', 'QR'));
        $attach = $doc->createElement('cac:Attachment');
        $embedded = $doc->createElement('cbc:EmbeddedDocumentBinaryObject', $qrPayload);
        $embedded->setAttribute('mimeCode', 'text/plain');
        $attach->appendChild($embedded);
        $qrRef->appendChild($attach);

        $anchor = $xpath->query('//cac:Signature')->item(0) ?? $xpath->query('//cac:AccountingSupplierParty')->item(0);
        if ($anchor !== null) {
            $doc->documentElement->insertBefore($qrRef, $anchor);
        } else {
            $doc->documentElement->appendChild($qrRef);
        }

        return $doc->saveXML() ?: $xml;
    }

    /**
     * @return array{0: int, 1: int} tag and content length; $offset moves to the content start
     */
    private function readHeader(string $der, int &$offset): array
    {
        $tag = ord($der[$offset] ?? "\0");
        $length = ord($der[$offset + 1] ?? "\0");
        $offset += 2;

        if ($length & 0x80) {
            $bytes = $length & 0x7F;
            $length = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $length = ($length << 8) | ord($der[$offset + $i] ?? "\0");
            }
            $offset += $bytes;
        }

        return [$tag, $length];
    }
}
