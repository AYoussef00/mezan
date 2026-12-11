<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @php use App\Support\Tax\LineTaxBreakdown; @endphp
    <title>{{ __('Invoice') }} {{ $invoice->invoice_no }} — {{ $company->name }}</title>
    <style>
        @page { margin: 32px 36px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111827; background: #ffffff; }
        table { border-collapse: collapse; }
        .full { width: 100%; }
        .top td { vertical-align: top; padding: 0; border: none; }
        .logo { max-width: 160px; }
        .company-name { font-size: 16px; font-weight: bold; }
        .muted { color: #374151; }
        h1.title { font-size: 26px; font-weight: bold; text-align: center; margin: 14px 0 0; letter-spacing: 0.02em; text-transform: capitalize; }
        .inv-no { text-align: center; font-size: 13px; font-weight: bold; margin: 2px 0 12px; }
        .status-paid { color: #15803d; font-weight: bold; }
        .box { border: 1px solid #111827; min-height: 78px; padding: 6px 8px; }
        .box-label { font-size: 11px; font-weight: bold; letter-spacing: 0.04em; margin-bottom: 4px; text-transform: uppercase; }
        table.lines { width: 100%; margin-top: 14px; }
        table.lines th, table.lines td { border: 1px solid #d1d5db; padding: 5px 6px; vertical-align: top; }
        table.lines thead th { background: #f3f4f6; font-size: 9px; text-transform: uppercase; letter-spacing: 0.02em; text-align: center; }
        .num { text-align: center; font-family: DejaVu Sans Mono, monospace; }
        table.totals { width: 100%; }
        table.totals td { border: 1px solid #d1d5db; padding: 4px 8px; }
        table.totals td { font-weight: bold; text-transform: uppercase; font-size: 10px; }
        table.totals td.num { font-weight: normal; text-transform: none; font-family: DejaVu Sans Mono, monospace; }
        table.totals tr.grand td { background: #111827; color: #ffffff; font-weight: bold; font-size: 12px; text-transform: uppercase; }
        .ack { border: 1px solid #111827; margin-top: 16px; padding: 8px 10px; }
        .ack-title { font-weight: bold; margin-bottom: 10px; }
        .ack-line { margin-top: 8px; }
        .footer { margin-top: 12px; color: #374151; }
        .footer .taxno { font-size: 10px; }
        .footer .message { margin-top: 6px; color: #4b5563; white-space: pre-line; }
    </style>
    @php
        $style = $style ?? null;
        $accent = $style?->accent_color;
        $accentTint = $accent ? sprintf(
            '#%02x%02x%02x',
            (int) round(hexdec(substr($accent, 1, 2)) * 0.1 + 255 * 0.9),
            (int) round(hexdec(substr($accent, 3, 2)) * 0.1 + 255 * 0.9),
            (int) round(hexdec(substr($accent, 5, 2)) * 0.1 + 255 * 0.9),
        ) : null;
    @endphp
    @if ($accent)
        <style>
            h1.title { color: {{ $accent }}; }
            table.lines thead th { background: {{ $accentTint }}; }
        </style>
    @endif
</head>
<body>
    @php
        $currency = $invoice->currency_code ?: $company->currency_code;
        $currencySymbol = \App\Support\Currency::symbol($currency);
        $dateFormat = $company->jurisdiction->shortDateFormat();
        $money = fn (int $cents) => number_format($cents / 100, 2);
        $tagged = fn (int $cents) => ($currencySymbol === '$' ? '$' : $currencySymbol.' ').$money($cents);
        $printDate = function ($date) use ($dateFormat) {
            if ($date === null) {
                return '—';
            }

            if (app()->getLocale() === 'en') {
                return \Carbon\CarbonImmutable::parse($date)->format('j/F/Y');
            }

            return \App\Support\Locales::formatDate($date, $dateFormat);
        };

        $billLines = collect([
            $invoice->contact?->display_name,
            $invoice->contact?->billing_line1,
            $invoice->contact?->billing_line2,
            \App\Support\Contacts\AddressLines::locality($invoice->contact?->billing_city, $invoice->contact?->billing_region, $invoice->contact?->billing_postal_code, $invoice->contact?->billing_country, $company),
            filled($invoice->contact?->email) ? __('Email').': '.$invoice->contact->email : null,
            filled($invoice->contact?->phone) ? __('Contact No').': '.$invoice->contact->phone : null,
            filled($invoice->contact?->mobile) ? __('Mobile').': '.$invoice->contact->mobile : null,
        ])->filter()->values();

        $shipLines = collect([
            $invoice->contact?->shipping_line1,
            $invoice->contact?->shipping_line2,
            \App\Support\Contacts\AddressLines::locality($invoice->contact?->shipping_city, $invoice->contact?->shipping_region, $invoice->contact?->shipping_postal_code, $invoice->contact?->shipping_country, $company),
        ])->filter()->values();

        $companyAddress = collect([
            $company->address_line1,
            $company->address_line2,
            \App\Support\Contacts\AddressLines::locality($company->address_city, $company->address_region, $company->address_postal_code, $company->address_country, $company),
        ])->filter()->values();

        $documentLogo = ($style?->show_logo ?? $settings->show_logo) ? $company->documentLogoDataUri() : null;
        $logoMaxHeight = $company->documentLogoMaxHeight();
        $paymentMethod = $invoice->contact?->preferredPaymentMethod?->displayName();
        $isPaid = $invoice->status === \App\Enums\InvoiceStatus::Paid || ($invoice->total_cents > 0 && $invoice->balanceCents() <= 0);
        $beforeVat = (int) $invoice->subtotal_cents - (int) $invoice->document_discount_cents;
    @endphp

    <table class="full top">
        <tr>
            <td style="width: 70%;">
                @if ($settings->show_company_name)
                    <div class="company-name">{{ $company->name }}</div>
                @endif
                @if (filled($company->company_registration_number))
                    <div>{{ __('CR. No.') }}: {{ $company->company_registration_number }}</div>
                @endif
                @if ($settings->show_legal_name && filled($company->legal_name))
                    <div class="muted">{{ $company->legal_name }}</div>
                @endif
            </td>
            <td style="width: 30%; text-align: right;">
                @if ($documentLogo)
                    <img class="logo" src="{{ $documentLogo }}" style="max-height: {{ $logoMaxHeight }}px; max-width: 160px;" alt="{{ $company->name }}">
                @endif
            </td>
        </tr>
    </table>

    <h1 class="title">{{ __('INVOICE') }}</h1>
    <div class="inv-no">{{ $invoice->invoice_no }}</div>

    <table class="full top">
        <tr>
            <td style="width: 58%;">
                @if ($settings->show_company_address)
                    @foreach ($companyAddress as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                @endif
                @if ($settings->show_company_phone && filled($company->phone))
                    <div>{{ __('Tel') }}: {{ $company->phone }}</div>
                @endif
                @if ($settings->show_company_email && filled($company->email))
                    <div>{{ __('Email') }}: {{ $company->email }}</div>
                @endif
                @if ($settings->show_company_website && filled($company->website))
                    <div>{{ __('Website') }}: {{ $company->website }}</div>
                @endif
                @include('pdf.invoices.partials.tax-numbers')
            </td>
            <td style="width: 42%;">
                <div><strong>{{ __('Date') }}:</strong> {{ $printDate($invoice->invoice_date) }}</div>
                <div><strong>{{ __('Invoice No') }}:</strong> {{ $invoice->invoice_no }}</div>
                <div>
                    <strong>{{ __('Status') }}:</strong>
                    <span @class(['status-paid' => $isPaid])>{{ $invoice->status?->label() }}</span>
                </div>
            </td>
        </tr>
    </table>

    <table class="full" style="margin-top: 12px;">
        <tr>
            <td style="width: 49%;" class="box">
                <div class="box-label">{{ __('Bill To') }}</div>
                @foreach ($billLines as $line)
                    <div>{{ $line }}</div>
                @endforeach
                @if ($shipLines->isNotEmpty())
                    <div style="margin-top: 6px; font-weight: bold;">{{ __('Ship To') }}</div>
                    @foreach ($shipLines as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                @endif
            </td>
            <td style="width: 2%;"></td>
            <td style="width: 49%;" class="box">
                <div class="box-label">{{ __('INVOICE DETAILS') }}</div>
                @if (filled($paymentMethod))
                    <div><strong>{{ __('Payment Method') }}:</strong> {{ $paymentMethod }}</div>
                @endif
                <div><strong>{{ __('Status') }}:</strong> {{ $invoice->status?->label() }}</div>
                <div><strong>{{ __('Due Date') }}:</strong> {{ $printDate($invoice->due_date) }}</div>
                @if (optional($invoice->terms)->name)
                    <div><strong>{{ __('Terms') }}:</strong> {{ $invoice->terms->name }}</div>
                @endif
                @if (filled($invoice->customer_po))
                    <div><strong>{{ __('P.O. #') }}:</strong> {{ $invoice->customer_po }}</div>
                @endif
                @if (optional($invoice->salesRep)->display_name)
                    <div><strong>{{ __('Rep') }}:</strong> {{ $invoice->salesRep->display_name }}</div>
                @endif
                @if ($invoice->ship_date)
                    <div><strong>{{ __('Ship Date') }}:</strong> {{ $printDate($invoice->ship_date) }}</div>
                @endif
                @if (filled($invoice->ship_via))
                    <div><strong>{{ __('Ship Via') }}:</strong> {{ $invoice->ship_via }}</div>
                @endif
                @if (filled($invoice->fob))
                    <div><strong>{{ __('F.O.B.') }}:</strong> {{ $invoice->fob }}</div>
                @endif
                @if (filled($invoice->tracking_no))
                    <div><strong>{{ __('Tracking #') }}:</strong> {{ $invoice->tracking_no }}</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('Description') }}</th>
                @if ($settings->show_qty_column) <th class="num" style="width: 6%;">{{ __('Qty') }}</th> @endif
                @if ($settings->show_unit_column) <th class="num" style="width: 11%;">{{ __('Price') }}</th> @endif
                <th class="num" style="width: 12%;">{{ __('Price (Incl. VAT)') }}</th>
                <th class="num" style="width: 12%;">{{ __('Taxable Value') }}</th>
                <th class="num" style="width: 8%;">{{ __('VAT%') }}</th>
                <th class="num" style="width: 11%;">{{ __('VAT Amount') }}</th>
                <th class="num" style="width: 12%;">{{ __('Total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->lines as $line)
                @if ($settings->hide_zero_qty_lines && (float) $line->quantity == 0.0 && (int) $line->line_subtotal_cents === 0)
                    @continue
                @endif
                @php
                    $qty = (float) $line->quantity;
                    $taxCents = (int) $line->line_tax_cents + (int) ($line->secondary_tax_cents ?? 0);
                    $inclCents = (int) $line->unit_price_cents + ($qty != 0.0 ? (int) round($taxCents / $qty) : 0);
                    $rates = array_filter([
                        $line->taxCode?->label(),
                        $line->secondaryTaxCode?->label(),
                    ]);
                @endphp
                <tr>
                    <td>
                        @if ($settings->show_item_column && optional($line->item)->name)
                            <div>{{ $line->item->name }}</div>
                        @endif
                        {!! \App\Support\Text\LineDescription::toHtml($line->description) !!}
                        @if ($settings->show_service_date_column && $line->service_date)
                            <div class="muted" style="font-size: 9px;">{{ __('Service date') }}: {{ $printDate($line->service_date) }}</div>
                        @endif
                    </td>
                    @if ($settings->show_qty_column)
                        <td class="num">{{ rtrim(rtrim((string) $line->quantity, '0'), '.') }}</td>
                    @endif
                    @if ($settings->show_unit_column)
                        <td class="num">
                            {{ number_format($line->unit_price_cents / 100, 2) }}
                            @if ($line->line_discount_cents)
                                <div class="muted" style="font-size: 9px;">{{ __('less :amt disc', ['amt' => number_format($line->line_discount_cents / 100, 2)]) }}</div>
                            @endif
                        </td>
                    @endif
                    <td class="num">{{ number_format($inclCents / 100, 2) }}</td>
                    <td class="num">{{ $money((int) $line->line_subtotal_cents) }}</td>
                    <td class="num">{{ $rates === [] ? '—' : implode(' + ', $rates) }}</td>
                    <td class="num">{{ $money($taxCents) }}</td>
                    <td class="num">{{ $money((int) $line->line_total_cents) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="full" style="margin-top: 12px;">
        <tr>
            <td style="width: 52%; vertical-align: top; padding-right: 12px;">
                <div style="font-weight: bold; margin-bottom: 4px;">{{ __('BANK DETAILS') }}:</div>
                @if (filled($settings->payment_instructions))
                    <div class="message">{{ $settings->payment_instructions }}</div>
                @endif
            </td>
            <td style="width: 48%; vertical-align: top;">
                <table class="totals">
                    <tr>
                        <td>{{ __('Subtotal') }}</td>
                        <td class="num">{{ $tagged((int) $invoice->subtotal_cents) }}</td>
                    </tr>
                    <tr>
                        <td>{{ __('Discount') }}</td>
                        <td class="num">@if ((int) $invoice->document_discount_cents !== 0)-{{ $money((int) $invoice->document_discount_cents) }}@else{{ $tagged(0) }}@endif</td>
                    </tr>
                    <tr>
                        <td>{{ __('Subtotal before VAT') }}</td>
                        <td class="num">{{ $tagged($beforeVat) }}</td>
                    </tr>
                    @foreach ($taxSummary as $tax)
                        <tr>
                            <td>{{ LineTaxBreakdown::labelWithRate($tax['label'], $tax['rate']) }}</td>
                            <td class="num">{{ $tagged((int) $tax['tax_cents']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="grand">
                        <td>{{ __('Total') }}</td>
                        <td class="num">{{ $tagged((int) $invoice->total_cents) }}</td>
                    </tr>
                    @if ($invoice->amount_paid_cents > 0)
                        <tr>
                            <td>{{ __('Payment') }}</td>
                            <td class="num">{{ $money((int) $invoice->amount_paid_cents) }}</td>
                        </tr>
                    @endif
                    @if ($invoice->reconciled_cents > 0)
                        <tr>
                            <td>{{ __('Credits and adjustments') }}</td>
                            <td class="num">{{ $money((int) $invoice->reconciled_cents) }}</td>
                        </tr>
                    @endif
                    @if ($invoice->amount_paid_cents > 0 || $invoice->reconciled_cents > 0)
                        <tr>
                            <td>{{ __('Balance Due') }}</td>
                            <td class="num">{{ $tagged($invoice->balanceCents()) }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @include('pdf.invoices.partials.payment-schedule')

    <div class="ack">
        <div class="ack-title">{{ __('Client Acknowledgment') }}</div>
        <div class="ack-line">{{ __('Company & Client Name') }}: ________________________________</div>
        <div class="ack-line">{{ __('Contact') }}: ________________________________</div>
        <div class="ack-line">{{ __('Signature') }}: ________________________________</div>
    </div>

    <div class="footer">
        @if (! empty($zatcaQrDataUri))
            <div style="margin-top: 12px;">
                <img src="{{ $zatcaQrDataUri }}" alt="ZATCA QR" width="110" height="110" />
            </div>
        @endif
        @if (filled($invoice->customer_message))
            <div class="message">{{ $invoice->customer_message }}</div>
        @endif
        @php($footerMessage = $style?->footer_message ?: $settings->footer_message)
        @if (filled($footerMessage))
            <div class="message">{{ $footerMessage }}</div>
        @endif
    </div>
</body>
</html>
