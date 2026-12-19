<!DOCTYPE html>
<html lang="{{ $documentLocale ?? 'en' }}" dir="{{ ($documentLocale ?? 'en') === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    @php use App\Support\Tax\LineTaxBreakdown; @endphp
    <title>{{ __('Invoice') }} {{ $invoice->invoice_no }} — {{ $company->name }}</title>
    {{--
        Mono: typewriter-style invoice. Bracket labels, hairline rules, monospace
        feel. Same data contract as Classic / Airy (InvoiceLayoutParityTest).
        DejaVu Sans first so Arabic (and Ar-PHP presentation forms) always paint.
        Mono only on numeric cells — DomPDF does not fall back fonts per glyph well.
    --}}
    @php
        $style = $style ?? null;
        $footerMessage = $style?->footer_message ?: $settings->footer_message;
    @endphp
    <style>
        @page { margin: 42px 48px 48px 48px; }
        body {
            font-family: DejaVu Sans, DejaVu Sans Mono, sans-serif;
            font-size: 10.5px;
            color: #111111;
            line-height: 1.45;
            @if (($documentLocale ?? 'en') === 'ar') direction: rtl; @endif
        }
        table { border-collapse: collapse; width: 100%; }
        .full { width: 100%; }
        .top td { vertical-align: top; padding: 0; }
        h1.title {
            font-family: DejaVu Sans, sans-serif;
            font-size: 42px;
            font-weight: bold;
            letter-spacing: 0.04em;
            margin: 0 0 18px 0;
            color: #111111;
        }
        .company-block { margin-bottom: 28px; }
        .company-name {
            font-family: DejaVu Sans, sans-serif;
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 0.06em;
            margin: 0 0 4px 0;
        }
        .company-block div { margin: 0; color: #222222; }
        .bracket {
            font-size: 9px;
            color: #8a8a8a;
            letter-spacing: 0.12em;
            margin: 0 0 6px 0;
        }
        .meta-grid td { vertical-align: top; padding: 0 16px 0 0; }
        .meta-grid td:last-child { padding-right: 0; }
        .meta-value {
            font-size: 11px;
            letter-spacing: 0.04em;
            margin: 0 0 3px 0;
        }
        .party div { margin: 0 0 2px 0; letter-spacing: 0.03em; }
        .rule {
            border: none;
            border-top: 1px solid #111111;
            margin: 22px 0 0 0;
        }
        table.lines { margin-top: 0; }
        table.lines thead th {
            font-size: 9px;
            font-weight: normal;
            color: #8a8a8a;
            letter-spacing: 0.14em;
            text-align: left;
            padding: 10px 6px 8px 0;
            border-bottom: 1px solid #111111;
        }
        table.lines thead th.num,
        table.lines td.num { text-align: right; white-space: nowrap; }
        table.lines td {
            padding: 10px 6px 8px 0;
            vertical-align: top;
            letter-spacing: 0.03em;
            font-size: 10.5px;
        }
        table.lines tbody tr:first-child td { padding-top: 12px; }
        .item { font-weight: bold; }
        .muted { color: #666666; font-size: 9px; letter-spacing: 0; }
        table.totals { width: 42%; margin-left: 58%; margin-top: 14px; }
        table.totals td {
            padding: 4px 0;
            letter-spacing: 0.08em;
            font-size: 10.5px;
        }
        table.totals td.num {
            font-family: DejaVu Sans Mono, DejaVu Sans, monospace;
            text-align: right;
            letter-spacing: 0.02em;
        }
        table.totals tr.grand td {
            font-family: DejaVu Sans, sans-serif;
            font-weight: bold;
            font-size: 13px;
            padding-top: 8px;
            border-top: 1px solid #111111;
        }
        .extras { margin-top: 16px; font-size: 9.5px; color: #444444; }
        .extras .k { color: #8a8a8a; letter-spacing: 0.1em; padding-right: 10px; }
        @if (($documentLocale ?? 'en') === 'ar')
        table { direction: rtl; }
        .meta-grid td { padding: 0 0 0 16px; }
        .meta-grid td:last-child { padding-left: 0; padding-right: 0; }
        table.lines thead th { text-align: right; padding: 10px 0 8px 6px; }
        table.lines td { padding: 10px 0 8px 6px; }
        table.lines thead th.num,
        table.lines td.num,
        table.totals td.num { text-align: left; direction: ltr; unicode-bidi: isolate; }
        table.totals { margin-left: 0; margin-right: 58%; }
        .extras .k { padding-right: 0; padding-left: 10px; }
        @endif
        .bank {
            margin-top: 36px;
            max-width: 70%;
        }
        .bank .body {
            white-space: pre-line;
            letter-spacing: 0.04em;
            font-size: 10px;
            line-height: 1.55;
        }
        .message {
            margin-top: 18px;
            white-space: pre-line;
            font-size: 10px;
            letter-spacing: 0.04em;
            max-width: 78%;
            line-height: 1.55;
        }
        .thanks {
            margin-top: 28px;
            font-family: DejaVu Sans, sans-serif;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 0.08em;
        }
        .logo { max-height: 48px; max-width: 180px; margin-bottom: 10px; }
        .regs { margin-top: 14px; font-size: 9px; color: #555555; }
    </style>
</head>
<body>
    @php
        $currencySymbol = \App\Support\Currency::symbol($invoice->currency_code ?: $company->currency_code);
        $dateFormat = $company->jurisdiction->shortDateFormat();
        $money = fn (int $cents) => number_format($cents / 100, 2);
        $contact = $invoice->contact;

        $person = trim(($contact?->first_name ?? '').' '.($contact?->last_name ?? ''));
        $organisation = $contact?->company_name ?: $contact?->display_name;
        $billLines = collect([
            $person !== '' ? $person : $contact?->display_name,
            $person !== '' && $organisation && mb_strtolower((string) $organisation) !== mb_strtolower($person) ? $organisation : null,
            $contact?->billing_line1,
            $contact?->billing_line2,
            \App\Support\Contacts\AddressLines::locality($contact?->billing_city, $contact?->billing_region, $contact?->billing_postal_code, $contact?->billing_country, $company),
        ])->filter()->unique()->values();

        $shipLines = collect([
            $contact?->shipping_line1,
            $contact?->shipping_line2,
            \App\Support\Contacts\AddressLines::locality($contact?->shipping_city, $contact?->shipping_region, $contact?->shipping_postal_code, $contact?->shipping_country, $company),
        ])->filter()->values();

        $shipping = array_filter([
            __('Ship Date') => $invoice->ship_date ? \App\Support\Locales::formatDate($invoice->ship_date, $dateFormat) : null,
            __('Ship Via') => $invoice->ship_via,
            __('F.O.B.') => $invoice->fob,
            __('Tracking #') => $invoice->tracking_no,
        ], fn ($value) => filled($value));

        $showItem = (bool) $settings->show_item_column;
        $showQty = (bool) $settings->show_qty_column;
        $showRate = (bool) $settings->show_unit_column;
        $showTax = (bool) $settings->show_tax_column;
        $hasDiscount = (int) ($invoice->document_discount_cents ?? 0) !== 0;
        $paid = (int) $invoice->amount_paid_cents;
        $credits = (int) $invoice->reconciled_cents;
        $logo = ($style?->show_logo ?? $settings->show_logo) ? $company->documentLogoDataUri() : null;

        $qty = function ($q): string {
            $q = (float) $q;
            if (floor($q) === $q) {
                return number_format($q, 0, '.', ',');
            }
            $text = rtrim(number_format($q, 4, '.', ','), '0');

            return strlen(substr(strrchr($text, '.'), 1)) < 2 ? number_format($q, 2, '.', ',') : $text;
        };

        $companyLines = collect([
            $settings->show_company_name ? $company->name : null,
            $settings->show_legal_name && filled($company->legal_name) && $company->legal_name !== $company->name
                ? $company->legal_name
                : null,
            $settings->show_company_address ? $company->address_line1 : null,
            $settings->show_company_address ? $company->address_line2 : null,
            $settings->show_company_address
                ? \App\Support\Contacts\AddressLines::locality($company->address_city, $company->address_region, $company->address_postal_code, $company->address_country, $company)
                : null,
            $settings->show_company_phone && filled($company->phone) ? $company->phone : null,
            $settings->show_company_email && filled($company->email) ? $company->email : null,
            $settings->show_company_website && filled($company->website) ? $company->website : null,
        ])->filter()->values();
    @endphp

    <h1 class="title">{{ __('INVOICE') }}</h1>

    <table class="full top">
        <tr>
            <td style="width: 70%;">
                <div class="company-block">
                    @if ($logo)
                        <img src="{{ $logo }}" class="logo" alt="{{ $company->name }}">
                    @endif
                    @foreach ($companyLines as $i => $line)
                        @if ($i === 0)
                            <div class="company-name">{{ $line }}</div>
                        @else
                            <div>{{ $line }}</div>
                        @endif
                    @endforeach
                </div>
            </td>
            <td style="width: 30%;"></td>
        </tr>
    </table>

    <table class="full meta-grid">
        <tr>
            <td style="width: 28%;">
                <div class="bracket">[ {{ __('Invoice') }} ]</div>
                <div class="meta-value">{{ $invoice->invoice_no }}</div>
                <div class="meta-value">{{ \App\Support\Locales::documentDate($invoice->invoice_date, $dateFormat, $company) }}</div>
                @if ($invoice->terms)
                    <div class="meta-value">{{ $invoice->terms->name }}</div>
                @endif
                @if (filled($invoice->customer_po))
                    <div class="meta-value">{{ __('P.O. #') }} {{ $invoice->customer_po }}</div>
                @endif
                @if ($invoice->salesRep)
                    <div class="meta-value">{{ __('Rep') }} {{ $invoice->salesRep->display_name }}</div>
                @endif
            </td>
            <td style="width: 36%;">
                <div class="bracket">[ {{ __('To') }} ]</div>
                <div class="party">
                    @foreach ($billLines as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                </div>
                @if ($shipLines->isNotEmpty())
                    <div class="bracket" style="margin-top: 14px;">[ {{ __('Ship To') }} ]</div>
                    <div class="party">
                        @foreach ($shipLines as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </div>
                @endif
            </td>
            <td style="width: 18%;">
                <div class="bracket">[ {{ __('Issued') }} ]</div>
                <div class="meta-value">{{ \App\Support\Locales::documentDate($invoice->invoice_date, $dateFormat, $company) }}</div>
            </td>
            <td style="width: 18%;">
                @if ($invoice->due_date)
                    <div class="bracket">[ {{ __('Due') }} ]</div>
                    <div class="meta-value">{{ \App\Support\Locales::documentDate($invoice->due_date, $dateFormat, $company) }}</div>
                @endif
            </td>
        </tr>
    </table>

    @if ($shipping !== [])
        <table class="extras">
            <tr>
                @foreach ($shipping as $label => $value)
                    <td><span class="k">{{ $label }}</span> {{ $value }}</td>
                @endforeach
            </tr>
        </table>
    @endif

    <hr class="rule">

    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('Description') }}</th>
                @if ($showTax) <th style="width: 10%;">{{ __('Tax') }}</th> @endif
                @if ($showQty) <th class="num" style="width: 8%;">#</th> @endif
                @if ($showRate) <th class="num" style="width: 14%;">{{ __('Price') }}</th> @endif
                <th class="num" style="width: 14%;">{{ __('Total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->lines as $line)
                @if ($settings->hide_zero_qty_lines && (float) $line->quantity == 0.0 && (int) $line->line_subtotal_cents === 0)
                    @continue
                @endif
                <tr>
                    <td>
                        @if ($showItem && $line->item)
                            <div class="item">{{ $line->item->name }}</div>
                        @endif
                        @if (filled($line->description))
                            <div>{!! \App\Support\Text\LineDescription::toHtml($line->description) !!}</div>
                        @endif
                        @if ($settings->show_service_date_column && $line->service_date)
                            <div class="muted">{{ __('Service date') }}: {{ \App\Support\Locales::formatDate($line->service_date, $dateFormat) }}</div>
                        @endif
                    </td>
                    @if ($showTax) <td>{{ optional($line->taxCode)->label() }}</td> @endif
                    @if ($showQty) <td class="num">{{ $qty($line->quantity) }}</td> @endif
                    @if ($showRate)
                        <td class="num">
                            {{ $money((int) $line->unit_price_cents) }}
                            @if ($line->line_discount_cents)
                                <div class="muted">{{ __('less :amt disc', ['amt' => $money((int) $line->line_discount_cents)]) }}</div>
                            @endif
                        </td>
                    @endif
                    <td class="num">{{ $money((int) $line->line_subtotal_cents) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <hr class="rule">

    <table class="totals">
        <tr>
            <td>{{ __('Subtotal') }}</td>
            <td class="num">{{ $money((int) $invoice->subtotal_cents) }}</td>
        </tr>
        @if ($hasDiscount)
            <tr>
                <td>{{ __('Discount') }}</td>
                <td class="num">-{{ $money((int) $invoice->document_discount_cents) }}</td>
            </tr>
        @endif
        @foreach ($taxSummary as $tax)
            <tr>
                <td>{{ LineTaxBreakdown::labelWithRate($tax['label'], $tax['rate']) }}</td>
                <td class="num">{{ $money((int) $tax['tax_cents']) }}</td>
            </tr>
        @endforeach
        <tr class="grand">
            <td>{{ __('Total') }}</td>
            <td class="num">{{ $currencySymbol }}{{ $money((int) $invoice->total_cents) }}</td>
        </tr>
        @if ($paid > 0)
            <tr>
                <td>{{ __('Payment') }}</td>
                <td class="num">-{{ $money($paid) }}</td>
            </tr>
        @endif
        @if ($credits > 0)
            <tr>
                <td>{{ __('Credits and adjustments') }}</td>
                <td class="num">-{{ $money($credits) }}</td>
            </tr>
        @endif
        @if ($paid > 0 || $credits > 0)
            <tr>
                <td>{{ __('Balance Due') }}</td>
                <td class="num">{{ $currencySymbol }}{{ $money((int) $invoice->balanceCents()) }}</td>
            </tr>
        @endif
    </table>

    @include('pdf.invoices.partials.payment-schedule')

    @if ($invoice->balanceCents() > 0 && filled($settings->payment_instructions))
        <div class="bank">
            <div class="bracket">[ {{ __('Bank Info') }} ]</div>
            <div class="body">{{ $settings->payment_instructions }}</div>
        </div>
    @endif

    @if (filled($invoice->customer_message))
        <div class="message">{{ $invoice->customer_message }}</div>
    @endif

    @if (filled($footerMessage))
        <div class="message">{{ $footerMessage }}</div>
    @endif

    <div class="regs">
        @include('pdf.invoices.partials.tax-numbers')
        @if (! empty($zatcaQrDataUri))
            <div style="margin-top: 10px;">
                <img src="{{ $zatcaQrDataUri }}" alt="ZATCA QR" width="100" height="100" />
            </div>
        @endif
    </div>

    <div class="thanks">{{ __('Thank you for your business!') }}</div>
</body>
</html>
