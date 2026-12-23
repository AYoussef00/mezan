<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaDocumentType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CreditMemoLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\TaxCode;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Str;

/**
 * Builds the unsaved sample documents ZATCA requires a new device to pass
 * (invoice, credit note, debit note for each invoice type it will issue).
 */
final class ComplianceSampleBuilder
{
    public function __construct(private readonly UblInvoiceBuilder $ubl) {}

    /**
     * @return list<string>
     */
    public function keysFor(ZatcaCompanySettings $settings): array
    {
        $keys = [];
        foreach (['standard' => $settings->issuesStandard(), 'simplified' => $settings->issuesSimplified()] as $kind => $enabled) {
            if ($enabled) {
                array_push($keys, "{$kind}_invoice", "{$kind}_credit", "{$kind}_debit");
            }
        }

        return $keys;
    }

    /**
     * @return array{xml: string, uuid: string, simplified: bool, total: string, vat: string, timestamp: string}
     */
    public function build(string $key, Company $company, ZatcaCompanySettings $settings, int $icv, string $previousHash): array
    {
        $postedAt = now()->startOfSecond();
        $issuedAt = $postedAt->copy()->timezone($company->timezone ?: 'Asia/Riyadh');
        [$kind, $doc] = explode('_', $key, 2);
        $standard = $kind === 'standard';
        $contact = $this->buyer($standard);
        $number = 'ZATCA-TEST-'.strtoupper(Str::random(6));

        $source = new Invoice;
        $source->forceFill(['invoice_no' => 'ZATCA-TEST-SRC', 'uuid' => (string) Str::uuid()]);

        if ($doc === 'invoice') {
            $invoice = new Invoice;
            $invoice->forceFill($this->totals() + [
                'invoice_no' => $number,
                'uuid' => (string) Str::uuid(),
                'invoice_date' => $issuedAt->toDateString(),
                'posted_at' => $postedAt,
                'currency_code' => 'SAR',
            ]);
            $invoice->setRelation('company', $company);
            $invoice->setRelation('contact', $contact);
            $invoice->setRelation('lines', collect([$this->line(new InvoiceLine)]));

            $xml = $this->ubl->build($invoice, $settings, $standard ? ZatcaDocumentType::Standard : ZatcaDocumentType::Simplified, $icv, $previousHash);
            $uuid = (string) $invoice->uuid;
        } else {
            $memo = new CreditMemo;
            $memo->forceFill($this->totals() + [
                'credit_memo_no' => $number,
                'uuid' => (string) Str::uuid(),
                'credit_memo_date' => $issuedAt->toDateString(),
                'posted_at' => $postedAt,
                'currency_code' => 'SAR',
                'memo' => $doc === 'credit' ? 'Returned goods' : 'Price adjustment',
            ]);
            $memo->setRelation('company', $company);
            $memo->setRelation('contact', $contact);
            $memo->setRelation('sourceInvoice', $source);
            $memo->setRelation('lines', collect([$this->line(new CreditMemoLine)]));

            $type = $standard ? ZatcaDocumentType::StandardCreditNote : ZatcaDocumentType::SimplifiedCreditNote;
            $xml = $this->ubl->buildCreditNote($memo, $settings, $type, $icv, $previousHash);
            if ($doc === 'debit') {
                $xml = $this->asDebitNote($xml);
            }
            $uuid = (string) $memo->uuid;
        }

        return [
            'xml' => $xml,
            'uuid' => $uuid,
            'simplified' => ! $standard,
            'total' => '115.00',
            'vat' => '15.00',
            'timestamp' => $issuedAt->format('Y-m-d\TH:i:s'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function totals(): array
    {
        return ['subtotal_cents' => 10000, 'tax_cents' => 1500, 'total_cents' => 11500];
    }

    private function line(InvoiceLine|CreditMemoLine $line): InvoiceLine|CreditMemoLine
    {
        $tax = new TaxCode;
        $tax->forceFill(['code' => 'S', 'name' => 'VAT 15%', 'rate_basis_points' => 1500, 'is_recoverable' => true]);

        $line->forceFill([
            'description' => 'Sample item',
            'quantity' => '1',
            'unit_price_cents' => 10000,
            'line_subtotal_cents' => 10000,
            'line_tax_cents' => 1500,
            'line_total_cents' => 11500,
        ]);
        $line->setRelation('taxCode', $tax);

        return $line;
    }

    private function buyer(bool $standard): Contact
    {
        $contact = new Contact;
        $contact->forceFill($standard ? [
            'display_name' => 'Sample Buyer Company',
            'tax_number' => '399999999800003',
            'billing_street_name' => 'King Fahd Road',
            'billing_building_number' => '1234',
            'billing_district' => 'Al Olaya',
            'billing_city' => 'Riyadh',
            'billing_postal_code' => '12211',
            'billing_country' => 'SA',
        ] : [
            'display_name' => 'Walk-in Customer',
        ]);

        return $contact;
    }

    private function asDebitNote(string $xml): string
    {
        $dom = new DOMDocument;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $type = $xpath->query('//cbc:InvoiceTypeCode')->item(0);
        if ($type !== null) {
            $type->nodeValue = '383';
        }

        return (string) $dom->saveXML();
    }
}
