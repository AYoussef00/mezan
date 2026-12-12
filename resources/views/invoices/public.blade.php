<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $invoice->invoice_no }} — {{ config('app.name', 'MEZAN') }}</title>
    <style>
        :root {
            --ink: #0a0e24;
            --paper: #f4f1ea;
            --mint: #12b886;
            --gold: #e8a317;
            --card: #ffffff;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background: #f3f6f8;
            color: var(--ink);
            font-family: "Segoe UI", Tahoma, "Noto Naskh Arabic", sans-serif;
        }
        .wrap { max-width: 440px; margin: 0 auto; padding: 20px 16px 32px; }
        .banner {
            background: linear-gradient(135deg, #0f9f6e, #12b886 55%, #3ddc97);
            color: #fff;
            border-radius: 18px;
            padding: 18px 18px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            box-shadow: 0 10px 24px rgba(18, 184, 134, 0.25);
        }
        .banner h1 { margin: 0; font-size: 22px; line-height: 1.35; font-weight: 800; }
        .banner p { margin: 0 0 4px; font-size: 13px; opacity: 0.95; }
        .brand { font-size: 28px; font-weight: 800; letter-spacing: 0; }
        .cta {
            display: inline-block;
            margin-top: 10px;
            background: rgba(255, 255, 255, 0.2);
            color: #fff;
            text-decoration: none;
            border-radius: 999px;
            padding: 6px 14px;
            font-size: 13px;
            font-weight: 700;
        }
        .mark { text-align: center; margin: 28px 0 8px; }
        .mark span {
            width: 72px;
            height: 72px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: var(--mint);
            color: #fff;
            font-size: 40px;
            line-height: 1;
        }
        .mark.void span { background: var(--gold); }
        h2 { text-align: center; color: var(--mint); margin: 8px 0 18px; font-size: 26px; }
        .mark.void + h2 { color: #b45309; }
        .card {
            background: var(--card);
            border-radius: 16px;
            padding: 18px 16px;
            box-shadow: 0 8px 24px rgba(10, 14, 36, 0.06);
        }
        .card h3 { margin: 0 0 14px; font-size: 18px; }
        .row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            padding: 10px 0;
            border-top: 1px solid #eef2f4;
            font-size: 15px;
        }
        .row b { font-weight: 800; }
        .tick {
            flex: 0 0 auto;
            width: 22px;
            height: 22px;
            border-radius: 50%;
            background: var(--mint);
            color: #fff;
            text-align: center;
            line-height: 22px;
            font-size: 13px;
            margin-top: 2px;
        }
        .foot { text-align: center; color: #8b95a1; font-size: 13px; margin-top: 28px; }
    </style>
</head>
<body>
    @php
        $tradeName = $company->brand_name ?: $company->name;
        $when = $invoice->posted_at ?? $invoice->created_at;
        $stamp = trim(($invoice->invoice_date?->format('Y-m-d') ?? '').' '.($when?->timezone(config('app.timezone'))->format('H:i:s') ?? ''));
        $money = fn (int $cents) => number_format($cents / 100, 2).' '.($invoice->currency_code ?: $company->currency_code);
    @endphp
    <div class="wrap">
        <section class="banner">
            <div>
                <p>برنامج ميزان للفواتير</p>
                <h1>لإصدار الفواتير الإلكترونية</h1>
                <a class="cta" href="{{ route('home') }}">{{ __('Start for free') }}</a>
            </div>
            <div class="brand">ميزان</div>
        </section>

        <div class="mark {{ $verified ? '' : 'void' }}"><span>{{ $verified ? '✓' : '!' }}</span></div>
        <h2>{{ $verified ? __('Invoice verified') : __('This invoice was voided') }}</h2>

        <section class="card">
            <h3>{{ __('Invoice details') }}</h3>
            @foreach ([
                __('Trade name') => $tradeName,
                __('Customer name') => $invoice->contact?->display_name,
                __('Invoice number') => $invoice->invoice_no,
                __('Invoice status') => $statusLabel,
                __('Tax registration number') => $company->tax_number,
                __('Date and time') => $stamp,
                __('Invoice total') => $money((int) $invoice->total_cents),
                __('Tax total') => $money((int) $invoice->tax_cents),
                __('Balance Due') => $money($invoice->balanceCents()),
            ] as $label => $value)
                <div class="row">
                    <div><span>{{ $label }}:</span> <b @if (preg_match('/\d/u', (string) $value) === 1) dir="ltr" @endif>{{ filled($value) ? $value : '—' }}</b></div>
                    <div class="tick">✓</div>
                </div>
            @endforeach
        </section>

        <p class="foot">{{ __('Powered by Mezan') }}</p>
    </div>
</body>
</html>
