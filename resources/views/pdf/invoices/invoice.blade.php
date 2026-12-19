<!DOCTYPE html>
<html lang="{{ $documentLocale ?? 'en' }}" dir="{{ ($documentLocale ?? 'en') === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    @php use App\Support\Tax\LineTaxBreakdown; @endphp
    <title>{{ __('Invoice') }} {{ $invoice->invoice_no }} — {{ $company->name }}</title>
    <style>
        @page { margin: 28px 32px 200px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111827; background: #ffffff;@if (($documentLocale ?? 'en') === 'ar') direction: rtl; @endif }
        table { border-collapse: collapse;@if (($documentLocale ?? 'en') === 'ar') direction: rtl; @endif }
        .full { width: 100%; }
        .top td { vertical-align: top; padding: 0; border: none; }
        .logo { max-width: 120px; }
        .company-name { font-size: 15px; font-weight: bold; }
        .muted { color: #374151; }
        h1.title { font-size: 28px; font-weight: bold; text-align: center; margin: 12px 0 0; letter-spacing: 0.01em; }
        .inv-no { text-align: center; font-size: 13px; font-weight: bold; margin: 2px 0 14px; }
        .status-box {
            display: inline-block;
            border: 1px solid #15803d;
            color: #15803d;
            font-weight: bold;
            padding: 1px 8px;
            margin-left: 4px;
        }
        .status-plain { font-weight: bold; }
        .box { border: 1px solid #111827; min-height: 78px; padding: 6px 8px; }
        .box-label { font-size: 11px; font-weight: bold; letter-spacing: 0.04em; margin-bottom: 4px; text-transform: uppercase; }
        table.lines { width: 100%; margin-top: 14px; }
        table.lines th, table.lines td { border: 1px solid #d1d5db; padding: 5px 6px; vertical-align: top; }
        table.lines thead th { background: #f3f4f6; font-size: 9px; text-transform: uppercase; letter-spacing: 0.02em; text-align: center; }
        .num { text-align: center; font-family: DejaVu Sans Mono, monospace; direction: ltr; unicode-bidi: isolate; }
        table.totals { width: 100%; }
        table.totals td { border: 1px solid #d1d5db; padding: 4px 8px; font-weight: bold; text-transform: uppercase; font-size: 10px; }
        table.totals td.num { font-weight: normal; text-transform: none; font-family: DejaVu Sans Mono, monospace; text-align: right; }
        table.totals tr.grand td { background: #111827; color: #ffffff; font-weight: bold; font-size: 12px; text-transform: uppercase; }
        .bank-title { font-weight: bold; margin-bottom: 4px; }
        .bank-line { margin-bottom: 2px; }
        .bank-above-ack {
            position: fixed;
            left: 0;
            right: 0;
            bottom: 98px;
            background: #ffffff;
        }
        .qr-corner {
            position: fixed;
            left: 0;
            text-align: left;
            bottom: -100px;
            width: 110px;
        }
        .qr-corner img { display: block; }
        .qr-caption { font-size: 7px; color: #6b7280; margin-top: 2px; }
        .ack {
            position: fixed;
            left: 0;
            right: 0;
            bottom: 8px;
            border: 1px solid #111827;
            margin: 0;
            padding: 8px 10px;
            background: #ffffff;
        }
        .ack-title { font-weight: bold; margin-bottom: 8px; }
        .ack-line { margin-top: 6px; }
        .page-footer {
            position: fixed;
            left: 120px;
            right: 0;
            bottom: -100px;
            border-top: 1px solid #d1d5db;
            padding-top: 6px;
            font-size: 9px;
            color: #374151;
        }
        .page-footer .logo-sm { max-height: 28px; max-width: 70px; }
        .page-footer .center { text-align: center; }
        .page-footer .right { text-align: right; }
        .notes { margin-top: 10px; color: #4b5563; white-space: pre-line; }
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
        $printDate = function ($date) use ($dateFormat, $company) {
            if ($date === null) {
                return '—';
            }

            $gregorian = app()->getLocale() === 'en'
                ? \Carbon\CarbonImmutable::parse($date)->format('j/F/Y')
                : \App\Support\Locales::formatDate($date, $dateFormat);

            return \App\Support\Locales::withHijri($gregorian, $date, $company);
        };
        $fmtRate = function (?float $rate): ?string {
            if ($rate === null || abs($rate) < 0.00001) {
                return null;
            }
            if (abs($rate - round($rate)) < 0.00001) {
                return ((int) round($rate)).'%';
            }

            return rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.').'%';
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
        $footerMessage = $style?->footer_message ?: $settings->footer_message;
        $statusText = $isPaid ? __('PAID') : __($invoice->status?->label() ?? '');
        $printCompanyName = filled($company->english_name) ? $company->english_name : $company->name;
        $rtl = ($documentLocale ?? 'en') === 'ar';
    @endphp

    <table class="full top">
        <tr>
            @if ($rtl)
            <td style="width: 28%; text-align: left;">
                @if ($documentLogo)
                    <img class="logo" src="{{ $documentLogo }}" style="max-height: {{ $logoMaxHeight }}px; max-width: 120px;" alt="{{ $printCompanyName }}">
                @endif
            </td>
            @endif
            <td style="width: 72%;">
                @if ($settings->show_company_name)
                    <div class="company-name">{{ $printCompanyName }}</div>
                @endif
                @if (filled($company->company_registration_number))
                    <div>{{ __('CR. No.') }}: {{ $company->company_registration_number }}</div>
                @endif
                @if ($settings->show_legal_name && filled($company->legal_name) && $company->legal_name !== $printCompanyName)
                    <div class="muted">{{ $company->legal_name }}</div>
                @endif
            </td>
            @unless ($rtl)
            <td style="width: 28%; text-align: right;">
                @if ($documentLogo)
                    <img class="logo" src="{{ $documentLogo }}" style="max-height: {{ $logoMaxHeight }}px; max-width: 120px;" alt="{{ $printCompanyName }}">
                @endif
            </td>
            @endunless
        </tr>
    </table>

    <h1 class="title">{{ __('INVOICE') }}</h1>
    <div class="inv-no">{{ $invoice->invoice_no }}</div>

    <table class="full top">
        <tr>
            @if ($rtl)
            <td style="width: 42%;">
                <div><strong>{{ __('Date') }}:</strong> {{ $printDate($invoice->invoice_date) }}</div>
                <div><strong>{{ __('Invoice No') }}:</strong> {{ $invoice->invoice_no }}</div>
                <div>
                    <strong>{{ __('Status') }}:</strong>
                    @if ($isPaid)
                        <span class="status-box">{{ $statusText }}</span>
                    @else
                        <span class="status-plain">{{ $statusText }}</span>
                    @endif
                </div>
            </td>
            @endif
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
            @unless ($rtl)
            <td style="width: 42%;">
                <div><strong>{{ __('Date') }}:</strong> {{ $printDate($invoice->invoice_date) }}</div>
                <div><strong>{{ __('Invoice No') }}:</strong> {{ $invoice->invoice_no }}</div>
                <div>
                    <strong>{{ __('Status') }}:</strong>
                    @if ($isPaid)
                        <span class="status-box">{{ $statusText }}</span>
                    @else
                        <span class="status-plain">{{ $statusText }}</span>
                    @endif
                </div>
            </td>
            @endunless
        </tr>
    </table>

    <table class="full" style="margin-top: 12px;">
        <tr>
            @if ($rtl)
            <td style="width: 49%;" class="box">
                <div class="box-label">{{ __('INVOICE DETAILS') }}</div>
                @if (filled($paymentMethod))
                    <div><strong>{{ __('Payment Method') }}:</strong> {{ $paymentMethod }}</div>
                @endif
                    <div><strong>{{ __('Status') }}:</strong> {{ $isPaid ? __('Paid') : __($invoice->status?->label() ?? '') }}</div>
                @if ($invoice->ship_date)
                    <div><strong>{{ __('Event Date') }}:</strong> {{ $printDate($invoice->ship_date) }}</div>
                @else
                    <div><strong>{{ __('Due Date') }}:</strong> {{ $printDate($invoice->due_date) }}</div>
                @endif
                @if (optional($invoice->terms)->name)
                    <div><strong>{{ __('Terms') }}:</strong> {{ $invoice->terms->name }}</div>
                @endif
                @if (filled($invoice->customer_po))
                    <div><strong>{{ __('P.O. #') }}:</strong> {{ $invoice->customer_po }}</div>
                @endif
                @if (optional($invoice->salesRep)->display_name)
                    <div><strong>{{ __('Rep') }}:</strong> {{ $invoice->salesRep->display_name }}</div>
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
            <td style="width: 2%;"></td>
            @endif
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
            @unless ($rtl)
            <td style="width: 2%;"></td>
            <td style="width: 49%;" class="box">
                <div class="box-label">{{ __('INVOICE DETAILS') }}</div>
                @if (filled($paymentMethod))
                    <div><strong>{{ __('Payment Method') }}:</strong> {{ $paymentMethod }}</div>
                @endif
                    <div><strong>{{ __('Status') }}:</strong> {{ $isPaid ? __('Paid') : __($invoice->status?->label() ?? '') }}</div>
                @if ($invoice->ship_date)
                    <div><strong>{{ __('Event Date') }}:</strong> {{ $printDate($invoice->ship_date) }}</div>
                @else
                    <div><strong>{{ __('Due Date') }}:</strong> {{ $printDate($invoice->due_date) }}</div>
                @endif
                @if (optional($invoice->terms)->name)
                    <div><strong>{{ __('Terms') }}:</strong> {{ $invoice->terms->name }}</div>
                @endif
                @if (filled($invoice->customer_po))
                    <div><strong>{{ __('P.O. #') }}:</strong> {{ $invoice->customer_po }}</div>
                @endif
                @if (optional($invoice->salesRep)->display_name)
                    <div><strong>{{ __('Rep') }}:</strong> {{ $invoice->salesRep->display_name }}</div>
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
            @endunless
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                @if ($rtl)
                <th class="num" style="width: 12%;">{{ __('Total') }}</th>
                <th class="num" style="width: 11%;">{{ __('VAT Amount') }}</th>
                <th class="num" style="width: 8%;">{{ __('VAT%') }}</th>
                <th class="num" style="width: 12%;">{{ __('Taxable Value') }}</th>
                <th class="num" style="width: 12%;">{{ __('Price (Incl. VAT)') }}</th>
                @if ($settings->show_unit_column) <th class="num" style="width: 11%;">{{ __('Price') }}</th> @endif
                @if ($settings->show_qty_column) <th class="num" style="width: 6%;">{{ __('Qty') }}</th> @endif
                <th>{{ __('Description') }}</th>
                @else
                <th>{{ __('Description') }}</th>
                @if ($settings->show_qty_column) <th class="num" style="width: 6%;">{{ __('Qty') }}</th> @endif
                @if ($settings->show_unit_column) <th class="num" style="width: 11%;">{{ __('Price') }}</th> @endif
                <th class="num" style="width: 12%;">{{ __('Price (Incl. VAT)') }}</th>
                <th class="num" style="width: 12%;">{{ __('Taxable Value') }}</th>
                <th class="num" style="width: 8%;">{{ __('VAT%') }}</th>
                <th class="num" style="width: 11%;">{{ __('VAT Amount') }}</th>
                <th class="num" style="width: 12%;">{{ __('Total') }}</th>
                @endif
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
                    $rateCell = function ($taxCode) use ($fmtRate): ?string {
                        if ($taxCode === null) {
                            return null;
                        }
                        $rate = $taxCode->ratePercent();
                        // Fractional rates (e.g. QST 9.975) keep the code label so
                        // locale documents never emit a bare "9.975%" cell.
                        if (abs(round($rate, 2) - $rate) > 0.00001) {
                            return $taxCode->label();
                        }

                        return $fmtRate($rate);
                    };
                    $rates = array_filter([
                        $rateCell($line->taxCode),
                        $rateCell($line->secondaryTaxCode),
                    ]);
                @endphp
                <tr>
                    @if ($rtl)
                    <td class="num">{{ $money((int) $line->line_total_cents) }}</td>
                    <td class="num">{{ $money($taxCents) }}</td>
                    <td class="num">{{ $rates === [] ? '—' : implode(' + ', $rates) }}</td>
                    <td class="num">{{ $money((int) $line->line_subtotal_cents) }}</td>
                    <td class="num">{{ number_format($inclCents / 100, 2) }}</td>
                    @if ($settings->show_unit_column)
                        <td class="num">
                            {{ number_format($line->unit_price_cents / 100, 2) }}
                            @if ($line->line_discount_cents)
                                <div class="muted" style="font-size: 9px;">{{ __('less :amt disc', ['amt' => number_format($line->line_discount_cents / 100, 2)]) }}</div>
                            @endif
                        </td>
                    @endif
                    @if ($settings->show_qty_column)
                        <td class="num">{{ rtrim(rtrim((string) $line->quantity, '0'), '.') }}</td>
                    @endif
                    @endif
                    <td>
                        @if ($settings->show_item_column && optional($line->item)->name)
                            <div>{{ $line->item->name }}</div>
                        @endif
                        {!! \App\Support\Text\LineDescription::toHtml($line->description) !!}
                        @if ($settings->show_service_date_column && $line->service_date)
                            <div class="muted" style="font-size: 9px;">{{ __('Service date') }}: {{ $printDate($line->service_date) }}</div>
                        @endif
                    </td>
                    @unless ($rtl)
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
                    @endunless
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="full" style="margin-top: 14px;">
        <tr>
            @unless ($rtl)
            <td style="width: 52%;"></td>
            @endunless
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
                    @forelse ($taxSummary as $tax)
                        <tr>
                            <td>{{ LineTaxBreakdown::labelWithRate($tax['label'], $tax['rate']) }}</td>
                            <td class="num">{{ $tagged((int) $tax['tax_cents']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td>{{ __('VAT') }}</td>
                            <td class="num">{{ $tagged(0) }}</td>
                        </tr>
                    @endforelse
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
            @if ($rtl)
            <td style="width: 52%;"></td>
            @endif
        </tr>
    </table>

    @include('pdf.invoices.partials.payment-schedule')

    <div class="bank-above-ack">
        <div class="bank-title">{{ __('BANK DETAILS') }}:</div>
        @if (filled($settings->payment_instructions))
            <div class="bank-line" style="white-space: pre-line;">{{ $settings->payment_instructions }}</div>
        @else
            <div class="bank-line"><strong>{{ __('Account Name') }}:</strong> {{ $company->legal_name ?: $printCompanyName }}</div>
        @endif
        @if (filled($invoice->customer_message))
            <div class="notes">{{ $invoice->customer_message }}</div>
        @endif
        @if (filled($footerMessage))
            <div class="notes">{{ $footerMessage }}</div>
        @endif
    </div>

    <div class="ack">
        <div class="ack-title">{{ __('Client Acknowledgment') }}</div>
        <div class="ack-line">{{ __('Company & Client Name') }}: ________________________________</div>
        <div class="ack-line">{{ __('Contact') }}: ________________________________</div>
        <div class="ack-line">{{ __('Signature') }}: ________________________________</div>
    </div>

    @if (! empty($zatcaQrDataUri) || ! empty($publicQrDataUri))
        <div class="qr-corner">
            @if (! empty($zatcaQrDataUri))
                <img src="{{ $zatcaQrDataUri }}" alt="ZATCA QR" width="88" height="88" />
            @endif
            @if (! empty($publicQrDataUri))
                <img src="{{ $publicQrDataUri }}" width="88" height="88" alt="{{ __('Scan to verify this invoice') }}">
            @endif
        </div>
    @endif

    <div class="page-footer">
        <table class="full top">
            <tr>
                @if ($rtl)
                <td style="width: 40%;">
                    {{ __('Invoice No') }}: {{ $invoice->invoice_no }}
                </td>
                @endif
                <td style="width: 60%;" class="center">
                    <div>{{ $printCompanyName }}</div>
                </td>
                @unless ($rtl)
                <td style="width: 40%;" class="right">
                    {{ __('Invoice No') }}: {{ $invoice->invoice_no }}
                </td>
                @endunless
            </tr>
        </table>
    </div>
</body>
</html>
