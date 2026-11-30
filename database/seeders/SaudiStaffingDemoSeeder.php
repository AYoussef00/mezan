<?php

namespace Database\Seeders;

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Companies\CreateCompany;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\Country;
use App\Enums\Industry;
use App\Enums\OrganizationType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Item;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Legal\LegalDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

/**
 * Saudi staffing / Saudization (Nitaqat) demo for a Riyadh company that places
 * Saudi female employees at client sites to raise localization ratios.
 *
 * Company: شركة بصمة للأعمال الإدارية (slug shrk-bsm-llaaamal-aladary)
 * Login:   test@example.com / password
 *
 * Re-runnable — archives the previous company and rebuilds:
 *
 *   php artisan db:seed --class=SaudiStaffingDemoSeeder
 */
class SaudiStaffingDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException(
                'SaudiStaffingDemoSeeder must not run in production — it seeds a known-credential site admin.'
            );
        }

        // Avoid queuing ZATCA submission jobs while bulk-posting demo invoices.
        config(['zatca.enabled' => false]);

        $user = User::firstOrCreate(
            ['email' => 'test@example.com'],
            ['name' => 'Test User', 'password' => 'password'],
        );
        $user->forceFill(['site_admin' => true])->save();
        app(LegalDocuments::class)->record($user, ['terms', 'privacy']);

        $this->archive(['shrk-bsm-llaaamal-aladary', 'sa-staffing-demo']);

        $company = $this->seedBasma($user);
        $user->switchCompany($company);

        Auth::logout();
        app()->forgetInstance('current_company');

        $this->command?->info('Saudi staffing demo ready — sign in as test@example.com / password.');
        $this->command?->info('  شركة بصمة للأعمال الإدارية: /'.$company->slug.'/dashboard');
    }

    /**
     * @param  list<string>  $slugs
     */
    protected function archive(array $slugs): void
    {
        Company::withTrashed()->whereIn('slug', $slugs)->get()->each(function (Company $old): void {
            $old->forceFill(['slug' => $old->slug.'-archived-'.$old->id])->saveQuietly();

            if (! $old->trashed()) {
                $old->delete();
            }
        });
    }

    protected function seedBasma(User $user): Company
    {
        $company = app(CreateCompany::class)->handle(
            user: $user,
            name: 'شركة بصمة للأعمال الإدارية',
            country: Country::SaudiArabia,
            regionCode: '01',
            attributes: [
                'slug' => 'shrk-bsm-llaaamal-aladary',
                'legal_name' => 'شركة بصمة للأعمال الإدارية',
                'organization_type' => OrganizationType::Corporation->value,
                'industry' => Industry::ProfessionalServices->value,
                'tax_number' => '310175397400003',
                'address_line1' => 'طريق الملك فهد، حي العليا',
                'address_city' => 'الرياض',
                'address_postal_code' => '12211',
                'phone' => '0112345678',
                'email' => 'accounts@basma-hr.example',
                'timezone' => 'Asia/Riyadh',
            ],
        );

        $this->bind($user, $company);
        $this->showTaxNumberOnForms($company);

        TaxAgency::query()->firstOrFail()->update(['registration_number' => '310175397400003']);

        $vat = TaxCode::query()->where('code', 'VAT')->firstOrFail();
        $services = $this->account('4100');
        $bank = $this->account('1000');
        $tz = $company->timezone;
        $today = CarbonImmutable::now($tz)->startOfDay();
        $monthStart = fn (int $monthsAgo): CarbonImmutable => $today->startOfMonth()->subMonths($monthsAgo);

        // Opening capital — enough runway for salaries & operations.
        $capital = app(SaveJournalEntry::class)->handle([
            'entry_date' => $monthStart(7)->subDay()->toDateString(),
            'memo' => 'رأس مال تأسيسي — شركة بصمة',
            'lines' => [
                ['account_id' => $bank->id, 'debit_cents' => 50000000, 'credit_cents' => 0],
                ['account_id' => $this->account('3100')->id, 'debit_cents' => 0, 'credit_cents' => 50000000],
            ],
        ]);
        app(JournalPoster::class)->post($capital);

        // ── Internal team (sales reps / coordinators) ────────────────────────
        $noura = $this->employee('نورة', 'العتيبي', 'مديرة حسابات العملاء', 'noura@basma-hr.example', 'EMP-001',
            'تدير عقود التوطين مع قطاع التجزئة والفنادق.');
        $sara = $this->employee('سارة', 'القحطاني', 'منسقة توظيف', 'sara@basma-hr.example', 'EMP-002',
            'مسؤولة عن استقطاب وتأهيل الكوادر النسائية.');
        $hind = $this->employee('هند', 'الشمري', 'مسؤولة علاقات عملاء', 'hind@basma-hr.example', 'EMP-003',
            'متابعة رضا العملاء وإصدار الفواتير الشهرية.');

        // ── Client companies (need Saudization / Nitaqat) ─────────────────────
        $ofoq = $this->customer(
            'شركة الأفق للتجزئة',
            'ap@alofoq-retail.example',
            'طريق الأمير سلطان، حي النرجس',
            'الرياض',
            '13321',
            '300512345600003',
            'سلسلة متاجر تجزئة تحتاج رفع نسبة السعودة في نقاط البيع.',
        );
        $noor = $this->customer(
            'مستشفى النور الطبي',
            'finance@noor-hospital.example',
            'طريق عثمان بن عفان، حي الواحة',
            'الرياض',
            '12476',
            '300612345600003',
            'يحتاج موظفات استقبال ومساعدات إدارية في العيادات.',
        );
        $waha = $this->customer(
            'مجموعة الواحة المالية',
            'billing@alwaha-fin.example',
            'مركز المملكة، برج ب',
            'الرياض',
            '11564',
            '300712345600003',
            'مركز اتصال وخدمة عملاء — هدف نطاقات أخضر.',
        );
        $smart = $this->customer(
            'مركز الاتصال الذكي',
            'accounts@smartcc.example',
            'حي الغدير، شارع التخصصي',
            'الرياض',
            '13311',
            '300812345600003',
            'تعهيد ممثلات خدمة عملاء بنظام دوام كامل.',
        );
        $riyadhHotels = $this->customer(
            'فنادق الرياض الكبرى',
            'ap@riyadh-hotels.example',
            'طريق الملك عبدالله',
            'الرياض',
            '12331',
            '300912345600003',
            'استقبال ومبيعات غرف — كوادر نسائية سعودية.',
        );
        $sadeem = $this->customer(
            'شركة سديم للتقنية',
            'finance@sadeem-tech.example',
            'وادي التقنية، العليا',
            'الرياض',
            '12214',
            '301012345600003',
            'مساعدات إدارية ودعم مكاتب لرفع نسبة التوطين.',
        );

        // ── Vendors (operating costs of a staffing firm) ─────────────────────
        $clinic = $this->vendor('مجمع الرعاية الطبي للفحوصات', 'clinic@care-med.example', 'الرياض', 'فحص طبي ما قبل التعيين للموظفات.');
        $hrSoft = $this->vendor('أنظمة موارد البشرية السحابية', 'billing@hrcloud.example', 'الرياض', 'اشتراك منصة الحضور والعقود.');
        $transport = $this->vendor('النقل الآمن للموظفات', 'ops@safe-ride.example', 'الرياض', 'نقل من وإلى مواقع العملاء.');
        $landlord = $this->vendor('مكتب تأجير برج الملز', 'leases@malaz-tower.example', 'الرياض', 'إيجار المكتب الرئيسي.');
        $ads = $this->vendor('وكالة إعلان التوظيف', 'ads@hire-reach.example', 'الرياض', 'حملات استقطاب عبر منصات التوظيف.');
        $nitaqatConsultant = $this->vendor('مكتب امتثال نطاقات', 'info@nitaqat-advisor.example', 'الرياض', 'استشارات نسب السعودة والملفات الحكومية.');

        // ── Service catalog ──────────────────────────────────────────────────
        $placement = $this->item(
            'رسوم تعيين موظفة سعودية',
            'رسوم تعيين لمرة واحدة عند إلحاق موظفة بموقع العميل.',
            350000,
            $vat,
            $services,
        );
        $monthlyOutsource = $this->item(
            'خدمة التوطين الشهرية — موظفة',
            'تعهيد شهري لموظفة سعودية في موقع العميل (راتب + هامش إدارة).',
            550000,
            $vat,
            $services,
        );
        $nitaqatAdvisory = $this->item(
            'استشارات نطاقات والامتثال',
            'مراجعة ملف المنشأة وخطة رفع نسبة السعودة.',
            250000,
            $vat,
            $services,
        );
        $training = $this->item(
            'تدريب وتأهيل الكوادر النسائية',
            'برنامج تدريب خدمة عملاء / مبيعات / مهارات مكتبية.',
            120000,
            $vat,
            $services,
        );
        $gosiAdmin = $this->item(
            'إدارة التأمينات الاجتماعية (شهري)',
            'متابعة تسجيل واشتراكات التأمينات الاجتماعية للموظفات المتعاقدات.',
            40000,
            $vat,
            $services,
        );
        $medicalOnboarding = $this->item(
            'فحص طبي وتأهيل للتعيين',
            'تنسيق الفحص الطبي ومتطلبات ما قبل المباشرة.',
            35000,
            $vat,
            $services,
        );

        // ── Placed female staff (linked to clients via notes + invoice lines) ─
        $placements = [
            // [employee, client, job title, start months ago, monthly qty already 1]
            [$this->placed('أمل', 'الحربي', 'كاشيرة نقاط بيع', 'EMP-101', $ofoq, 'ملحقة بشركة الأفق — فرع النرجس.'), $ofoq, 6],
            [$this->placed('ريم', 'الدوسري', 'كاشيرة نقاط بيع', 'EMP-102', $ofoq, 'ملحقة بشركة الأفق — فرع الياسمين.'), $ofoq, 5],
            [$this->placed('لينا', 'الزهراني', 'مندوبة مبيعات', 'EMP-103', $ofoq, 'ملحقة بشركة الأفق — مبيعات صالة.'), $ofoq, 4],
            [$this->placed('مها', 'الغامدي', 'موظفة استقبال', 'EMP-201', $noor, 'ملحقة بمستشفى النور — استقبال العيادات.'), $noor, 6],
            [$this->placed('دانة', 'البقمي', 'مساعدة إدارية', 'EMP-202', $noor, 'ملحقة بمستشفى النور — إدارة المواعيد.'), $noor, 3],
            [$this->placed('جواهر', 'السهلي', 'ممثلة خدمة عملاء', 'EMP-301', $waha, 'ملحقة بمجموعة الواحة — مركز الاتصال.'), $waha, 6],
            [$this->placed('شهد', 'العنزي', 'ممثلة خدمة عملاء', 'EMP-302', $waha, 'ملحقة بمجموعة الواحة — وردية مسائية.'), $waha, 5],
            [$this->placed('بيان', 'المطيري', 'ممثلة خدمة عملاء', 'EMP-303', $waha, 'ملحقة بمجموعة الواحة — دعم المنتجات.'), $waha, 2],
            [$this->placed('تالا', 'الشهري', 'ممثلة خدمة عملاء', 'EMP-401', $smart, 'ملحقة بمركز الاتصال الذكي.'), $smart, 6],
            [$this->placed('رغد', 'القحطاني', 'ممثلة خدمة عملاء', 'EMP-402', $smart, 'ملحقة بمركز الاتصال الذكي — جودة المكالمات.'), $smart, 4],
            [$this->placed('نوف', 'العسيري', 'موظفة استقبال فندقي', 'EMP-501', $riyadhHotels, 'ملحقة بفنادق الرياض — الاستقبال.'), $riyadhHotels, 5],
            [$this->placed('لمى', 'الحارثي', 'مندوبة مبيعات غرف', 'EMP-502', $riyadhHotels, 'ملحقة بفنادق الرياض — مبيعات.'), $riyadhHotels, 3],
            [$this->placed('أسيل', 'الرشيد', 'مساعدة إدارية', 'EMP-601', $sadeem, 'ملحقة بسديم للتقنية — دعم المكاتب.'), $sadeem, 4],
            [$this->placed('جنى', 'الفيصل', 'منسقة موارد بشرية', 'EMP-602', $sadeem, 'ملحقة بسديم للتقنية — تنسيق التوظيف الداخلي.'), $sadeem, 2],
        ];

        // ── Monthly outsourcing invoices (interconnected with placements) ────
        /** @var array<int, list<array{0: Contact, 1: Contact, 2: int}>> $byClient */
        $byClient = [];
        foreach ($placements as [$employee, $client, $startMonthsAgo]) {
            $byClient[$client->id][] = [$employee, $client, $startMonthsAgo];
        }

        $salesRepFor = [
            $ofoq->id => $noura->id,
            $riyadhHotels->id => $noura->id,
            $noor->id => $sara->id,
            $sadeem->id => $sara->id,
            $waha->id => $hind->id,
            $smart->id => $hind->id,
        ];

        $postedInvoices = [];

        foreach ($byClient as $clientId => $rows) {
            $client = $rows[0][1];
            $repId = $salesRepFor[$clientId] ?? $hind->id;

            for ($m = 6; $m >= 1; $m--) {
                $date = $monthStart($m)->addDays(2);
                $lines = [];
                $activeCount = 0;

                foreach ($rows as [$employee, , $startMonthsAgo]) {
                    if ($m > $startMonthsAgo) {
                        continue;
                    }
                    $activeCount++;
                    $lines[] = $this->line(
                        $monthlyOutsource,
                        1,
                        $vat,
                        null,
                        'خدمة توطين شهرية — '.$employee->display_name.' ('.$employee->job_title.')',
                    );
                    $lines[] = $this->line(
                        $gosiAdmin,
                        1,
                        $vat,
                        null,
                        'إدارة تأمينات — '.$employee->display_name,
                    );
                }

                if ($lines === []) {
                    continue;
                }

                // One-time placement fee in the month the employee starts.
                foreach ($rows as [$employee, , $startMonthsAgo]) {
                    if ($m === $startMonthsAgo) {
                        $lines[] = $this->line(
                            $placement,
                            1,
                            $vat,
                            null,
                            'رسوم تعيين — '.$employee->display_name,
                        );
                        $lines[] = $this->line(
                            $medicalOnboarding,
                            1,
                            $vat,
                            null,
                            'فحص طبي — '.$employee->display_name,
                        );
                    }
                }

                // Quarterly advisory / training on selected clients.
                if ($m % 3 === 0 && in_array($client->id, [$ofoq->id, $waha->id, $smart->id], true)) {
                    $lines[] = $this->line(
                        $nitaqatAdvisory,
                        1,
                        $vat,
                        null,
                        'مراجعة نطاقات ربع سنوية — '.$client->display_name,
                    );
                }
                if ($m % 2 === 0 && $activeCount >= 2 && in_array($client->id, [$noor->id, $riyadhHotels->id, $sadeem->id], true)) {
                    $lines[] = $this->line(
                        $training,
                        $activeCount,
                        $vat,
                        null,
                        'تدريب دفعة '.$date->format('Y-m').' — '.$activeCount.' موظفات',
                    );
                }

                $invoice = $this->invoice($client, $date->toDateString(), $lines, $repId, memo: 'فاتورة خدمات توطين — '.$date->translatedFormat('F Y'));
                $postedInvoices[] = [$client, $invoice, $date, $m];
            }
        }

        // Receipts: older months fully paid; last 2 months mix of paid / partial / open.
        foreach ($postedInvoices as [$client, $invoice, $date, $m]) {
            if ($m >= 3) {
                $this->receipt($client, $invoice, $date->addDays(18)->toDateString(), $bank);
            } elseif ($m === 2) {
                $this->partialReceipt($client, $invoice, $date->addDays(20)->toDateString(), $bank, 0.5);
            }
            // m === 1 left open (AR aging)
        }

        // Draft invoice for the current month (not posted).
        $draftLines = [
            $this->line($monthlyOutsource, 3, $vat, null, 'مسودة توطين — الأفق (3 موظفات)'),
            $this->line($gosiAdmin, 3, $vat, null, 'مسودة تأمينات — الأفق'),
        ];
        app(SaveInvoice::class)->handle([
            'contact_id' => $ofoq->id,
            'invoice_date' => $today->toDateString(),
            'sales_rep_id' => $noura->id,
            'memo' => 'مسودة فاتورة الشهر الحالي — بانتظار اعتماد الحضور',
            'lines' => $draftLines,
        ]);

        // Estimates for expansion deals.
        app(SaveEstimate::class)->handle([
            'contact_id' => $sadeem->id,
            'estimate_date' => $today->subDays(12)->toDateString(),
            'expires_on' => $today->addDays(18)->toDateString(),
            'sales_rep_id' => $sara->id,
            'memo' => 'عرض توسعة عقد التوطين — 4 مساعدات إدارية إضافيات',
            'customer_message' => 'يشمل التعيين والتدريب وإدارة التأمينات لأول ثلاثة أشهر.',
            'lines' => [
                $this->line($placement, 4, $vat),
                $this->line($monthlyOutsource, 4, $vat),
                $this->line($training, 4, $vat),
                $this->line($nitaqatAdvisory, 1, $vat),
            ],
        ]);

        app(SaveEstimate::class)->handle([
            'contact_id' => $smart->id,
            'estimate_date' => $today->subDays(5)->toDateString(),
            'expires_on' => $today->addDays(25)->toDateString(),
            'sales_rep_id' => $hind->id,
            'memo' => 'عرض مركز اتصال — وردية كاملة (8 ممثلات)',
            'lines' => [
                $this->line($placement, 8, $vat),
                $this->line($monthlyOutsource, 8, $vat),
                $this->line($gosiAdmin, 8, $vat),
                $this->line($training, 8, $vat),
            ],
        ]);

        // Recurring monthly retainer for the largest call-center client.
        app(SaveRecurringDocument::class)->handle([
            'document_type' => 'invoice',
            'contact_id' => $waha->id,
            'name' => 'توطين شهري — مجموعة الواحة',
            'frequency' => 'monthly',
            'start_date' => $today->startOfMonth()->toDateString(),
            'day_of_month' => 1,
            'end_type' => 'never',
            'memo' => 'فاتورة تلقائية لخدمة التوطين الشهرية',
            'lines' => [
                $this->line($monthlyOutsource, 3, $vat, null, 'تعهيد 3 ممثلات خدمة عملاء'),
                $this->line($gosiAdmin, 3, $vat, null, 'إدارة تأمينات — 3 موظفات'),
            ],
        ]);

        // ── Operating bills & expenses ───────────────────────────────────────
        for ($m = 6; $m >= 1; $m--) {
            $d = $monthStart($m);

            $rent = $this->bill($landlord, $d->addDays(1)->toDateString(), 'إيجار مكتب برج الملز — '.$d->format('Y-m'), 1800000, $vat, '6060');
            if ($m >= 2) {
                $this->payBill($landlord, $rent, $d->addDays(5)->toDateString(), $bank);
            }

            $soft = $this->bill($hrSoft, $d->addDays(3)->toDateString(), 'اشتراك منصة الموارد البشرية — '.$d->format('Y-m'), 450000, $vat, '6070');
            if ($m >= 2) {
                $this->payBill($hrSoft, $soft, $d->addDays(10)->toDateString(), $bank);
            }

            // Medical exams scale with new placements that month.
            $newHires = collect($placements)->filter(fn ($p) => $p[2] === $m)->count();
            if ($newHires > 0) {
                $med = $this->bill(
                    $clinic,
                    $d->addDays(8)->toDateString(),
                    'فحوصات طبية لما قبل التعيين ('.$newHires.' موظفات)',
                    28000 * $newHires,
                    $vat,
                    '6050',
                );
                if ($m >= 3) {
                    $this->payBill($clinic, $med, $d->addDays(20)->toDateString(), $bank);
                }
            }

            $this->bill(
                $transport,
                $d->addDays(12)->toDateString(),
                'نقل الموظفات من/إلى مواقع العملاء — '.$d->format('Y-m'),
                950000 + ($m * 25000),
                $vat,
                '6090',
            );

            if ($m % 2 === 0) {
                $this->expense($d->addDays(15)->toDateString(), 'وكالة إعلان التوظيف', [
                    [$this->account('6000'), 'حملة استقطاب كوادر نسائية — '.$d->format('Y-m'), 320000, $vat],
                ], $bank);
            }

            if ($m === 4 || $m === 1) {
                $this->bill(
                    $nitaqatConsultant,
                    $d->addDays(18)->toDateString(),
                    'استشارة امتثال نطاقات وملفات وزارة الموارد البشرية',
                    750000,
                    $vat,
                    '6050',
                );
            }

            $this->expense($d->addDays(22)->toDateString(), 'اتصالات وخدمات مكتبية', [
                [$this->account('6080'), 'هاتف وإنترنت المكتب', 85000, $vat],
                [$this->account('6040'), 'مستلزمات مكتبية', 42000, $vat],
                [$this->account('6010'), 'رسوم بنكية', 15000, null],
            ], $bank);
        }

        // Open AP bill left unpaid for aging.
        $this->bill(
            $ads,
            $today->subDays(9)->toDateString(),
            'حملة توظيف رقمية — قوائم المرشحات',
            680000,
            $vat,
            '6000',
        );

        return $company;
    }

    protected function bind(User $user, Company $company): void
    {
        Auth::login($user);
        app()->instance('current_company', $company);
    }

    protected function showTaxNumberOnForms(Company $company): void
    {
        InvoiceSetting::query()->updateOrCreate(
            ['company_id' => $company->id],
            [...InvoiceSetting::defaults(), 'company_id' => $company->id, 'show_tax_number' => true],
        );
    }

    protected function account(string $code): Account
    {
        return Account::query()->where('code', $code)->firstOrFail();
    }

    protected function customer(
        string $name,
        string $email,
        string $line1,
        string $city,
        string $postcode,
        string $vatNumber,
        string $notes,
    ): Contact {
        return Contact::factory()->customer()->emailOptedIn()->create([
            'company_id' => app('current_company')->id,
            'display_name' => $name,
            'company_name' => $name,
            'email' => $email,
            'phone' => '011'.fake()->numerify('#######'),
            'tax_number' => $vatNumber,
            'billing_line1' => $line1,
            'billing_city' => $city,
            'billing_region' => '01',
            'billing_postal_code' => $postcode,
            'billing_country' => 'SA',
            'notes' => $notes,
        ]);
    }

    protected function vendor(string $name, string $email, string $city, string $notes): Contact
    {
        return Contact::factory()->vendor()->create([
            'company_id' => app('current_company')->id,
            'display_name' => $name,
            'company_name' => $name,
            'email' => $email,
            'billing_city' => $city,
            'billing_region' => '01',
            'billing_country' => 'SA',
            'notes' => $notes,
        ]);
    }

    protected function employee(
        string $first,
        string $last,
        string $title,
        string $email,
        string $employeeId,
        string $notes,
    ): Contact {
        return Contact::factory()->create([
            'company_id' => app('current_company')->id,
            'display_name' => $first.' '.$last,
            'first_name' => $first,
            'last_name' => $last,
            'job_title' => $title,
            'email' => $email,
            'employee_id' => $employeeId,
            'is_employee' => true,
            'billing_city' => 'الرياض',
            'billing_region' => '01',
            'billing_country' => 'SA',
            'notes' => $notes,
        ]);
    }

    protected function placed(
        string $first,
        string $last,
        string $title,
        string $employeeId,
        Contact $client,
        string $notes,
    ): Contact {
        return Contact::factory()->create([
            'company_id' => app('current_company')->id,
            'display_name' => $first.' '.$last,
            'first_name' => $first,
            'last_name' => $last,
            'job_title' => $title,
            'email' => strtolower($employeeId).'@basma-hr.example',
            'employee_id' => $employeeId,
            'is_employee' => true,
            'billing_city' => 'الرياض',
            'billing_region' => '01',
            'billing_country' => 'SA',
            'notes' => $notes.' | عميل: '.$client->display_name,
        ]);
    }

    protected function item(string $name, string $description, int $priceCents, TaxCode $code, Account $income): Item
    {
        return Item::factory()->create([
            'company_id' => app('current_company')->id,
            'name' => $name,
            'description' => $description,
            'default_price_cents' => $priceCents,
            'default_tax_code_id' => $code->id,
            'income_account_id' => $income->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function line(Item $item, int|float $quantity, ?TaxCode $code = null, ?int $priceCents = null, ?string $description = null): array
    {
        return [
            'item_id' => $item->id,
            'account_id' => $item->income_account_id,
            'description' => $description ?? $item->description ?? $item->name,
            'quantity' => $quantity,
            'unit_price_cents' => $priceCents ?? (int) $item->default_price_cents,
            'tax_code_id' => $code?->id ?? $item->default_tax_code_id,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function invoice(Contact $customer, string $date, array $lines, ?int $salesRepId = null, string $memo = ''): Invoice
    {
        $invoice = app(SaveInvoice::class)->handle([
            'contact_id' => $customer->id,
            'invoice_date' => $date,
            'sales_rep_id' => $salesRepId,
            'memo' => $memo !== '' ? $memo : null,
            'lines' => $lines,
        ]);

        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    }

    protected function receipt(Contact $customer, Invoice $invoice, string $date, Account $bank): void
    {
        $amount = (int) $invoice->fresh()->total_cents;

        $receipt = app(SaveReceipt::class)->handle([
            'contact_id' => $customer->id,
            'receipt_date' => $date,
            'deposit_to_account_id' => $bank->id,
            'amount_cents' => $amount,
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $amount]],
        ]);

        app(ReceiptPoster::class)->post($receipt);
    }

    protected function partialReceipt(Contact $customer, Invoice $invoice, string $date, Account $bank, float $ratio): void
    {
        $total = (int) $invoice->fresh()->total_cents;
        $amount = (int) round($total * $ratio);
        if ($amount <= 0) {
            return;
        }

        $receipt = app(SaveReceipt::class)->handle([
            'contact_id' => $customer->id,
            'receipt_date' => $date,
            'deposit_to_account_id' => $bank->id,
            'amount_cents' => $amount,
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $amount]],
        ]);

        app(ReceiptPoster::class)->post($receipt);
    }

    protected function bill(Contact $vendor, string $date, string $description, int $netCents, TaxCode $code, string $accountCode = '6040'): Bill
    {
        $bill = app(SaveBill::class)->handle([
            'contact_id' => $vendor->id,
            'bill_date' => $date,
            'lines' => [[
                'account_id' => $this->account($accountCode)->id,
                'description' => $description,
                'quantity' => 1,
                'unit_price_cents' => $netCents,
                'tax_code_id' => $code->id,
            ]],
        ]);

        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    }

    protected function payBill(Contact $vendor, Bill $bill, string $date, Account $bank): void
    {
        $amount = (int) $bill->fresh()->total_cents;

        $payment = app(SaveBillPayment::class)->handle([
            'contact_id' => $vendor->id,
            'payment_date' => $date,
            'paid_from_account_id' => $bank->id,
            'amount_cents' => $amount,
            'applications' => [['bill_id' => $bill->id, 'amount_cents' => $amount]],
        ]);

        app(BillPaymentPoster::class)->post($payment);
    }

    /**
     * @param  list<array{0: Account, 1: string, 2: int, 3: ?TaxCode}>  $lines
     */
    protected function expense(string $date, string $payee, array $lines, Account $bank): void
    {
        $expense = app(SaveExpense::class)->handle([
            'payment_account_id' => $bank->id,
            'expense_date' => $date,
            'payee_name' => $payee,
            'lines' => array_map(fn (array $line) => [
                'account_id' => $line[0]->id,
                'description' => $line[1],
                'amount_cents' => $line[2],
                'tax_code_id' => $line[3]?->id,
                'tax_override_cents' => null,
            ], $lines),
        ]);

        app(ExpensePoster::class)->post($expense);
    }
}
