<?php

/**
 * Public marketing SEO defaults for mezan.
 * Measurement IDs stay empty unless set in the environment. Never invent them.
 */
return [

    'site_name' => 'ميزان | mezan',
    'site_name_en' => 'mezan',
    'default_title' => 'ميزان (mezan) | برنامج محاسبة سحابي وفوترة إلكترونية للشركات في السعودية',
    'default_description' => 'ميزان برنامج محاسبة سحابي متكامل للشركات والمنشآت في السعودية: الفوترة الإلكترونية، القيود المحاسبية، ضريبة القيمة المضافة، المخزون، نقاط البيع، والتقارير المالية. جرّبه مجاناً 14 يوماً.',

    /*
    | Short pitch shown under the title in WhatsApp / social link previews,
    | which cut off after about two lines.
    */
    'share_description' => 'محاسبة منشأتك كاملة في مكان واحد: فواتير إلكترونية، ضريبة القيمة المضافة، نقاط بيع ومخزون ورواتب. جرّبه مجاناً 14 يوماً.',

    /*
    | Absolute path under /public. Link-preview card: 1200×630 JPEG kept under
    | ~300 KB so WhatsApp shows it. Source: resources/og/share-card.html.
    */
    'og_image' => env('SEO_OG_IMAGE', '/marketing/og/mezan-share.jpg'),
    'og_image_width' => 1200,
    'og_image_height' => 630,

    'twitter_card' => 'summary_large_image',
    'og_locale' => 'ar_SA',
    'robots' => 'index,follow,max-image-preview:large',

    'contact_email' => env('SEO_CONTACT_EMAIL', 'hello@mezan.sa'),
    'contact_phone' => env('SEO_CONTACT_PHONE', '920000000'),
    'contact_locality' => 'الرياض',
    'contact_country' => 'SA',

    /*
    | Optional analytics — leave blank until real IDs exist.
    | CSP must be updated before enabling third-party scripts in enforce mode.
    */
    'google_analytics_id' => env('GOOGLE_ANALYTICS_ID', ''),
    'google_tag_manager_id' => env('GOOGLE_TAG_MANAGER_ID', ''),

    /*
    | Google Ads conversion tracking for the campaign pages: the account tag
    | (AW-XXXXXXXXX) and the label of the "lead" conversion action.
    | Ignored when GTM is set; configure the conversion inside GTM instead.
    */
    'google_ads_id' => env('GOOGLE_ADS_ID', ''),
    'google_ads_lead_label' => env('GOOGLE_ADS_LEAD_LABEL', ''),
];
