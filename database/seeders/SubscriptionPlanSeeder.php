<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'تجريبي',
                'slug' => 'trial',
                'description' => 'تجربة مجانية لمدة 14 يومًا بوصول كامل للمنصة.',
                'monthly_price' => 0,
                'yearly_price' => 0,
                'features' => [
                    'وصول كامل للمنصة',
                    'فترة تقييم 14 يومًا',
                ],
                'sort_order' => 0,
            ],
            [
                'name' => 'أساسي',
                'slug' => 'starter',
                'description' => 'محاسبة وفوترة سعودية كاملة للمنشآت الصغيرة — أقل بنحو 35% من باقة سماك الأساسية.',
                'monthly_price' => 349,
                'yearly_price' => 3490,
                'features' => [
                    'محاسبة مالية كاملة (GL + AR + AP + بنوك)',
                    'فواتير · تقديرات · ضريبة 15%',
                    'ZATCA (إصدار/إرسال حسب الإعداد)',
                    'تقارير أساسية + ميزانية',
                    'حتى 5 مستخدمين',
                    'دعم بريد / تذاكر',
                    'منشأة واحدة',
                    'بدون مخزون متقدم',
                ],
                'sort_order' => 1,
            ],
            [
                'name' => 'احترافي',
                'slug' => 'professional',
                'description' => 'للشركات النامية ومكاتب المحاسبة — أقل بنحو 27% من باقة سماك المتقدمة.',
                'monthly_price' => 499,
                'yearly_price' => 4990,
                'features' => [
                    'كل ما في أساسي',
                    'مخزون (متوسط/FIFO) + أصول ثابتة',
                    'تقارير متقدمة + جدولة إرسال',
                    'تعدد منشآت + توحيد تقارير',
                    'حتى 10 مستخدمين',
                    'دعم أولوية + دليل محاسب',
                    'API للقراءة/التكامل',
                ],
                'sort_order' => 2,
            ],
            [
                'name' => 'مؤسسات',
                'slug' => 'enterprise',
                'description' => 'للمجموعات والفروع مع دعم مُدار — أقل بنحو 19% من باقة سماك المتكاملة.',
                'monthly_price' => 649,
                'yearly_price' => 6490,
                'features' => [
                    'كل ما في احترافي',
                    'مستخدمون غير محدودين (أو 25+)',
                    'تهيئة وإعداد مع محاسب ميزان',
                    'دعم هاتفي / واتساب أولوية',
                    'نسخ احتياطي مُدار + SLA',
                    'MCP / ذكاء اصطناعي للمنشأة',
                    'بدون POS / تصنيع / رواتب سعودية حتى تتوفر',
                ],
                'sort_order' => 3,
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                [
                    ...$plan,
                    'currency' => 'SAR',
                    'is_active' => true,
                ],
            );
        }
    }
}
