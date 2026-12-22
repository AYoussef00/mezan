<?php

/**
 * Public marketing content that is edited more often than page copy.
 * Replace names, roles, and photos here when the real team is confirmed.
 */
return [

    /*
    | Comma-separated inboxes told about every campaign lead, on top of the
    | site admins. Leave empty to notify site admins only.
    */
    'leads_notify' => env('MARKETING_LEADS_NOTIFY', ''),

    'team' => [
        [
            'photo' => 'marketing/team/faisal-alharbi.jpg',
            'name' => [
                'ar' => 'فيصل الحربي',
                'en' => 'Faisal Al-Harbi',
            ],
            'role' => [
                'ar' => 'الرئيس التنفيذي',
                'en' => 'Chief Executive Officer',
            ],
            'focus' => [
                'ar' => 'يقود رؤية mezan ويقرّب المنتج من احتياج المنشآت في السعودية.',
                'en' => 'Leads mezan’s direction and keeps the product close to how Saudi businesses actually work.',
            ],
        ],
        [
            'photo' => 'marketing/team/noura-alqahtani.jpg',
            'name' => [
                'ar' => 'نورة القحطاني',
                'en' => 'Noura Al-Qahtani',
            ],
            'role' => [
                'ar' => 'مديرة المنتج',
                'en' => 'Head of Product',
            ],
            'focus' => [
                'ar' => 'تصمم تجربة الاستخدام عشان الحسابات اليومية تبقى واضحة وسهلة المتابعة.',
                'en' => 'Shapes the product so day-to-day books stay clear and easy to follow.',
            ],
        ],
        [
            'photo' => 'marketing/team/khalid-alotaibi.jpg',
            'name' => [
                'ar' => 'خالد العتيبي',
                'en' => 'Khalid Al-Otaibi',
            ],
            'role' => [
                'ar' => 'المستشار المحاسبي',
                'en' => 'Accounting Lead',
            ],
            'focus' => [
                'ar' => 'يتأكد إن القيود والتقارير والضريبة تمشي على منطق محاسبي سليم.',
                'en' => 'Keeps journals, reports, and VAT follow-up grounded in sound accounting practice.',
            ],
        ],
        [
            'photo' => 'marketing/team/yousef-alshammari.jpg',
            'name' => [
                'ar' => 'يوسف الشمري',
                'en' => 'Yousef Al-Shammari',
            ],
            'role' => [
                'ar' => 'قائد الهندسة',
                'en' => 'Engineering Lead',
            ],
            'focus' => [
                'ar' => 'يبني المنصة بحيث تكون مستقرة، آمنة، وجاهزة للشغل اليومي.',
                'en' => 'Builds the platform so it stays stable, secure, and ready for daily work.',
            ],
        ],
        [
            'photo' => 'marketing/team/layan-aldosari.jpg',
            'name' => [
                'ar' => 'ليان الدوسري',
                'en' => 'Layan Al-Dosari',
            ],
            'role' => [
                'ar' => 'نجاح العملاء',
                'en' => 'Customer Success',
            ],
            'focus' => [
                'ar' => 'ترافق المنشآت من أول تفعيل الحساب إلى متابعة الاستخدام اليومي.',
                'en' => 'Supports businesses from first account activation through daily use.',
            ],
        ],
        [
            'photo' => 'marketing/team/reem-alsubaie.jpg',
            'name' => [
                'ar' => 'ريم السبيعي',
                'en' => 'Reem Al-Subaie',
            ],
            'role' => [
                'ar' => 'مديرة العمليات',
                'en' => 'Operations Lead',
            ],
            'focus' => [
                'ar' => 'تنسّق التشغيل الداخلي عشان الرد والمتابعة والتفعيل يمشون بإيقاع واضح.',
                'en' => 'Coordinates internal operations so replies, follow-up, and activation stay on a clear rhythm.',
            ],
        ],
    ],

];
