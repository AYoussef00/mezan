<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    @php use App\Support\Tax\LineTaxBreakdown; @endphp
    <title>{{ __('Purchase Order') }} {{ $purchaseOrder->po_no }} — {{ $company->name }}</title>
    {{--
        Purchase-order print layout aligned with the sales-quotation estimate:
        brown frame, centered title, From/To, itemized table with tan summary,
        terms, and signature lines. DomPDF-safe DejaVu Sans for Arabic.
    --}}
    <style>
        @page { margin: 28px 28px; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #1a1a1a;
            line-height: 1.4;
        }
        .frame {
            border: 2px solid #8B6914;
            padding: 22px 24px 20px 24px;
        }
        .center { text-align: center; }
        h1.title {
            font-size: 26px;
            font-weight: bold;
            color: #8B6914;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            margin: 4px 0 14px 0;
        }
        .meta-line {
            font-size: 11px;
            margin: 2px 0;
            color: #222222;
        }
        .meta-line strong { font-weight: bold; }
        table { border-collapse: collapse; width: 100%; }
        .parties { margin-top: 22px; margin-bottom: 12px; }
        .parties td { vertical-align: top; width: 50%; padding: 0 10px 0 0; }
        .parties td:last-child { padding: 0 0 0 10px; }
        .party-label {
            font-size: 12px;
            font-weight: bold;
            color: #8B6914;
            margin: 0 0 6px 0;
        }
        .party-name {
            font-size: 12px;
            font-weight: bold;
            margin: 0 0 3px 0;
        }
        .party div { margin: 0 0 2px 0; color: #333333; }
        .ship-block { margin: 0 0 16px 0; }
        .section-title {
            font-size: 12px;
            font-weight: bold;
            color: #8B6914;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 6px 0 8px 0;
        }
        table.lines { width: 100%; border: 1px solid #8B6914; }
        table.lines thead th {
            background: #8B6914;
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            text-align: left;
            padding: 8px 8px;
            border: 1px solid #8B6914;
        }
        table.lines thead th.num,
        table.lines td.num { text-align: right; white-space: nowrap; }
        table.lines td {
            padding: 7px 8px;
            border: 1px solid #c9b896;
            vertical-align: top;
            font-size: 11px;
        }
        table.lines tbody tr:nth-child(even) td { background: #faf6ef; }
        .muted { color: #666666; font-size: 9px; }
        table.summary { width: 100%; border: 1px solid #8B6914; border-top: none; }
        table.summary td {
            background: #E8D5B5;
            padding: 7px 10px;
            border: 1px solid #c9b896;
            font-size: 11px;
        }
        table.summary td.num { text-align: right; white-space: nowrap; }
        table.summary td.label { text-align: right; font-weight: bold; width: 78%; }
        table.summary tr.grand td {
            background: #dcc49a;
            font-weight: bold;
            font-size: 12px;
        }
        .terms { margin-top: 18px; }
        .terms ul {
            margin: 6px 0 0 16px;
            padding: 0;
            color: #333333;
        }
        .terms li { margin: 0 0 4px 0; }
        .signs { margin-top: 28px; }
        .signs td {
            width: 50%;
            vertical-align: bottom;
            padding: 0 16px 0 0;
        }
        .signs td:last-child { padding: 0 0 0 16px; }
        .sign-line {
            border-top: 1px solid #8B6914;
            margin-top: 42px;
            padding-top: 6px;
        }
        .sign-role {
            font-size: 10px;
            font-weight: bold;
            color: #8B6914;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .sign-name { font-size: 11px; margin-top: 2px; }
        .regs { margin-top: 16px; font-size: 9px; color: #555555; }
        .logo { max-height: 48px; max-width: 180px; margin-bottom: 8px; }
    </style>
    @include('pdf.partials.rtl')
</head>
<body>
    @php
        $currencySymbol = \App\Support\Currency::symbol($purchaseOrder->currency_code ?? $company->currency_code);
        $dateFormat = $company->jurisdiction->shortDateFormat();
        $money = fn (int $cents) => number_format($cents / 100, 2);
        $vendor = $purchaseOrder->contact;

        $fromLines = collect([
            $settings->show_company_name ? $company->name : null,
            $settings->show_legal_name && filled($company->legal_name) && $company->legal_name !== $company->name
                ? $company->legal_name
                : null,
            $settings->show_company_address ? $company->address_line1 : null,
            $settings->show_company_address ? $company->address_line2 : null,
            $settings->show_company_address
                ? \App\Support\Contacts\AddressLines::locality($company->address_city, $company->address_region, $company->address_postal_code, $company->address_country, $company)
                : null,
            $settings->show_company_phone && filled($company->phone) ? __('Phone').': '.$company->phone : null,
            $settings->show_company_email && filled($company->email) ? __('Email').': '.$company->email : null,
            $settings->show_company_website && filled($company->website) ? $company->website : null,
        ])->filter()->values();

        $vendorPerson = trim(($vendor?->first_name ?? '').' '.($vendor?->last_name ?? ''));
        $vendorOrg = $vendor?->company_name ?: $vendor?->display_name;
        $vendorName = $vendorPerson !== '' ? $vendorPerson : ($vendorOrg ?: $vendor?->display_name);
        $toLines = collect([
            $vendorPerson !== '' && $vendorOrg && mb_strtolower((string) $vendorOrg) !== mb_strtolower($vendorPerson)
                ? $vendorOrg
                : null,
            $vendor?->billing_line1,
            $vendor?->billing_line2,
            \App\Support\Contacts\AddressLines::locality($vendor?->billing_city, $vendor?->billing_region, $vendor?->billing_postal_code, $vendor?->billing_country, $company),
            filled($vendor?->phone) ? __('Phone').': '.$vendor->phone : null,
            filled($vendor?->email) ? __('Email').': '.$vendor->email : null,
        ])->filter()->values();

        $shipLines = collect([
            $purchaseOrder->ship_to,
            $company->address_line1,
            \App\Support\Contacts\AddressLines::locality($company->address_city, $company->address_region, $company->address_postal_code, $company->address_country, $company),
        ])->filter()->values();

        $showItem = (bool) $settings->show_item_column;
        $showQty = (bool) $settings->show_qty_column;
        $showTax = (bool) $settings->show_tax_column;
        $logo = $settings->show_logo ? $company->documentLogoDataUri() : null;

        $qty = function ($q): string {
            $q = (float) $q;
            if (floor($q) === $q) {
                return number_format($q, 0, '.', ',');
            }
            $text = rtrim(number_format($q, 4, '.', ','), '0');

            return strlen(substr(strrchr($text, '.'), 1)) < 2 ? number_format($q, 2, '.', ',') : $text;
        };

        $termsItems = collect([
            $purchaseOrder->terms ? __('Payment Terms').': '.$purchaseOrder->terms->name : null,
            $purchaseOrder->expected_date
                ? __('Expected').': '.\App\Support\Locales::formatDate($purchaseOrder->expected_date, $dateFormat)
                : null,
            filled($purchaseOrder->vendor_message) ? $purchaseOrder->vendor_message : null,
        ])->filter()->values();
    @endphp

    <div class="frame">
        <div class="center">
            @if ($logo)
                <img src="{{ $logo }}" class="logo" alt="{{ $company->name }}">
            @endif
            <h1 class="title">{{ __('PURCHASE ORDER') }}</h1>
            <div class="meta-line"><strong>{{ __('PO #') }}:</strong> {{ $purchaseOrder->po_no }}</div>
            <div class="meta-line"><strong>{{ __('Date') }}:</strong> {{ \App\Support\Locales::formatDate($purchaseOrder->po_date, $dateFormat) }}</div>
            @if ($purchaseOrder->expected_date)
                <div class="meta-line"><strong>{{ __('Expected') }}:</strong> {{ \App\Support\Locales::formatDate($purchaseOrder->expected_date, $dateFormat) }}</div>
            @endif
        </div>

        <table class="parties">
            <tr>
                <td>
                    <div class="party-label">{{ __('From') }}</div>
                    @foreach ($fromLines as $i => $line)
                        @if ($i === 0)
                            <div class="party-name">{{ $line }}</div>
                        @else
                            <div>{{ $line }}</div>
                        @endif
                    @endforeach
                </td>
                <td>
                    <div class="party-label">{{ __('Vendor') }}</div>
                    @if ($vendorName)
                        <div class="party-name">{{ $vendorName }}</div>
                    @endif
                    @foreach ($toLines as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                </td>
            </tr>
        </table>

        @if ($shipLines->isNotEmpty())
            <div class="ship-block">
                <div class="party-label">{{ __('Ship To') }}</div>
                @foreach ($shipLines as $line)
                    <div>{{ $line }}</div>
                @endforeach
            </div>
        @endif

        <div class="section-title">{{ __('Itemized Order Details') }}:</div>

        <table class="lines">
            <thead>
                <tr>
                    <th>{{ __('Item Description') }}</th>
                    @if ($showTax) <th style="width: 10%;">{{ __('Tax') }}</th> @endif
                    @if ($showQty) <th class="num" style="width: 12%;">{{ __('Quantity') }}</th> @endif
                    <th class="num" style="width: 16%;">{{ __('Unit Price') }} ({{ $currencySymbol }})</th>
                    <th class="num" style="width: 16%;">{{ __('Total Price') }} ({{ $currencySymbol }})</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($purchaseOrder->lines as $line)
                    <tr>
                        <td>
                            @if ($showItem && $line->item)
                                <div style="font-weight: bold;">{{ $line->item->name }}</div>
                            @endif
                            @if (filled($line->description))
                                <div>{{ $line->description }}</div>
                            @elseif (! ($showItem && $line->item))
                                <div>—</div>
                            @endif
                        </td>
                        @if ($showTax)
                            <td>{{ optional($line->taxCode)->label() }}</td>
                        @endif
                        @if ($showQty)
                            <td class="num">{{ $qty($line->quantity) }}</td>
                        @endif
                        <td class="num">
                            {{ $money((int) $line->unit_price_cents) }}
                            @if ($line->line_discount_cents)
                                <div class="muted">{{ __('less :amt disc', ['amt' => $money((int) $line->line_discount_cents)]) }}</div>
                            @endif
                        </td>
                        <td class="num">{{ $money((int) $line->line_subtotal_cents) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4">—</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <table class="summary">
            <tr>
                <td class="label">{{ __('Subtotal') }}:</td>
                <td class="num">{{ $money((int) $purchaseOrder->subtotal_cents) }}</td>
            </tr>
            @foreach ($taxSummary as $tax)
                <tr>
                    <td class="label">{{ LineTaxBreakdown::labelWithRate($tax['label'], $tax['rate']) }}:</td>
                    <td class="num">{{ $money((int) $tax['tax_cents']) }}</td>
                </tr>
            @endforeach
            <tr class="grand">
                <td class="label">{{ __('Total Amount') }}:</td>
                <td class="num">{{ $currencySymbol }}{{ $money((int) $purchaseOrder->total_cents) }}</td>
            </tr>
        </table>

        @if ($termsItems->isNotEmpty() || filled($settings->footer_message))
            <div class="terms">
                <div class="section-title">{{ __('Terms and Conditions') }}:</div>
                <ul>
                    @foreach ($termsItems as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                    @if (filled($settings->footer_message))
                        @foreach (preg_split('/\R/u', trim((string) $settings->footer_message)) as $footerLine)
                            @if (filled($footerLine))
                                <li>{{ $footerLine }}</li>
                            @endif
                        @endforeach
                    @endif
                </ul>
            </div>
        @endif

        <table class="signs">
            <tr>
                <td>
                    <div class="sign-line">
                        <div class="sign-role">{{ __('Prepared By') }}</div>
                        <div class="sign-name">{{ $company->name }}</div>
                    </div>
                </td>
                <td>
                    <div class="sign-line">
                        <div class="sign-role">{{ __('Approved By') }}</div>
                        <div class="sign-name">{{ $vendorName ?: '—' }}</div>
                    </div>
                </td>
            </tr>
        </table>

        <div class="regs">
            @include('pdf.partials.registration-numbers')
        </div>
    </div>
</body>
</html>
