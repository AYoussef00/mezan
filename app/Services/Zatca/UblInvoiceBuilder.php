<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaDocumentType;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\TaxCode;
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

        if ($docType->isStandard()) {
            $delivery = $dom->createElement('cac:Delivery');
            $this->append($dom, $delivery, 'cbc:ActualDeliveryDate', $issueDate);
            $root->appendChild($delivery);
        }

        $this->appendTaxTotal($dom, $root, $invoice->lines, (int) $invoice->tax_cents, $currency);
        $this->appendMonetaryTotal($dom, $root, (int) $invoice->subtotal_cents, (int) $invoice->total_cents, $currency);
        $this->appendLines($dom, $root, $invoice->lines, $currency);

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

        // UBL order: BillingReference precedes the ICV/PIH document references.
        $billing = $dom->createElement('cac:BillingReference');
        $invoiceDoc = $dom->createElement('cac:InvoiceDocumentReference');
        $this->append($dom, $invoiceDoc, 'cbc:ID', (string) ($memo->sourceInvoice?->invoice_no ?: $memo->credit_memo_no));
        $billing->appendChild($invoiceDoc);
        $root->appendChild($billing);

        $this->appendHashChainRefs($dom, $root, $icv, $previousHash);

        $root->appendChild($this->supplierParty($dom, $memo->company, $settings));
        $root->appendChild($this->customerParty($dom, $memo->contact, $docType));

        if ($docType->isStandard()) {
            $delivery = $dom->createElement('cac:Delivery');
            $this->append($dom, $delivery, 'cbc:ActualDeliveryDate', $issueDate);
            $root->appendChild($delivery);
        }

        $paymentMeans = $dom->createElement('cac:PaymentMeans');
        $this->append($dom, $paymentMeans, 'cbc:PaymentMeansCode', '10');
        $this->append($dom, $paymentMeans, 'cbc:InstructionNote', mb_substr(trim((string) $memo->memo) ?: 'Returned goods', 0, 1000));
        $root->appendChild($paymentMeans);

        $this->appendTaxTotal($dom, $root, $memo->lines, (int) $memo->tax_cents, $currency);
        $this->appendMonetaryTotal($dom, $root, (int) $memo->subtotal_cents, (int) $memo->total_cents, $currency);
        $this->appendLines($dom, $root, $memo->lines, $currency);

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

        $street = (string) ($company->address_street_name ?: $company->address_line1 ?: 'NA');
        $district = (string) ($company->address_district ?: $company->address_city ?: 'NA');

        $postal = $dom->createElement('cac:PostalAddress');
        $this->append($dom, $postal, 'cbc:StreetName', $street);
        $this->append($dom, $postal, 'cbc:BuildingNumber', $this->buildingNumber($company->address_building_number));
        if (filled($company->address_additional_number)) {
            $this->append($dom, $postal, 'cbc:PlotIdentification', (string) $company->address_additional_number);
        }
        $this->append($dom, $postal, 'cbc:CitySubdivisionName', $district);
        $this->append($dom, $postal, 'cbc:CityName', (string) ($company->address_city ?: 'Riyadh'));
        $this->append($dom, $postal, 'cbc:PostalZone', $this->postalZone($company->address_postal_code));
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
            $street = (string) ($contact?->billing_street_name ?: $contact?->billing_line1 ?: 'NA');
            $district = (string) ($contact?->billing_district ?: $contact?->billing_city ?: 'NA');
            $countryCode = strtoupper((string) ($contact?->billing_country ?: 'SA'));
            if (strlen($countryCode) !== 2) {
                $countryCode = 'SA';
            }

            $postal = $dom->createElement('cac:PostalAddress');
            $this->append($dom, $postal, 'cbc:StreetName', $street);
            $this->append($dom, $postal, 'cbc:BuildingNumber', $this->buildingNumber($contact?->billing_building_number));
            if (filled($contact?->billing_additional_number)) {
                $this->append($dom, $postal, 'cbc:PlotIdentification', (string) $contact->billing_additional_number);
            }
            $this->append($dom, $postal, 'cbc:CitySubdivisionName', $district);
            $this->append($dom, $postal, 'cbc:CityName', (string) ($contact?->billing_city ?: 'Riyadh'));
            $this->append($dom, $postal, 'cbc:PostalZone', $this->postalZone($contact?->billing_postal_code));
            $country = $dom->createElement('cac:Country');
            $this->append($dom, $country, 'cbc:IdentificationCode', $countryCode);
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

    /**
     * @param  iterable<int, object>  $lines
     */
    private function appendTaxTotal(DOMDocument $dom, DOMElement $root, iterable $lines, int $taxCents, string $currency): void
    {
        // BR-KSA-EN16931-09: one TaxTotal without subtotals when TaxCurrencyCode is present.
        $currencyTotal = $dom->createElement('cac:TaxTotal');
        $this->append($dom, $currencyTotal, 'cbc:TaxAmount', $this->money($taxCents), ['currencyID' => $currency]);
        $root->appendChild($currencyTotal);

        $taxTotal = $dom->createElement('cac:TaxTotal');
        $this->append($dom, $taxTotal, 'cbc:TaxAmount', $this->money($taxCents), ['currencyID' => $currency]);

        foreach ($this->taxGroups($lines) as $group) {
            $subtotal = $dom->createElement('cac:TaxSubtotal');
            $this->append($dom, $subtotal, 'cbc:TaxableAmount', $this->money($group['taxable_cents']), ['currencyID' => $currency]);
            $this->append($dom, $subtotal, 'cbc:TaxAmount', $this->money($group['tax_cents']), ['currencyID' => $currency]);
            $subtotal->appendChild($this->taxCategory($dom, $group));
            $taxTotal->appendChild($subtotal);
        }

        $root->appendChild($taxTotal);
    }

    private function appendMonetaryTotal(DOMDocument $dom, DOMElement $root, int $subtotalCents, int $totalCents, string $currency): void
    {
        $legalMonetary = $dom->createElement('cac:LegalMonetaryTotal');
        $this->append($dom, $legalMonetary, 'cbc:LineExtensionAmount', $this->money($subtotalCents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:TaxExclusiveAmount', $this->money($subtotalCents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:TaxInclusiveAmount', $this->money($totalCents), ['currencyID' => $currency]);
        $this->append($dom, $legalMonetary, 'cbc:PayableAmount', $this->money($totalCents), ['currencyID' => $currency]);
        $root->appendChild($legalMonetary);
    }

    /**
     * @param  iterable<int, object>  $lines
     */
    private function appendLines(DOMDocument $dom, DOMElement $root, iterable $lines, string $currency): void
    {
        foreach ($lines as $index => $line) {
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
            $item->appendChild($this->taxCategory($dom, $this->classifyLine($line), 'cac:ClassifiedTaxCategory'));
            $invoiceLine->appendChild($item);

            $price = $dom->createElement('cac:Price');
            $this->append($dom, $price, 'cbc:PriceAmount', $this->money((int) $line->unit_price_cents), ['currencyID' => $currency]);
            $invoiceLine->appendChild($price);

            $root->appendChild($invoiceLine);
        }
    }

    /**
     * @param  array{id: string, rate: float, exemption_code: ?string, exemption_reason: ?string}  $group
     */
    private function taxCategory(DOMDocument $dom, array $group, string $element = 'cac:TaxCategory'): DOMElement
    {
        $category = $dom->createElement($element);
        $this->append($dom, $category, 'cbc:ID', $group['id']);
        $this->append($dom, $category, 'cbc:Percent', number_format($group['rate'], 2, '.', ''));
        if ($group['id'] === 'E') {
            $this->append($dom, $category, 'cbc:TaxExemptionReasonCode', (string) $group['exemption_code']);
            $this->append($dom, $category, 'cbc:TaxExemptionReason', (string) $group['exemption_reason']);
        }
        $scheme = $dom->createElement('cac:TaxScheme');
        $this->append($dom, $scheme, 'cbc:ID', 'VAT');
        $category->appendChild($scheme);

        return $category;
    }

    /**
     * @param  iterable<int, object>  $lines
     * @return list<array{id: string, rate: float, taxable_cents: int, tax_cents: int, exemption_code: ?string, exemption_reason: ?string}>
     */
    private function taxGroups(iterable $lines): array
    {
        $groups = [];

        foreach ($lines as $line) {
            $classified = $this->classifyLine($line);
            $key = $classified['id'].'|'.$classified['rate'];
            $groups[$key] ??= $classified + ['taxable_cents' => 0, 'tax_cents' => 0];
            $groups[$key]['taxable_cents'] += (int) $line->line_subtotal_cents;
            $groups[$key]['tax_cents'] += (int) $line->line_tax_cents;
        }

        if ($groups === []) {
            $groups['Z|0'] = [
                'id' => 'Z',
                'rate' => 0.0,
                'taxable_cents' => 0,
                'tax_cents' => 0,
                'exemption_code' => null,
                'exemption_reason' => null,
            ];
        }

        return array_values($groups);
    }

    /**
     * @return array{id: string, rate: float, exemption_code: ?string, exemption_reason: ?string}
     */
    private function classifyLine(object $line): array
    {
        $code = $line->taxCode ?? null;
        $rate = $code instanceof TaxCode ? $code->ratePercent() : 0.0;
        $taxCode = strtoupper((string) ($code?->code ?? ''));

        if ($taxCode === 'EX' || ($code instanceof TaxCode && ! $code->is_recoverable && $rate <= 0.0 && $taxCode !== 'ZR')) {
            return [
                'id' => 'E',
                'rate' => 0.0,
                'exemption_code' => 'VATEX-SA-29',
                'exemption_reason' => (string) ($code?->name ?: 'Exempt supply'),
            ];
        }

        if ($rate > 0.0) {
            return [
                'id' => 'S',
                'rate' => $rate,
                'exemption_code' => null,
                'exemption_reason' => null,
            ];
        }

        return [
            'id' => 'Z',
            'rate' => 0.0,
            'exemption_code' => null,
            'exemption_reason' => null,
        ];
    }

    private function buildingNumber(mixed $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        if ($digits === '') {
            return '0000';
        }

        return str_pad(substr($digits, -4), 4, '0', STR_PAD_LEFT);
    }

    private function postalZone(mixed $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        if ($digits === '') {
            return '00000';
        }

        return str_pad(substr($digits, 0, 5), 5, '0', STR_PAD_LEFT);
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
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
