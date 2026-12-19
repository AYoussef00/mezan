{{--
    DomPDF does not reliably reverse columns from the html dir attribute alone.
    Arabic documents set table direction and flip physical alignment so the
    first column starts on the right and amounts stay in Latin digits.
--}}
@if (\App\Support\Locales::isRtl())
    <style>
        body, table { direction: rtl; }
        table thead th { text-align: right; }
        th.num, td.num, .num {
            direction: ltr;
            unicode-bidi: isolate;
            text-align: left;
        }
        table.totals {
            margin-left: 0 !important;
            margin-right: 55% !important;
        }
        .generated { text-align: left; }
        td[style*="text-align:right"],
        td[style*="text-align: right"],
        th[style*="text-align:right"],
        th[style*="text-align: right"] { text-align: left; }
        table.summary td.label { text-align: left; }
        table.toc td.page { text-align: left; }
    </style>
@endif
