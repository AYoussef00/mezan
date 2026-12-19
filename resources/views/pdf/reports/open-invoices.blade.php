@extends('pdf.reports._layout', [
    'title' => $title ?? 'Open Invoices',
    'period' => 'as of '.$asOf,
])

@section('content')
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Invoice') }}</th>
            <th>{{ __('Customer') }}</th>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Due') }}</th>
            <th class="num">{{ __('Total') }}</th>
            <th class="num">{{ __('Paid') }}</th>
            <th class="num">{{ __('Balance') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['rows'] as $row)
            <tr>
                <td>{{ $row['invoice_no'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ \App\Support\Locales::displayDate($row['invoice_date']) }}</td>
                <td>{{ \App\Support\Locales::displayDate($row['due_date'] ?? null) }}{{ $row['days_overdue'] > 0 ? ' ('.$row['days_overdue'].'d)' : '' }}</td>
                <td class="num">{{ number_format($row['total'] / 100, 2) }}</td>
                <td class="num">{{ number_format($row['paid'] / 100, 2) }}</td>
                <td class="num">{{ number_format($row['balance'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" style="text-align:center; color:#6b7280;">{{ __('No open invoices as of this date.') }}</td></tr>
        @endforelse
    </tbody>
    @if (! empty($report['rows']))
        <tfoot>
            <tr>
                <td colspan="4" style="text-align:right;">{{ trans_choice(':count open invoice|:count open invoices', $report['totals']['count'], ['count' => $report['totals']['count']]) }}</td>
                <td class="num">{{ number_format($report['totals']['total'] / 100, 2) }}</td>
                <td class="num">{{ number_format($report['totals']['paid'] / 100, 2) }}</td>
                <td class="num">{{ number_format($report['totals']['balance'] / 100, 2) }}</td>
            </tr>
        </tfoot>
    @endif
</table>
@endsection
