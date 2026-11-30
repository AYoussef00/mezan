<?php

/**
 * Public marketing SEO defaults for MIZAN.
 * Measurement IDs stay empty unless set in the environment — never invent them.
 */
return [

    'site_name' => 'ميزان',
    'site_name_en' => 'MIZAN',
    'default_title' => 'برنامج محاسبة سحابي للشركات في السعودية | ميزان',
    'default_description' => 'ميزان نظام محاسبي سحابي يساعد المنشآت في السعودية على إدارة الحسابات والفواتير والمبيعات والمشتريات ومتابعة التقارير المالية من مكان واحد.',

    /*
    | Absolute path under /public. Prefer a dedicated 1200×630 asset when available.
    | Until then the wordmark is used so og:image is never empty.
    */
    'og_image' => env('SEO_OG_IMAGE', '/logo/mezan-wordmark-v4.png'),

    'twitter_card' => 'summary_large_image',
    'og_locale' => 'ar_SA',
    'robots' => 'index,follow,max-image-preview:large',

    'contact_email' => env('SEO_CONTACT_EMAIL', 'hello@mizan.sa'),
    'contact_phone' => env('SEO_CONTACT_PHONE', '920000000'),
    'contact_locality' => 'الرياض',
    'contact_country' => 'SA',

    /*
    | Optional analytics — leave blank until real IDs exist.
    | CSP must be updated before enabling third-party scripts in enforce mode.
    */
    'google_analytics_id' => env('GOOGLE_ANALYTICS_ID', ''),
    'google_tag_manager_id' => env('GOOGLE_TAG_MANAGER_ID', ''),
];
