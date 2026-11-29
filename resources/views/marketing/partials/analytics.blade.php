@php
    $gaId = trim((string) config('seo.google_analytics_id'));
    $gtmId = trim((string) config('seo.google_tag_manager_id'));
@endphp

{{-- Event bus for CRO; works without GA/GTM. Never send form field values. --}}
<script>
    window.dataLayer = window.dataLayer || [];
    window.mizanTrack = function (eventName, params) {
        if (!eventName) return;
        var payload = Object.assign({ event: eventName }, params || {});
        window.dataLayer.push(payload);
        if (typeof window.gtag === 'function') {
            window.gtag('event', eventName, params || {});
        }
    };
</script>

@if ($gtmId !== '')
    <!-- Google Tag Manager -->
    <script>
        (function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});
        var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';
        j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
        })(window,document,'script','dataLayer',@json($gtmId));
    </script>
@elseif ($gaId !== '')
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ urlencode($gaId) }}"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        gtag('config', @json($gaId), { anonymize_ip: true });
    </script>
@endif
