<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Payslip') }} — {{ $snapshot['employee_name'] ?? $profile?->contact?->display_name }}</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, sans-serif; color: #111; margin: 2rem; }
        h1 { font-size: 1.5rem; margin: 0 0 .25rem; }
        .muted { color: #555; font-size: .9rem; }
        table { width: 100%; border-collapse: collapse; margin-top: 1.5rem; }
        th, td { text-align: start; padding: .5rem .25rem; border-bottom: 1px solid #ddd; }
        th { font-size: .8rem; text-transform: uppercase; letter-spacing: .04em; color: #555; }
        .amount { text-align: end; font-variant-numeric: tabular-nums; }
        .totals td { font-weight: 600; border-bottom: none; padding-top: 1rem; }
        .meta { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem 2rem; margin-top: 1.25rem; }
        .meta div span { display: block; font-size: .75rem; color: #555; }
        @media print {
            body { margin: 0; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body data-test="hr-payslip">
    <p class="no-print muted">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </p>

    <h1>{{ __('Payslip') }}</h1>
    <p class="muted">{{ $company->name }}</p>

    <div class="meta">
        <div>
            <span>{{ __('Employee') }}</span>
            <strong>{{ $snapshot['employee_name'] ?? $profile?->contact?->display_name }}</strong>
        </div>
        <div>
            <span>{{ __('Employee number') }}</span>
            <strong>{{ $snapshot['employee_number'] ?? ($profile?->employee_number ?: '—') }}</strong>
        </div>
        <div>
            <span>{{ __('ID document') }}</span>
            <strong>
                {{ $profile?->id_document_type?->label() ?? __('ID number') }}:
                {{ $snapshot['national_id'] ?? ($profile?->national_id ?: '—') }}
            </strong>
        </div>
        <div>
            <span>{{ __('IBAN') }}</span>
            <strong>{{ $snapshot['iban'] ?? ($profile?->iban ?: '—') }}</strong>
        </div>
        <div>
            <span>{{ __('Period') }}</span>
            <strong class="tabular-nums">
                {{ $payRun->period_start->toDateString() }} → {{ $payRun->period_end->toDateString() }}
            </strong>
        </div>
        <div>
            <span>{{ __('Pay date') }}</span>
            <strong class="tabular-nums">{{ $payRun->pay_date->toDateString() }}</strong>
        </div>
    </div>

    @php
        $currency = strtoupper((string) ($line->currency ?: $company->currency_code ?: 'SAR'));
        $fmt = fn (int $cents) => number_format($cents / 100, 2).' '.$currency;
        $earnings = collect($snapshot['earnings'] ?? [])->filter(fn ($row) => (int) ($row['cents'] ?? 0) > 0);
    @endphp

    <table>
        <thead>
            <tr>
                <th>{{ __('Earnings') }}</th>
                <th class="amount">{{ __('Amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($earnings as $row)
                <tr>
                    <td>{{ __((string) ($row['label'] ?? $row['code'] ?? 'Earning')) }}</td>
                    <td class="amount">{{ $fmt((int) $row['cents']) }}</td>
                </tr>
            @empty
                <tr>
                    <td>{{ __('Basic salary') }}</td>
                    <td class="amount">{{ $fmt((int) $line->basic_cents) }}</td>
                </tr>
            @endforelse
            <tr class="totals">
                <td>{{ __('Gross') }}</td>
                <td class="amount">{{ $fmt((int) $line->gross_cents) }}</td>
            </tr>
            <tr class="totals">
                <td>{{ __('Net pay') }}</td>
                <td class="amount">{{ $fmt((int) $line->net_cents) }}</td>
            </tr>
        </tbody>
    </table>
</body>
</html>
