<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0a0e24">
    <title>{{ __('pos.app_name') }} · {{ $company->brandDisplayName() }}</title>
    <link rel="manifest" href="{{ route('pos.manifest', $company) }}">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    @fonts
    @vite(['resources/css/pos.css', 'resources/js/pos/app.js'])
    @php($posConfig = $config + ['worker' => route('pos.worker', $company), 'i18n' => trans('pos.ui')])
    <script nonce="{{ Vite::cspNonce() }}">
        window.posConfig = @json($posConfig);
    </script>
</head>
<body class="pos">
    <div id="pos-app" class="pos-app" aria-live="polite">
        <div class="pos-splash">
            <div class="pos-splash__mark">{{ __('pos.app_name') }}</div>
            <div class="pos-muted">{{ __('pos.ui.loading') }}</div>
        </div>
    </div>
    <noscript>{{ __('pos.ui.needs_js') }}</noscript>
</body>
</html>
