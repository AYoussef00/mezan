<?php

namespace App\Support;

/**
 * Allowed chip values for the public marketing interest form.
 * Keep in sync with the options rendered in marketing/home.blade.php and
 * validated in resources/js/marketing.js.
 */
final class InterestRequestOptions
{
    /** @var list<string> */
    public const ACTIVITIES = ['تجارة', 'خدمات', 'مقاولات', 'تقنية', 'نشاط آخر'];

    /** @var list<string> */
    public const TEAM_SIZES = ['1–10', '11–50', '51–100', 'أكثر من 100'];

    /** @var list<string> */
    public const NEEDS = ['الحسابات المالية', 'الفواتير والمستحقات', 'المبيعات والمشتريات', 'التقارير المالية', 'إدارة العمليات'];
}
