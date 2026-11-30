<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaDocumentType;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Invoice;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Builds ZATCA-oriented UBL 2.1 Invoice XML for simplified (B2C) or standard (B2B).
 * Unsigned XML is produced here; {@see XadesInvoiceSigner} stamps it when credentials exist.
 */
final class UblInvoiceBuilder
{
    public function build(
        Invoice $invoice,
        ZatcaCompanySettings $settings,
        ZatcaDocumentType $docType,
        int $icv,
        string $previousHash,
    ): string {
        $invoice->loadMissing('lines.taxCode', 'contact', 'company');

        $uuid = (string) ($invoice->uuid ?: Str::uuid());
        $issueDate = Carbon::parse($invoice->invoice_date)->format('Y-m-d');
        $issueTime = ($invoice->posted_at ? Carbon::parse($invoice->posted_at) : now())
            ->timezone($invoice->company->timezone ?: 'Asia/Riyadh')
            ->format('H:i:s');

        $currency = $invoice->currency_code ?: $invoice->company->currency_code ?: 'SAR';

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        $root = $dom->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $dom->appendChild($root);

        $this->append($dom, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($dom, $root, 'cbc:ID', (string) $invoice->invoice_no);
        $this->append($dom, $root, 'cbc:UUID', $uuid);
        $this->append($dom, $root, 'cbc:IssueDate', $issueDate);
        $this->append($dom, $root, 'cbc:IssueTime', $issueTime);
        $this->append($dom, $root, 'cbc:InvoiceTypeCode', $docType->ublTypeCode(), ['name' => $docType->transactionCode()]);
        $this->append($dom, $root, 'cbc:DocumentCurrencyCode', $currency);
        $this->append($dom, $root, 'cbc:TaxCurrencyCode', $currency);

        $this->appendHashChainRefs($dom, $root, $icv, $previousHash);

        $root->appendChild($this->supplierParty($dom, $invoice->company, $settings));
        $root->appendChild($this->customerParty($dom, $invoice->contact, $docType));

        $taxTotal = $dom->createElement('cac:TaxTotal');
        $this->append($dom, $taxTotal, 'cbc:TaxAmount', $this->money($invoice->tax_cents), ['currencyID' => $currency]);
        $subtotal = $dom->createElement('cac:TaxSubtotal');
        $this->append($dom, $subtotal, 'cbc:TaxableAmount', $this->money($invoice->subtotal_cents), ['currencyID' => $currency]);
        $this->append($dom, $subtotal, 'cbc:TaxAmount', $this->money($invoice->tax_cents), ['currencyID' => $currency]);
        $category = $dom->createElement('cac:TaxCategory');
        $rate = $this->dominantTaxRate($invoice);
        $this->append($dom, $category, 'cbc:ID', $rate > 0 ? 'S' : 'Z');
        $this->append($dom, $category, 'cbc:Percent', number_format($rate, 2, '.', ''));
        $catScheme = $dom->createElement('cac:TaxScheme');
        $this->append($dom, $catScheme, 'cbc:ID', 'VAT');
        $category->appendChild($catScheme);
        $subtotal->appendChild($category);
        $taxTotal->appendChild($subtotal);
        $root->appendChild($taxTotal);

        $legalMonetary = $dom->createElement('cac:LegalMonetaryTotal');
        $this->append($dom, $legalMonetary, 'cbc:LineExtensionAmount', $this->money($invoice->subtotal_cents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:TaxExclusiveAmount', $this->money($invoice->subtotal_cents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:TaxInclusiveAmount', $this->money($invoice->total_cents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:PayableAmount', $this->money($invoice->total_cents), ['currencyID' => $currency]);
        $root->appendChild($legalMonetary);

        foreach ($invoice->lines as $index => $line) {
            $invoiceLine = $dom->createElement('cac:InvoiceLine');
            $this->append($dom, $invoiceLine, 'cbc:ID', (string) ($index + 1));
            $this->append($dom, $invoiceLine, 'cbc:InvoicedQuantity', number_format((float) $line->quantity, 6, '.', ''), ['unitCode' => 'PCE']);
            $this->append($dom, $invoiceLine, 'cbc:LineExtensionAmount', $this->money((int) $line->line_subtotal_cents), ['currencyID' => $currency]);

            $lineTax = $dom->createElement('cac:TaxTotal');
            $this->append($dom, $lineTax, 'cbc:TaxAmount', $this->money((int) $line->line_tax_cents), ['currencyID' => $currency]);
            $this->append($dom, $lineTax, 'cbc:RoundingAmount', $this->money((int) $line->line_total_cents), ['currencyID' => $currency]);
            $invoiceLine->appendChild($lineTax);

            $item = $dom->createElement('cac:Item');
            $this->append($dom, $item, 'cbc:Name', (string) ($line->description ?: 'Item'));
            $classified = $dom->createElement('cac:ClassifiedTaxCategory');
            $lineRate = (float) ($line->taxCode?->rate ?? $rate);
            $this->append($dom, $classified, 'cbc:ID', $lineRate > 0 ? 'S' : 'Z');
            $this->append($dom, $classified, 'cbc:Percent', number_format($lineRate, 2, '.', ''));
            $itemScheme = $dom->createElement('cac:TaxScheme');
            $this->append($dom, $itemScheme, 'cbc:ID', 'VAT');
            $classified->appendChild($itemScheme);
            $item->appendChild($classified);
            $invoiceLine->appendChild($item);

            $price = $dom->createElement('cac:Price');
            $this->append($dom, $price, 'cbc:PriceAmount', $this->money((int) $line->unit_price_cents), ['currencyID' => $currency]);
            $invoiceLine->appendChild($price);

            $root->appendChild($invoiceLine);
        }

        return (string) $dom->saveXML();
    }

    /**
     * Builds a ZATCA credit note (UBL type code 381) with an optional billing
     * reference back to the source invoice.
     */
    public function buildCreditNote(
        CreditMemo $memo,
        ZatcaCompanySettings $settings,
        ZatcaDocumentType $docType,
        int $icv,
        string $previousHash,
    ): string {
        $memo->loadMissing('lines.taxCode', 'contact', 'company', 'sourceInvoice');

        $uuid = (string) ($memo->uuid ?: Str::uuid());
        $issueDate = Carbon::parse($memo->credit_memo_date)->format('Y-m-d');
        $issueTime = ($memo->posted_at ? Carbon::parse($memo->posted_at) : now())
            ->timezone($memo->company->timezone ?: 'Asia/Riyadh')
            ->format('H:i:s');

        $currency = $memo->currency_code ?: $memo->company->currency_code ?: 'SAR';

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        $root = $dom->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $dom->appendChild($root);

        $this->append($dom, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($dom, $root, 'cbc:ID', (string) $memo->credit_memo_no);
        $this->append($dom, $root, 'cbc:UUID', $uuid);
        $this->append($dom, $root, 'cbc:IssueDate', $issueDate);
        $this->append($dom, $root, 'cbc:IssueTime', $issueTime);
        $this->append($dom, $root, 'cbc:InvoiceTypeCode', $docType->ublTypeCode(), ['name' => $docType->transactionCode()]);
        $this->append($dom, $root, 'cbc:DocumentCurrencyCode', $currency);
        $this->append($dom, $root, 'cbc:TaxCurrencyCode', $currency);

        $this->appendHashChainRefs($dom, $root, $icv, $previousHash);

        if ($memo->sourceInvoice) {
            $billing = $dom->createElement('cac:BillingReference');
            $invoiceDoc = $dom->createElement('cac:InvoiceDocumentReference');
            $this->append($dom, $invoiceDoc, 'cbc:ID', (string) $memo->sourceInvoice->invoice_no);
            if (filled($memo->sourceInvoice->uuid)) {
                $this->append($dom, $invoiceDoc, 'cbc:UUID', (string) $memo->sourceInvoice->uuid);
            }
            $billing->appendChild($invoiceDoc);
            $root->appendChild($billing);
        }

        $root->appendChild($this->supplierParty($dom, $memo->company, $settings));
        $root->appendChild($this->customerParty($dom, $memo->contact, $docType));

        $taxTotal = $dom->createElement('cac:TaxTotal');
        $this->append($dom, $taxTotal, 'cbc:TaxAmount', $this->money($memo->tax_cents), ['currencyID' => $currency]);
        $subtotal = $dom->createElement('cac:TaxSubtotal');
        $this->append($dom, $subtotal, 'cbc:TaxableAmount', $this->money($memo->subtotal_cents), ['currencyID' => $currency]);
        $this->append($dom, $subtotal, 'cbc:TaxAmount', $this->money($memo->tax_cents), ['currencyID' => $currency]);
        $category = $dom->createElement('cac:TaxCategory');
        $rate = $this->dominantTaxRateFromLines($memo->lines);
        $this->append($dom, $category, 'cbc:ID', $rate > 0 ? 'S' : 'Z');
        $this->append($dom, $category, 'cbc:Percent', number_format($rate, 2, '.', ''));
        $catScheme = $dom->createElement('cac:TaxScheme');
        $this->append($dom, $catScheme, 'cbc:ID', 'VAT');
        $category->appendChild($catScheme);
        $subtotal->appendChild($category);
        $taxTotal->appendChild($subtotal);
        $root->appendChild($taxTotal);

        $legalMonetary = $dom->createElement('cac:LegalMonetaryTotal');
        $this->append($dom, $legalMonetary, 'cbc:LineExtensionAmount', $this->money($memo->subtotal_cents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:TaxExclusiveAmount', $this->money($memo->subtotal_cents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:TaxInclusiveAmount', $this->money($memo->total_cents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:PayableAmount', $this->money($memo->total_cents), ['currencyID' => $currency]);
        $root->appendChild($legalMonetary);

        foreach ($memo->lines as $index => $line) {
            $invoiceLine = $dom->createElement('cac:InvoiceLine');
            $this->append($dom, $invoiceLine, 'cbc:ID', (string) ($index + 1));
            $this->append($dom, $invoiceLine, 'cbc:InvoicedQuantity', number_format((float) $line->quantity, 6, '.', ''), ['unitCode' => 'PCE']);
            $this->append($dom, $invoiceLine, 'cbc:LineExtensionAmount', $this->money((int) $line->line_subtotal_cents), ['currencyID' => $currency]);

            $lineTax = $dom->createElement('cac:TaxTotal');
            $this->append($dom, $lineTax, 'cbc:TaxAmount', $this->money((int) $line->line_tax_cents), ['currencyID' => $currency]);
            $this->append($dom, $lineTax, 'cbc:RoundingAmount', $this->money((int) $line->line_total_cents), ['currencyID' => $currency]);
            $invoiceLine->appendChild($lineTax);

            $item = $dom->createElement('cac:Item');
            $this->append($dom, $item, 'cbc:Name', (string) ($line->description ?: 'Item'));
            $classified = $dom->createElement('cac:ClassifiedTaxCategory');
            $lineRate = (float) ($line->taxCode?->rate ?? $rate);
            $this->append($dom, $classified, 'cbc:ID', $lineRate > 0 ? 'S' : 'Z');
            $this->append($dom, $classified, 'cbc:Percent', number_format($lineRate, 2, '.', ''));
            $itemScheme = $dom->createElement('cac:TaxScheme');
            $this->append($dom, $itemScheme, 'cbc:ID', 'VAT');
            $classified->appendChild($itemScheme);
            $item->appendChild($classified);
            $invoiceLine->appendChild($item);

            $price = $dom->createElement('cac:Price');
            $this->append($dom, $price, 'cbc:PriceAmount', $this->money((int) $line->unit_price_cents), ['currencyID' => $currency]);
            $invoiceLine->appendChild($price);

            $root->appendChild($invoiceLine);
        }

        return (string) $dom->saveXML();
    }

    private function appendHashChainRefs(DOMDocument $dom, DOMElement $root, int $icv, string $previousHash): void
    {
        $icvRef = $dom->createElement('cac:AdditionalDocumentReference');
        $this->append($dom, $icvRef, 'cbc:ID', 'ICV');
        $this->append($dom, $icvRef, 'cbc:UUID', (string) $icv);
        $root->appendChild($icvRef);

        $pihRef = $dom->createElement('cac:AdditionalDocumentReference');
        $this->append($dom, $pihRef, 'cbc:ID', 'PIH');
        $pihAttach = $dom->createElement('cac:Attachment');
        $this->append($dom, $pihAttach, 'cbc:EmbeddedDocumentBinaryObject', $previousHash, [
            'mimeCode' => 'text/plain',
        ]);
        $pihRef->appendChild($pihAttach);
        $root->appendChild($pihRef);
    }

    private function supplierParty(DOMDocument $dom, Company $company, ZatcaCompanySettings $settings): DOMElement
    {
        $supplier = $dom->createElement('cac:AccountingSupplierParty');
        $party = $dom->createElement('cac:Party');
        $partyId = $dom->createElement('cac:PartyIdentification');
        $this->append($dom, $partyId, 'cbc:ID', (string) ($settings->crn() ?: $settings->vatNumber()), ['schemeID' => 'CRN']);
        $party->appendChild($partyId);

        $postal = $dom->createElement('cac:PostalAddress');
        $this->append($dom, $postal, 'cbc:StreetName', (string) ($company->address_line1 ?: 'NA'));
        $this->append($dom, $postal, 'cbc:BuildingNumber', '0000');
        $this->append($dom, $postal, 'cbc:CitySubdivisionName', (string) ($company->address_city ?: 'NA'));
        $this->append($dom, $postal, 'cbc:CityName', (string) ($company->address_city ?: 'Riyadh'));
        $this->append($dom, $postal, 'cbc:PostalZone', (string) ($company->address_postal_code ?: '00000'));
        $country = $dom->createElement('cac:Country');
        $this->append($dom, $country, 'cbc:IdentificationCode', 'SA');
        $postal->appendChild($country);
        $party->appendChild($postal);

        $taxScheme = $dom->createElement('cac:PartyTaxScheme');
        $this->append($dom, $taxScheme, 'cbc:CompanyID', (string) $settings->vatNumber());
        $scheme = $dom->createElement('cac:TaxScheme');
        $this->append($dom, $scheme, 'cbc:ID', 'VAT');
        $taxScheme->appendChild($scheme);
        $party->appendChild($taxScheme);

        $legal = $dom->createElement('cac:PartyLegalEntity');
        $this->append($dom, $legal, 'cbc:RegistrationName', $settings->sellerName());
        $party->appendChild($legal);

        $supplier->appendChild($party);

        return $supplier;
    }

    private function customerParty(DOMDocument $dom, mixed $contact, ZatcaDocumentType $docType): DOMElement
    {
        $customer = $dom->createElement('cac:AccountingCustomerParty');
        $cParty = $dom->createElement('cac:Party');
        $name = (string) ($contact?->display_name ?: 'Customer');
        $buyerVat = preg_replace('/\D+/', '', (string) ($contact?->tax_number ?? '')) ?: '';

        if ($docType->isStandard() && $buyerVat !== '') {
            $partyId = $dom->createElement('cac:PartyIdentification');
            $this->append($dom, $partyId, 'cbc:ID', $buyerVat, ['schemeID' => 'VAT']);
            $cParty->appendChild($partyId);

            $postal = $dom->createElement('cac:PostalAddress');
            $this->append($dom, $postal, 'cbc:StreetName', (string) ($contact?->billing_line1 ?: 'NA'));
            $this->append($dom, $postal, 'cbc:BuildingNumber', '0000');
            $this->append($dom, $postal, 'cbc:CitySubdivisionName', (string) ($contact?->billing_city ?: 'NA'));
            $this->append($dom, $postal, 'cbc:CityName', (string) ($contact?->billing_city ?: 'Riyadh'));
            $this->append($dom, $postal, 'cbc:PostalZone', (string) ($contact?->billing_postal_code ?: '00000'));
            $country = $dom->createElement('cac:Country');
            $this->append($dom, $country, 'cbc:IdentificationCode', 'SA');
            $postal->appendChild($country);
            $cParty->appendChild($postal);

            $taxScheme = $dom->createElement('cac:PartyTaxScheme');
            $this->append($dom, $taxScheme, 'cbc:CompanyID', $buyerVat);
            $scheme = $dom->createElement('cac:TaxScheme');
            $this->append($dom, $scheme, 'cbc:ID', 'VAT');
            $taxScheme->appendChild($scheme);
            $cParty->appendChild($taxScheme);
        }

        $cLegal = $dom->createElement('cac:PartyLegalEntity');
        $this->append($dom, $cLegal, 'cbc:RegistrationName', $name);
        $cParty->appendChild($cLegal);
        $customer->appendChild($cParty);

        return $customer;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function dominantTaxRate(Invoice $invoice): float
    {
        return $this->dominantTaxRateFromLines($invoice->lines);
    }

    private function dominantTaxRateFromLines(iterable $lines): float
    {
        foreach ($lines as $line) {
            $rate = (float) ($line->taxCode?->rate ?? 0);
            if ($rate > 0) {
                return $rate;
            }
        }

        return 15.0;
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private function append(DOMDocument $dom, DOMElement $parent, string $name, string $value, array $attributes = []): DOMElement
    {
        $el = $dom->createElement($name, htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
        foreach ($attributes as $attr => $attrValue) {
            $el->setAttribute($attr, $attrValue);
        }
        $parent->appendChild($el);

        return $el;
    }
}
