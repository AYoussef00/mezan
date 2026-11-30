<?php

namespace App\Services\Zatca;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * ZATCA invoice hash (BR-KSA-26): SHA-256 over the invoice XML after removing
 * UBLExtensions, cac:Signature, and the QR AdditionalDocumentReference, then
 * C14N, then Base64 of the raw digest.
 */
final class InvoiceHashCalculator
{
    /**
     * Official first-invoice PIH: base64(hex(sha256("0"))).
     */
    public const BOOTSTRAP_PIH = 'NWZlY2ViNjZmZmM4NmYzOGQ5NTI3ODZjNmQ2OTZjNzljMmRiYzIzOWRkNGU5MWI0NjcyOWQ3M2EyN2ZiNTdlOQ==';

    public function hash(string $xml): string
    {
        return base64_encode($this->rawDigest($xml));
    }

    /**
     * PIH encoding used when chaining to the next invoice: base64(hex(digest)).
     */
    public function previousInvoiceHashFromDigest(string $rawDigest): string
    {
        return base64_encode(bin2hex($rawDigest));
    }

    public function rawDigest(string $xml): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        if (! @$doc->loadXML($xml)) {
            throw new RuntimeException('Unable to parse invoice XML for ZATCA hashing.');
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('ext', 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2');
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        $remove = array_merge(
            iterator_to_array($xpath->query('//ext:UBLExtensions') ?: []),
            iterator_to_array($xpath->query('//cac:Signature') ?: []),
            iterator_to_array($xpath->query("//cac:AdditionalDocumentReference[cbc:ID='QR']") ?: []),
        );

        foreach ($remove as $node) {
            $node->parentNode?->removeChild($node);
        }

        $canonical = $doc->C14N(false, false);
        if ($canonical === false) {
            throw new RuntimeException('Unable to canonicalize invoice XML for ZATCA hashing.');
        }

        return hash('sha256', $canonical, true);
    }
}
