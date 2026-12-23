<?php

namespace App\Services\Zatca;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Embeds a ZATCA-oriented enveloped XAdES-BES (ECDSA-SHA256) stamp into UBL XML.
 *
 * The structure follows the Security Features Implementation Standard and the
 * simplified/standard SDK sample layout: UBLExtensions + cac:Signature + QR ref.
 * Digests use PHP C14N 1.0 (practically equivalent for these documents).
 */
final class XadesInvoiceSigner
{
    public function __construct(
        private readonly InvoiceHashCalculator $hashes = new InvoiceHashCalculator,
    ) {}

    /**
     * @return array{
     *     xml: string,
     *     invoice_hash: string,
     *     raw_digest: string,
     *     signature_value: string,
     *     certificate_base64: string
     * }
     */
    public function sign(string $unsignedXml, string $privateKeyPem, string $certificatePem): array
    {
        $certBase64 = $this->certificateBody($certificatePem);
        $certDer = base64_decode($certBase64, true);
        if ($certDer === false || $certDer === '') {
            throw new RuntimeException('ZATCA certificate PEM is invalid.');
        }

        $privateKey = openssl_pkey_get_private($privateKeyPem);
        if ($privateKey === false) {
            throw new RuntimeException('ZATCA private key is invalid.');
        }

        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;
        if (! @$doc->loadXML($unsignedXml)) {
            throw new RuntimeException('Unable to parse unsigned ZATCA invoice XML.');
        }

        $invoice = $doc->documentElement;
        if ($invoice === null || $invoice->localName !== 'Invoice') {
            throw new RuntimeException('ZATCA XML root must be Invoice.');
        }

        // Ensure extension namespaces on the root.
        $invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ext', 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2');
        $invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sig', 'urn:oasis:names:specification:ubl:schema:xsd:CommonSignatureComponents-2');
        $invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sac', 'urn:oasis:names:specification:ubl:schema:xsd:SignatureAggregateComponents-2');
        $invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sbc', 'urn:oasis:names:specification:ubl:schema:xsd:SignatureBasicComponents-2');
        $invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ds', 'http://www.w3.org/2000/09/xmldsig#');
        $invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xades', 'http://uri.etsi.org/01903/v1.3.2#');

        $this->stripExistingStamp($doc);

        $rawDigest = $this->hashes->rawDigest($doc->saveXML() ?: $unsignedXml);
        $invoiceHash = base64_encode($rawDigest);

        $signingTime = Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z');
        $signedPropsId = 'xadesSignedProperties';
        $signatureId = 'signature';
        // ZATCA digests for the certificate and SignedProperties are base64(hex(sha256)).
        $certDigest = base64_encode(hash('sha256', $certBase64));
        [$issuerName, $serialNumber] = $this->certificateIssuerSerial($certificatePem);

        $signedPropsXml = $this->signedPropertiesXml($signedPropsId, $signatureId, $signingTime, $certDigest, $issuerName, $serialNumber);
        $signedPropsDigest = base64_encode(hash('sha256', $signedPropsXml));

        $signedInfoXml = $this->signedInfoXml($invoiceHash, $signedPropsDigest, $signedPropsId);
        $signedInfoCanonical = $this->canonicalizeFragment($signedInfoXml);
        $signatureValue = $this->ecdsaSign($privateKey, $signedInfoCanonical);

        $extensions = $this->buildExtensions($doc, $signedInfoXml, $signatureValue, $certBase64, $signedPropsXml, $signatureId);
        $invoice->insertBefore($extensions, $invoice->firstChild);

        // QR placeholder node (populated by caller after encoding TLV). Leave empty ID=QR for hash exclusion later.
        // Signature reference (cac:Signature) after document references / before supplier typically;
        // ZATCA samples place it after QR AdditionalDocumentReference.
        $signatureRef = $doc->createElement('cac:Signature');
        $this->appendText($doc, $signatureRef, 'cbc:ID', 'urn:oasis:names:specification:ubl:signature:Invoice');
        $this->appendText($doc, $signatureRef, 'cbc:SignatureMethod', 'urn:oasis:names:specification:ubl:dsig:enveloped:xades');

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $supplier = $xpath->query('//cac:AccountingSupplierParty')->item(0);
        if ($supplier !== null) {
            $invoice->insertBefore($signatureRef, $supplier);
        } else {
            $invoice->appendChild($signatureRef);
        }

