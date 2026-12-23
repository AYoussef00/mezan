<?php

namespace App\Services\Zatca;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use RuntimeException;

/**
 * ZATCA invoice hash (BR-KSA-26): SHA-256 over the invoice XML after removing
 * UBLExtensions, cac:Signature, and the QR AdditionalDocumentReference, then
 * C14N, then Base64 of the raw digest.
 */
final class InvoiceHashCalculator
{
    /**
     * Official first-invoice PIH, used verbatim (BR-KSA-26). It is base64 of the
     * hex text of sha256("0"), so unlike every later PIH it is not base64 of
     * the raw digest bytes and must never be derived or converted.
     */
    public const BOOTSTRAP_PIH = 'NWZlY2ViNjZmZmM4NmYzOGQ5NTI3ODZjNmQ2OTZjNzljMmRiYzIzOWRkNGU5MWI0NjcyOWQ3M2EyN2ZiNTdlOQ==';

    public function hash(string $xml): string
    {
        return base64_encode($this->rawDigest($xml));
    }

    /**
     * PIH for the document that follows the one with this invoice hash
     * (BR-KSA-26 steps 5-6): base64 of the raw 32-byte SHA-256 digest, which
     * is the previous document's invoice hash itself.
     */
    public function previousInvoiceHashFor(string $invoiceHash): string
    {
        $raw = base64_decode($invoiceHash, true);
        if (! is_string($raw) || strlen($raw) !== 32) {
            throw new InvalidArgumentException('ZATCA invoice hash must be a base64 SHA-256 digest.');
        }

        return base64_encode($raw);
    }

    /**
     * Chain heads written before the PIH correction hold base64(hex(digest)).
     * Read them as the same digest in the BR-KSA-26 form. The bootstrap PIH
     * and any value not in that exact legacy shape are returned unchanged.
     */
    public function chainHeadAsPreviousInvoiceHash(string $head): string
    {
        return $this->isLegacyHexEncoded($head)
            ? base64_encode((string) hex2bin((string) base64_decode($head, true)))
            : $head;
    }

    /**
     * True for a base64(hex(sha256)) value other than the bootstrap PIH.
     */
    public function isLegacyHexEncoded(string $value): bool
    {
        if ($value === self::BOOTSTRAP_PIH) {
            return false;
        }

        $hex = base64_decode($value, true);

        return is_string($hex) && strlen($hex) === 64 && ctype_xdigit($hex);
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
