@php
    $gaId = trim((string) config('seo.google_analytics_id'));
    $gtmId = trim((string) config('seo.google_tag_manager_id'));
    $adsId = trim((string) config('seo.google_ads_id'));
    $tagId = $gaId !== '' ? $gaId : $adsId;
    $askConsent = ($askConsent ?? false) && ($gtmId !== '' || $tagId !== '');
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp

{{-- Event bus for CRO; works without GA/GTM. Never send form field values. --}}
<script @if ($nonce) nonce="{{ $nonce }}" @endif>
    window.dataLayer = window.dataLayer || [];
    window.mezanTrack = function (eventName, params) {
        if (!eventName) return;
        var payload = Object.assign({ event: eventName }, params || {});
        window.dataLayer.push(payload);
        if (typeof window.gtag === 'function') {
            window.gtag('event', eventName, params || {});
        }
    };
</script>

@if ($askConsent)
    {{-- Google Consent Mode v2: ad and analytics cookies wait for the visitor's choice. --}}
    <script @if ($nonce) nonce="{{ $nonce }}" @endif>
        (function () {
            function consent() { window.dataLayer.push(arguments); }
            var choice = null;
            try { choice = window.localStorage.getItem('mezan_consent'); } catch (e) {}
            var state = choice === 'all' ? 'granted' : 'denied';
            consent('consent', 'default', {
                ad_storage: state,
                ad_user_data: state,
                ad_personalization: state,
                analytics_storage: state,
                wait_for_update: 500
            });
        })();
    </script>
@endif

@if ($gtmId !== '')
    <!-- Google Tag Manager -->
    <script @if ($nonce) nonce="{{ $nonce }}" @endif>
        (function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});
        var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';
        j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
        })(window,document,'script','dataLayer',@json($gtmId));
    </script>
@elseif ($tagId !== '')
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ urlencode($tagId) }}" @if ($nonce) nonce="{{ $nonce }}" @endif></script>
    <script @if ($nonce) nonce="{{ $nonce }}" @endif>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        @if ($gaId !== '')
            gtag('config', @json($gaId), { anonymize_ip: true });
        @endif
        @if ($adsId !== '')
            gtag('config', @json($adsId), { allow_enhanced_conversions: true });
        @endif
    </script>
@endif