        $xml = $doc->saveXML();
        if ($xml === false) {
            throw new RuntimeException('Unable to serialize signed ZATCA invoice XML.');
        }

        return [
            'xml' => $xml,
            'invoice_hash' => $invoiceHash,
            'raw_digest' => $rawDigest,
            'signature_value' => $signatureValue,
            'certificate_base64' => $certBase64,
        ];
    }

    private function stripExistingStamp(DOMDocument $doc): void
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('ext', 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2');
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        foreach ([
            '//ext:UBLExtensions',
            '//cac:Signature',
            "//cac:AdditionalDocumentReference[cbc:ID='QR']",
        ] as $query) {
            foreach (iterator_to_array($xpath->query($query) ?: []) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
    }

    private function buildExtensions(
        DOMDocument $doc,
        string $signedInfoXml,
        string $signatureValue,
        string $certBase64,
        string $signedPropsXml,
        string $signatureId,
    ): DOMElement {
        $extensions = $doc->createElement('ext:UBLExtensions');
        $extension = $doc->createElement('ext:UBLExtension');
        $this->appendText($doc, $extension, 'ext:ExtensionURI', 'urn:oasis:names:specification:ubl:dsig:enveloped:xades');
        $content = $doc->createElement('ext:ExtensionContent');

        $fragment = <<<XML
<sig:UBLDocumentSignatures xmlns:sig="urn:oasis:names:specification:ubl:schema:xsd:CommonSignatureComponents-2" xmlns:sac="urn:oasis:names:specification:ubl:schema:xsd:SignatureAggregateComponents-2" xmlns:sbc="urn:oasis:names:specification:ubl:schema:xsd:SignatureBasicComponents-2" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" xmlns:xades="http://uri.etsi.org/01903/v1.3.2#">
  <sac:SignatureInformation>
    <cbc:ID xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">urn:oasis:names:specification:ubl:signature:1</cbc:ID>
    <sbc:ReferencedSignatureID>urn:oasis:names:specification:ubl:signature:Invoice</sbc:ReferencedSignatureID>
    <ds:Signature Id="{$signatureId}">
      {$signedInfoXml}
      <ds:SignatureValue>{$signatureValue}</ds:SignatureValue>
      <ds:KeyInfo>
        <ds:X509Data>
          <ds:X509Certificate>{$certBase64}</ds:X509Certificate>
        </ds:X509Data>
      </ds:KeyInfo>
      <ds:Object>
        <xades:QualifyingProperties Target="#{$signatureId}">
          {$signedPropsXml}
        </xades:QualifyingProperties>
      </ds:Object>
    </ds:Signature>
  </sac:SignatureInformation>
</sig:UBLDocumentSignatures>
XML;

        $tmp = new DOMDocument;
        $tmp->loadXML($fragment);
        $imported = $doc->importNode($tmp->documentElement, true);
        $content->appendChild($imported);
        $extension->appendChild($content);
        $extensions->appendChild($extension);

        return $extensions;
    }

    private function signedInfoXml(string $invoiceHash, string $signedPropsDigest, string $signedPropsId): string
    {
        return <<<XML
<ds:SignedInfo xmlns:ds="http://www.w3.org/2000/09/xmldsig#">
  <ds:CanonicalizationMethod Algorithm="http://www.w3.org/2006/12/xml-c14n11"/>
  <ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#ecdsa-sha256"/>
  <ds:Reference Id="invoiceSignedData" URI="">
    <ds:Transforms>
      <ds:Transform Algorithm="http://www.w3.org/TR/1999/REC-xpath-19991116">
        <ds:XPath>not(//ancestor-or-self::ext:UBLExtensions)</ds:XPath>
      </ds:Transform>
      <ds:Transform Algorithm="http://www.w3.org/TR/1999/REC-xpath-19991116">
        <ds:XPath>not(//ancestor-or-self::cac:Signature)</ds:XPath>
      </ds:Transform>
      <ds:Transform Algorithm="http://www.w3.org/TR/1999/REC-xpath-19991116">
        <ds:XPath>not(//ancestor-or-self::cac:AdditionalDocumentReference[cbc:ID='QR'])</ds:XPath>
      </ds:Transform>
      <ds:Transform Algorithm="http://www.w3.org/2006/12/xml-c14n11"/>
    </ds:Transforms>
    <ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/>
    <ds:DigestValue>{$invoiceHash}</ds:DigestValue>
  </ds:Reference>
  <ds:Reference Type="http://uri.etsi.org/01903#SignedProperties" URI="#{$signedPropsId}">
    <ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/>
    <ds:DigestValue>{$signedPropsDigest}</ds:DigestValue>
  </ds:Reference>
</ds:SignedInfo>
XML;
    }

    private function signedPropertiesXml(
        string $signedPropsId,
        string $signatureId,
        string $signingTime,
        string $certDigest,
        string $issuerName,
        string $serialNumber,
    ): string {
        $issuer = htmlspecialchars($issuerName, ENT_XML1 | ENT_COMPAT, 'UTF-8');

        return <<<XML
<xades:SignedProperties xmlns:xades="http://uri.etsi.org/01903/v1.3.2#" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" Id="{$signedPropsId}">
  <xades:SignedSignatureProperties>
    <xades:SigningTime>{$signingTime}</xades:SigningTime>
    <xades:SigningCertificate>
      <xades:Cert>
        <xades:CertDigest>
          <ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/>
          <ds:DigestValue>{$certDigest}</ds:DigestValue>
        </xades:CertDigest>
        <xades:IssuerSerial>
          <ds:X509IssuerName>{$issuer}</ds:X509IssuerName>
          <ds:X509SerialNumber>{$serialNumber}</ds:X509SerialNumber>
        </xades:IssuerSerial>
      </xades:Cert>
    </xades:SigningCertificate>
  </xades:SignedSignatureProperties>
</xades:SignedProperties>
XML;
    }

    private function canonicalizeFragment(string $xml): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;
        $doc->loadXML($xml);
        $canonical = $doc->C14N(false, false);
        if ($canonical === false) {
            throw new RuntimeException('Unable to canonicalize SignedInfo for ZATCA.');
        }

        return $canonical;
    }

    private function ecdsaSign(\OpenSSLAsymmetricKey $privateKey, string $data): string
    {
        $signature = '';
        $ok = openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (! $ok) {
            throw new RuntimeException('Unable to ECDSA-sign ZATCA SignedInfo.');
        }

        // openssl_sign for EC returns DER; ZATCA expects Base64 of DER SignatureValue.
        return base64_encode($signature);
    }

    private function certificateBody(string $pem): string
    {
        $body = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem) ?? '';

        if ($body === '') {
            throw new RuntimeException('ZATCA certificate PEM has no body.');
        }

        return $body;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function certificateIssuerSerial(string $pem): array
    {
        $parsed = openssl_x509_parse($pem);
        if ($parsed === false) {
            return ['CN=ZATCA', '1'];
        }

        // Most specific RDN first, e.g. "CN=PEZEINVOICESCA1-CA, DC=extgazt, DC=gov, DC=local".
        $parts = [];
        foreach ((array) ($parsed['issuer'] ?? []) as $key => $values) {
            foreach ((array) $values as $value) {
                $parts[] = $key.'='.$value;
            }
        }
        $parts = array_reverse($parts);

        $hex = (string) ($parsed['serialNumberHex'] ?? '');
        $serial = $hex !== '' ? $this->hexToDecimal($hex) : (string) ($parsed['serialNumber'] ?? '1');

        return [$parts !== [] ? implode(', ', $parts) : 'CN=ZATCA', $serial];
    }

    /**
     * X509SerialNumber must be a decimal integer; serials exceed 64 bits.
     */
    private function hexToDecimal(string $hex): string
    {
        $decimal = '0';
        foreach (str_split(strtoupper(ltrim($hex, '0')) ?: '0') as $digit) {
            $carry = hexdec($digit);
            $result = '';
            for ($i = strlen($decimal) - 1; $i >= 0; $i--) {
                $value = ((int) $decimal[$i]) * 16 + $carry;
                $result = ($value % 10).$result;
                $carry = intdiv($value, 10);
            }
            while ($carry > 0) {
                $result = ($carry % 10).$result;
                $carry = intdiv($carry, 10);
            }
            $decimal = ltrim($result, '0') ?: '0';
        }

        return $decimal;
    }

    private function appendText(DOMDocument $doc, DOMElement $parent, string $name, string $value): void
    {
        $el = $doc->createElement($name, htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
        $parent->appendChild($el);
    }
}
