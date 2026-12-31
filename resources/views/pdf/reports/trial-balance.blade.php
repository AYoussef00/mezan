@php
    $isPeriod = filled($start ?? null);
    $periodLabel = $isPeriod ? ($start.' to '.$asOf) : ('as of '.$asOf);
@endphp
@extends('pdf.reports._layout', [
    'title' => $title ?? 'Trial Balance',
    'period' => $periodLabel,
])

@section('content')
@php $fmt ??= new \App\Support\Reporting\ReportNumberFormat; @endphp
@if ($isPeriod)
<style>
    @page { margin: 20px 18px; size: A4 landscape; }
    table.data th, table.data td { padding: 4px 5px; font-size: 9px; }
</style>
<table class="data">
    <thead>
        <tr>
            <th rowspan="2">{{ __('Code') }}</th>
            <th rowspan="2">{{ __('Account') }}</th>
            <th rowspan="2">{{ __('Type') }}</th>
            <th class="num" colspan="2">{{ __('Opening') }}</th>
            <th class="num" colspan="2">{{ __('Period') }}</th>
            <th class="num" colspan="2">{{ __('Closing') }}</th>
        </tr>
        <tr>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['rows'] as $row)
            <tr>
                <td>{{ $row['code'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['type'] }}</td>
                <td class="num">{{ ! empty($row['opening_debit']) ? $fmt->format($row['opening_debit']) : '' }}</td>
                <td class="num">{{ ! empty($row['opening_credit']) ? $fmt->format($row['opening_credit']) : '' }}</td>
                <td class="num">{{ ! empty($row['period_debit']) ? $fmt->format($row['period_debit']) : '' }}</td>
                <td class="num">{{ ! empty($row['period_credit']) ? $fmt->format($row['period_credit']) : '' }}</td>
                <td class="num">{{ $row['debit'] ? $fmt->format($row['debit']) : '' }}</td>
                <td class="num">{{ $row['credit'] ? $fmt->format($row['credit']) : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="9" style="text-align:center; color:#6b7280;">{{ __('No activity in this period.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3" style="text-align:right;">{{ __('Totals') }}</td>
            <td class="num">{{ $fmt->format($report['totals']['opening_debit'] ?? 0) }}</td>
            <td class="num">{{ $fmt->format($report['totals']['opening_credit'] ?? 0) }}</td>
            <td class="num">{{ $fmt->format($report['totals']['period_debit'] ?? 0) }}</td>
            <td class="num">{{ $fmt->format($report['totals']['period_credit'] ?? 0) }}</td>
            <td class="num">{{ $fmt->format($report['totals']['debit']) }}</td>
            <td class="num">{{ $fmt->format($report['totals']['credit']) }}</td>
        </tr>
    </tfoot>
</table>
@if (($report['totals']['opening_debit'] ?? 0) !== ($report['totals']['opening_credit'] ?? 0)
    || ($report['totals']['period_debit'] ?? 0) !== ($report['totals']['period_credit'] ?? 0)
    || $report['totals']['debit'] !== $report['totals']['credit'])
    <div class="footer neg">{{ __('Trial balance is out of balance — this should never happen.') }}</div>
@endif
@else
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Code') }}</th>
            <th>{{ __('Account') }}</th>
            <th>{{ __('Type') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['rows'] as $row)
            <tr>
                <td>{{ $row['code'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['type'] }}</td>
                <td class="num">{{ $row['debit'] ? $fmt->format($row['debit']) : '' }}</td>
                <td class="num">{{ $row['credit'] ? $fmt->format($row['credit']) : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="5" style="text-align:center; color:#6b7280;">{{ __('No activity through this date.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3" style="text-align:right;">{{ __('Totals') }}</td>
            <td class="num">{{ $fmt->format($report['totals']['debit']) }}</td>
            <td class="num">{{ $fmt->format($report['totals']['credit']) }}</td>
        </tr>
    </tfoot>
</table>

@if ($report['totals']['debit'] !== $report['totals']['credit'])
    <div class="footer neg">{{ __('Trial balance is out of balance — this should never happen.') }}</div>
@endif
@endif
@endsection
