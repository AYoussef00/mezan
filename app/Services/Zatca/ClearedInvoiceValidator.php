<?php

namespace App\Services\Zatca;

use DOMDocument;
use DOMXPath;
use Throwable;

/**
 * Checks that the cleared XML ZATCA returns is the document that was sent,
 * now carrying ZATCA's stamp and QR.
 *
 * The comparison is semantic, never byte-for-byte: the identifying fields
 * must match the signed original and the BR-KSA-26 invoice hash recomputed
 * from the cleared XML must equal the hash that was submitted. The stamp and
 * QR sit in the parts the hash excludes, so ZATCA may replace them freely.
 */
final class ClearedInvoiceValidator
{
    private const NS = [
        'inv' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
        'ds' => 'http://www.w3.org/2000/09/xmldsig#',
    ];

    private const FIELDS = [
        'ID' => '/inv:Invoice/cbc:ID',
        'UUID' => '/inv:Invoice/cbc:UUID',
        'IssueDate' => '/inv:Invoice/cbc:IssueDate',
        'IssueTime' => '/inv:Invoice/cbc:IssueTime',
        'InvoiceTypeCode' => '/inv:Invoice/cbc:InvoiceTypeCode',
        'InvoiceTypeCode@name' => '/inv:Invoice/cbc:InvoiceTypeCode/@name',
        'ICV' => "/inv:Invoice/cac:AdditionalDocumentReference[cbc:ID='ICV']/cbc:UUID",
        'PIH' => "/inv:Invoice/cac:AdditionalDocumentReference[cbc:ID='PIH']/cac:Attachment/cbc:EmbeddedDocumentBinaryObject",
    ];

    public function __construct(private readonly InvoiceHashCalculator $hashes) {}

    /**
     * Returns the decoded cleared XML, or the reason it cannot be accepted.
     *
     * @return array{xml: string|null, problem: string|null}
     */
    public function validate(?string $clearedInvoiceBase64, string $signedXml, string $submittedInvoiceHash): array
    {
        if ($clearedInvoiceBase64 === null || trim($clearedInvoiceBase64) === '') {
            return $this->problem('clearedInvoice is missing from the clearance response.');
        }

        $xml = base64_decode($clearedInvoiceBase64, true);
        if (! is_string($xml) || trim($xml) === '') {
            return $this->problem('clearedInvoice is not valid base64.');
        }

        $cleared = $this->xpath($xml);
        if ($cleared === null) {
            return $this->problem('clearedInvoice is not a well-formed UBL Invoice document.');
        }

        $signed = $this->xpath($signedXml);
        if ($signed === null) {
            return $this->problem('The signed original could not be read for comparison.');
        }

        foreach (self::FIELDS as $field => $path) {
            $expected = $this->value($signed, $path);
            if ($expected === '' && in_array($field, ['ID', 'UUID', 'ICV', 'PIH'], true)) {
                return $this->problem("The signed original has no {$field}.");
            }
            if ($this->value($cleared, $path) !== $expected) {
                return $this->problem("clearedInvoice {$field} does not match the submitted document.");
            }
        }

        if ($this->value($cleared, "/inv:Invoice/cac:AdditionalDocumentReference[cbc:ID='QR']/cac:Attachment/cbc:EmbeddedDocumentBinaryObject") === '') {
            return $this->problem('clearedInvoice carries no QR code.');
        }

        if ($this->value($cleared, '//ds:Signature/ds:SignatureValue') === '') {
            return $this->problem('clearedInvoice carries no cryptographic stamp.');
        }

        try {
            $hash = $this->hashes->hash($xml);
        } catch (Throwable) {
            return $this->problem('clearedInvoice could not be hashed.');
        }

        if (! hash_equals($submittedInvoiceHash, $hash)) {
            return $this->problem('clearedInvoice hash does not match the submitted invoice hash.');
        }

        return ['xml' => $xml, 'problem' => null];
    }

    private function xpath(string $xml): ?DOMXPath
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        if (! @$doc->loadXML($xml, LIBXML_NONET)) {
            return null;
        }

        $root = $doc->documentElement;
        if ($root === null || $root->localName !== 'Invoice' || $root->namespaceURI !== self::NS['inv']) {
            return null;
        }

        $xpath = new DOMXPath($doc);
        foreach (self::NS as $prefix => $uri) {
            $xpath->registerNamespace($prefix, $uri);
        }

        return $xpath;
    }

    private function value(DOMXPath $xpath, string $path): string
    {
        $nodes = $xpath->query($path);

        return $nodes !== false && $nodes->length > 0 ? trim((string) $nodes->item(0)?->textContent) : '';
    }

    /**
     * @return array{xml: null, problem: string}
     */
    private function problem(string $reason): array
    {
        return ['xml' => null, 'problem' => $reason];
    }
}
