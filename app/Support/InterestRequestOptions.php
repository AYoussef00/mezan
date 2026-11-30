<?php

namespace App\Support;

/**
 * Allowed chip values for the public marketing interest form.
 * Keep in sync with the options rendered in marketing/home.blade.php and
 * validated in resources/js/marketing.js.
 *
 * Stored values stay Arabic for existing admin records; labels follow the UI locale.
 */
final class InterestRequestOptions
{
    /** @var list<string> */
    public const ACTIVITIES = ['تجارة', 'خدمات', 'مقاولات', 'تقنية', 'نشاط آخر'];

    /** @var list<string> */
    public const TEAM_SIZES = ['1–10', '11–50', '51–100', 'أكثر من 100'];

    /** @var list<string> */
    public const NEEDS = ['الحسابات المالية', 'الفواتير والمستحقات', 'المبيعات والمشتريات', 'التقارير المالية', 'إدارة العمليات'];

    /**
     * @return array<string, string> stored value => localized label
     */
    public static function activityLabels(): array
    {
        return [
            'تجارة' => __('marketing.activity.trade'),
            'خدمات' => __('marketing.activity.services'),
            'مقاولات' => __('marketing.activity.contracting'),
            'تقنية' => __('marketing.activity.tech'),
            'نشاط آخر' => __('marketing.activity.other'),
        ];
    }

    /**
     * @return array<string, string> stored value => localized label
     */
    public static function teamSizeLabels(): array
    {
        return [
            '1–10' => __('marketing.team.1_10'),
            '11–50' => __('marketing.team.11_50'),
            '51–100' => __('marketing.team.51_100'),
            'أكثر من 100' => __('marketing.team.100_plus'),
        ];
    }

    /**
     * @return array<string, string> stored value => localized label
     */
    public static function needLabels(): array
    {
        return [
            'الحسابات المالية' => __('marketing.need.accounting'),
            'الفواتير والمستحقات' => __('marketing.need.invoices'),
            'المبيعات والمشتريات' => __('marketing.need.sales_purchases'),
            'التقارير المالية' => __('marketing.need.reports'),
            'إدارة العمليات' => __('marketing.need.operations'),
        ];
    }
}
