<?php

namespace Database\Seeders;

use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\EstimateStatus;
use App\Enums\Industry;
use App\Enums\ItemType;
use App\Enums\OrganizationType;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

/**
 * Fills the site-admin workspace (slug admins-company) with a connected
 * Riyadh site-supply book: the customers already imported on that company,
 * plus products, quotes, invoices, receipts, bills, and expenses.
 *
 * Safe to re-run: it stops once the marker product RF-HELM exists.
 *
 *   php artisan db:seed --class=AdminWorkspaceDemoSeeder
 */
class AdminWorkspaceDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('AdminWorkspaceDemoSeeder must not run in production.');
        }

        config(['zatca.enabled' => false]);

        $user = User::query()->where('email', AdminUserSeeder::EMAIL)->firstOrFail();
        $company = Company::query()->where('slug', 'admins-company')->firstOrFail();

        Auth::login($user);
        app()->instance('current_company', $company);

        if (Item::query()->where('company_id', $company->id)->where('sku', 'RF-HELM')->exists()) {
            $this->command?->info('Admin workspace already has the Rawafed demo catalog. Nothing added.');

            return;
        }

        $this->profile($company);

        $vat = $this->vatCode($company);
        $sales = $this->account('4000');
        $services = $this->account('4100');
        $cogs = $this->account('5000');
        $bank = $this->account('1000');

        $items = $this->catalog($vat, $sales, $services);
        $customers = $this->customers();
        $vendors = $this->vendors();

        $today = CarbonImmutable::today();
        $posted = [];

        foreach ($this->salesPlan($today) as $row) {
            $customer = $customers[$row['customer']] ?? null;
            if ($customer === null) {
                continue;
            }

            $lines = [];
            foreach ($row['lines'] as [$sku, $qty]) {
                $lines[] = $this->line($items[$sku], $qty);
            }

            $invoice = app(SaveInvoice::class)->handle([
                'contact_id' => $customer->id,
                'invoice_date' => $row['date'],
                'due_date' => CarbonImmutable::parse($row['date'])->addDays(30)->toDateString(),
                'customer_po' => $row['po'] ?? null,
                'memo' => $row['memo'],
                'lines' => $lines,
            ]);

            if ($row['post']) {
                app(InvoicePoster::class)->post($invoice);
                $posted[] = [$customer, $invoice->fresh(), $row['pay']];
            }
        }

        foreach ($posted as [$customer, $invoice, $pay]) {
            if ($pay === 'full') {
                $this->receipt($customer, $invoice, $bank, 1);
            } elseif ($pay === 'half') {
                $this->receipt($customer, $invoice, $bank, 0.5);
            }
        }

        foreach ($this->quotePlan($today) as $row) {
            $customer = $customers[$row['customer']] ?? null;
            if ($customer === null) {
                continue;
            }

            $estimate = app(SaveEstimate::class)->handle([
                'contact_id' => $customer->id,
                'estimate_date' => $row['date'],
                'expires_on' => $row['expires'],
                'customer_po' => $row['po'] ?? null,
                'memo' => $row['memo'],
                'customer_message' => $row['message'],
                'lines' => array_map(
                    fn (array $line) => $this->line($items[$line[0]], $line[1]),
                    $row['lines'],
                ),
            ]);

            if ($row['status'] !== EstimateStatus::Pending) {
                $estimate->update(['status' => $row['status']]);
            }
        }

        $steel = $this->bill($vendors['steel'], $today->subMonths(4)->day(8)->toDateString(), 'حديد تسليح 12 مم — دفعة أغسطس', 1860000, $vat, $cogs);
        $this->payBill($vendors['steel'], $steel, $today->subMonths(4)->day(22)->toDateString(), $bank);

        $safety = $this->bill($vendors['safety'], $today->subMonths(2)->day(3)->toDateString(), 'خوذات وأحذية سلامة — مخزون المواقع', 940000, $vat, $cogs);
        $this->payBill($vendors['safety'], $safety, $today->subMonths(2)->day(18)->toDateString(), $bank);

        $this->bill($vendors['haul'], $today->subDays(16)->toDateString(), 'نقل توريدات مواقع — نوفمبر وديسمبر', 420000, $vat, $this->account('6090'));

        $this->bill($vendors['steel'], $today->subDays(6)->toDateString(), 'حديد تسليح 16 مم — طلب ديسمبر', 1275000, $vat, $cogs);

        $this->expense($today->subMonths(3)->day(1)->toDateString(), 'مكتب العليا للإيجار', $bank, [
            [$this->account('6060'), 'إيجار المستودع — الملز', 4500000, null],
        ]);
        $this->expense($today->subDays(11)->toDateString(), 'أرامكو المحطة', $bank, [
            [$this->account('6090'), 'ديزل سيارات التوصيل', 186000, $vat],
        ]);

        Auth::logout();
        app()->forgetInstance('current_company');

        $this->command?->info('Rawafed demo book is on /admins-company/dashboard ('.AdminUserSeeder::EMAIL.').');
    }

    protected function profile(Company $company): void
    {
        $company->update([
            'name' => 'شركة روافد الإمداد',
            'legal_name' => 'شركة روافد الإمداد التجارية',
            'organization_type' => OrganizationType::Corporation->value,
            'industry' => Industry::Contractor->value,
            'tax_number' => '311456789100003',
            'currency_code' => 'SAR',
            'timezone' => 'Asia/Riyadh',
            'phone' => '0114882200',
            'email' => 'accounts@rawafed.example',
            'address_line1' => 'طريق الملك عبدالعزيز، حي الملز',
            'address_city' => 'الرياض',
            'address_region' => '01',
            'address_postal_code' => '12631',
        ]);

        // Renaming the company rewrites its slug. Keep the admin workspace URL.
        $company->forceFill(['slug' => 'admins-company'])->saveQuietly();
    }

    protected function vatCode(Company $company): TaxCode
    {
        $existing = TaxCode::query()
            ->where('company_id', $company->id)
            ->where('code', 'VAT15')
            ->first();

        if ($existing) {
            return $existing;
        }

        $agency = TaxAgency::query()->where('company_id', $company->id)->firstOrFail();

        return TaxCode::query()->create([
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'code' => 'VAT15',
            'name' => 'ضريبة القيمة المضافة 15%',
            'rate_basis_points' => 1500,
            'is_recoverable' => true,
            'applies_to' => TaxAppliesTo::Both,
            'is_active' => true,
        ]);
    }

    protected function account(string $code): Account
    {
        return Account::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @return array<string, Item>
     */
    protected function catalog(TaxCode $vat, Account $sales, Account $services): array
    {
        $rows = [
            ['RF-HELM', 'خوذة سلامة', 'خوذة موقع مع حزام ذقن، لون أصفر', ItemType::NonInventory, 8500, $sales],
            ['RF-BOOT', 'حذاء سلامة', 'حذاء سلامة بمقدمة حديد، مقاسات متنوعة', ItemType::NonInventory, 14500, $sales],
            ['RF-VEST', 'سترة عاكسة', 'سترة شبكة عاكسة بشعار الموقع', ItemType::NonInventory, 3500, $sales],
            ['RF-CEMENT', 'أسمنت مقاوم 50 كجم', 'كيس أسمنت مقاوم للكبريتات', ItemType::NonInventory, 1850, $sales],
            ['RF-REBAR12', 'حديد تسليح 12 مم', 'طن حديد تسليح 12 مم تسليم الموقع', ItemType::NonInventory, 248000, $sales],
            ['RF-PLY', 'أبلكاش 18 مم', 'لوح أبلكاش 18 مم للمقاول', ItemType::NonInventory, 9200, $sales],
            ['RF-PAINT', 'دهان خارجي جالون', 'دهان واجهات مقاوم للعوامل الجوية', ItemType::NonInventory, 16800, $sales],
            ['RF-HAUL', 'توريد ونقل للموقع', 'رحلة نقل داخل الرياض مع التفريغ', ItemType::Service, 45000, $services],
            ['RF-SCAFF', 'إيجار سقالة شهري', 'مجموعة سقالات لموقع واحد لمدة شهر', ItemType::Service, 320000, $services],
        ];

        $items = [];
        foreach ($rows as [$sku, $name, $description, $type, $price, $income]) {
            $items[$sku] = Item::factory()->create([
                'company_id' => app('current_company')->id,
                'sku' => $sku,
                'name' => $name,
                'description' => $description,
                'type' => $type,
                'default_price_cents' => $price,
                'default_tax_code_id' => $vat->id,
                'income_account_id' => $income->id,
                'track_inventory' => false,
            ]);
        }

        return $items;
    }

    /**
     * @return array<string, Contact>
     */
    protected function customers(): array
    {
        $names = [
            'tabari' => 'شركة تباري كيان المحدودة',
            'avera' => 'شركة أفيرا الخليجية للتطوير العقاري',
            'rwad' => 'شركة رواد الخليج العربية للتجارة',
            'gulfwood' => 'شركة جلف وود للابواب والنوافذ الخشبية',
            'rawaf' => 'شركة الرواف للمقاولات شركة شخص واحد',
            'tourid' => 'شركة عاصمة التوريد للتجارة',
            'leem' => 'شركة ليم برو كلين',
            'deco' => 'شركة المفهوم العميق لادارة المرافق',
            'funun' => 'شركة فنون التأسيس للمقاولات شخص واحد',
            'noor' => 'شركة نور الخليج الطبية',
        ];

        $customers = [];
        foreach ($names as $key => $name) {
            $contact = Contact::query()->where('display_name', $name)->first();
            if ($contact) {
                $customers[$key] = $contact;
            }
        }

        return $customers;
    }

    /**
     * @return array<string, Contact>
     */
    protected function vendors(): array
    {
        $rows = [
            'steel' => ['مصنع حديد اليمامة', 'sales@yamama-steel.example', 'مورد حديد تسليح — التسليم على الموقع خلال خمسة أيام.'],
            'safety' => ['مستودع السلامة الوطنية', 'orders@wataniya-ppe.example', 'مهمات وقاية للعمالة: خوذات وأحذية وسترات.'],
            'haul' => ['نقل الرياض السريع', 'dispatch@riyadh-haul.example', 'نقل مواد بناء داخل الرياض.'],
        ];

        $vendors = [];
        foreach ($rows as $key => [$name, $email, $notes]) {
            $vendors[$key] = Contact::factory()->vendor()->create([
                'company_id' => app('current_company')->id,
                'display_name' => $name,
                'company_name' => $name,
                'email' => $email,
                'phone' => '011'.fake()->numerify('#######'),
                'billing_line1' => 'المنطقة الصناعية الثانية',
                'billing_city' => 'الرياض',
                'billing_region' => '01',
                'billing_country' => 'SA',
                'notes' => $notes,
            ]);
        }

        return $vendors;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function salesPlan(CarbonImmutable $today): array
    {
        $july = $today->subMonths(5);
        $august = $today->subMonths(4);
        $september = $today->subMonths(3);
        $october = $today->subMonths(2);
        $november = $today->subMonths(1);

        return [
            ['customer' => 'rawaf', 'date' => $july->day(6)->toDateString(), 'po' => 'RW-441', 'pay' => 'full', 'post' => true, 'memo' => 'توريد سلامة لموقع العليا', 'lines' => [['RF-HELM', 40], ['RF-BOOT', 40], ['RF-VEST', 40]]],
            ['customer' => 'avera', 'date' => $july->day(18)->toDateString(), 'po' => 'AV-118', 'pay' => 'full', 'post' => true, 'memo' => 'أسمنت وأبلكاش — برج النرجس', 'lines' => [['RF-CEMENT', 200], ['RF-PLY', 60], ['RF-HAUL', 4]]],
            ['customer' => 'tabari', 'date' => $august->day(4)->toDateString(), 'po' => 'TB-77', 'pay' => 'full', 'post' => true, 'memo' => 'حديد تسليح دفعة أغسطس', 'lines' => [['RF-REBAR12', 8], ['RF-HAUL', 3]]],
            ['customer' => 'gulfwood', 'date' => $august->day(21)->toDateString(), 'po' => 'GW-19', 'pay' => 'full', 'post' => true, 'memo' => 'دهان واجهات المعرض', 'lines' => [['RF-PAINT', 36], ['RF-HAUL', 1]]],
            ['customer' => 'deco', 'date' => $september->day(2)->toDateString(), 'po' => 'DC-302', 'pay' => 'full', 'post' => true, 'memo' => 'مهمات وقاية لفرق المرافق', 'lines' => [['RF-HELM', 25], ['RF-VEST', 80], ['RF-BOOT', 25]]],
            ['customer' => 'funun', 'date' => $september->day(16)->toDateString(), 'po' => 'FN-55', 'pay' => 'full', 'post' => true, 'memo' => 'سقالات موقع اليرموك — سبتمبر', 'lines' => [['RF-SCAFF', 2], ['RF-PLY', 40]]],
            ['customer' => 'rwad', 'date' => $october->day(7)->toDateString(), 'po' => 'RD-880', 'pay' => 'full', 'post' => true, 'memo' => 'توريد أسمنت لمستودع السلي', 'lines' => [['RF-CEMENT', 500], ['RF-HAUL', 8]]],
            ['customer' => 'leem', 'date' => $october->day(19)->toDateString(), 'po' => 'LM-14', 'pay' => 'half', 'post' => true, 'memo' => 'سترات وأحذية لفريق النظافة', 'lines' => [['RF-VEST', 60], ['RF-BOOT', 30]]],
            ['customer' => 'noor', 'date' => $november->day(3)->toDateString(), 'po' => 'NR-9', 'pay' => 'half', 'post' => true, 'memo' => 'تجهيز موقع العيادة الجديدة', 'lines' => [['RF-PAINT', 18], ['RF-PLY', 24], ['RF-HAUL', 2]]],
            ['customer' => 'tourid', 'date' => $november->day(15)->toDateString(), 'po' => 'TR-260', 'pay' => 'open', 'post' => true, 'memo' => 'حديد تسليح — أمر توريد نوفمبر', 'lines' => [['RF-REBAR12', 12], ['RF-HAUL', 4]]],
            ['customer' => 'avera', 'date' => $november->day(27)->toDateString(), 'po' => 'AV-204', 'pay' => 'open', 'post' => true, 'memo' => 'سقالات ديسمبر — برج النرجس', 'lines' => [['RF-SCAFF', 3]]],
            ['customer' => 'rawaf', 'date' => $today->subDays(9)->toDateString(), 'po' => 'RW-502', 'pay' => 'open', 'post' => true, 'memo' => 'تعزيز سلامة الموقع بعد التوسعة', 'lines' => [['RF-HELM', 20], ['RF-BOOT', 20], ['RF-VEST', 20]]],
            ['customer' => 'tabari', 'date' => $today->subDays(4)->toDateString(), 'po' => 'TB-91', 'pay' => 'open', 'post' => true, 'memo' => 'أسمنت دفعة عاجلة', 'lines' => [['RF-CEMENT', 120], ['RF-HAUL', 2]]],
            ['customer' => 'funun', 'date' => $today->toDateString(), 'po' => 'FN-61', 'pay' => 'open', 'post' => false, 'memo' => 'مسودة — بانتظار تأكيد كميات الأبلكاش', 'lines' => [['RF-PLY', 80], ['RF-HAUL', 2]]],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function quotePlan(CarbonImmutable $today): array
    {
        return [
            [
                'customer' => 'avera',
                'date' => $today->subDays(20)->toDateString(),
                'expires' => $today->addDays(10)->toDateString(),
                'po' => null,
                'status' => EstimateStatus::Accepted,
                'memo' => 'عرض سقالات الربع الأول — ثلاثة مواقع',
                'message' => 'السعر شامل النقل داخل الرياض، والتوريد خلال أسبوع من الاعتماد.',
                'lines' => [['RF-SCAFF', 6], ['RF-HAUL', 6]],
            ],
            [
                'customer' => 'gulfwood',
                'date' => $today->subDays(14)->toDateString(),
                'expires' => $today->addDays(16)->toDateString(),
                'po' => null,
                'status' => EstimateStatus::Pending,
                'memo' => 'عرض دهان واجهة الفرع الجديد',
                'message' => 'الدهان خارجي مقاوم، واللون حسب عينة الموقع.',
                'lines' => [['RF-PAINT', 48], ['RF-HAUL', 1]],
            ],
            [
                'customer' => 'deco',
                'date' => $today->subDays(11)->toDateString(),
                'expires' => $today->addDays(19)->toDateString(),
                'po' => null,
                'status' => EstimateStatus::Pending,
                'memo' => 'عرض مهمات وقاية لعقد المرافق السنوي',
                'message' => 'يمكن تجزئة التوريد على أربعة أرباع.',
                'lines' => [['RF-HELM', 100], ['RF-BOOT', 100], ['RF-VEST', 150]],
            ],
            [
                'customer' => 'rwad',
                'date' => $today->subDays(8)->toDateString(),
                'expires' => $today->addDays(22)->toDateString(),
                'po' => null,
                'status' => EstimateStatus::Pending,
                'memo' => 'عرض حديد وأبلكاش لمستودع السلي',
                'message' => 'سعر الطن ثابت لأسبوعين من تاريخ العرض.',
                'lines' => [['RF-REBAR12', 15], ['RF-PLY', 100], ['RF-HAUL', 6]],
            ],
            [
                'customer' => 'noor',
                'date' => $today->subDays(6)->toDateString(),
                'expires' => $today->subDays(1)->toDateString(),
                'po' => null,
                'status' => EstimateStatus::Rejected,
                'memo' => 'عرض تشطيب عيادة الملقا — رُفض السعر',
                'message' => 'يشمل الدهان والأبلكاش والنقل.',
                'lines' => [['RF-PAINT', 30], ['RF-PLY', 40]],
            ],
            [
                'customer' => 'leem',
                'date' => $today->subDays(2)->toDateString(),
                'expires' => $today->addDays(28)->toDateString(),
                'po' => null,
                'status' => EstimateStatus::Pending,
                'memo' => 'عرض زي موحد لفريق النظافة — 2027',
                'message' => 'التوريد على دفعتين في يناير ومارس.',
                'lines' => [['RF-VEST', 80], ['RF-BOOT', 40]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function line(Item $item, int|float $quantity): array
    {
        return [
            'item_id' => $item->id,
            'account_id' => $item->income_account_id,
            'description' => $item->description ?: $item->name,
            'quantity' => $quantity,
            'unit_price_cents' => (int) $item->default_price_cents,
            'tax_code_id' => $item->default_tax_code_id,
        ];
    }

    protected function receipt(Contact $customer, Invoice $invoice, Account $bank, float $ratio): void
    {
        $total = (int) $invoice->fresh()->total_cents;
        $amount = (int) round($total * $ratio);
        if ($amount <= 0) {
            return;
        }

        $paidOn = CarbonImmutable::parse($invoice->invoice_date)->addDays(12);
        if ($paidOn->isFuture()) {
            $paidOn = CarbonImmutable::today();
        }

        $receipt = app(SaveReceipt::class)->handle([
            'contact_id' => $customer->id,
            'receipt_date' => $paidOn->toDateString(),
            'deposit_to_account_id' => $bank->id,
            'amount_cents' => $amount,
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $amount]],
        ]);

        app(ReceiptPoster::class)->post($receipt);
    }

    protected function bill(Contact $vendor, string $date, string $description, int $netCents, TaxCode $code, Account $account): \App\Models\Bill
    {
        $bill = app(SaveBill::class)->handle([
            'contact_id' => $vendor->id,
            'bill_date' => $date,
            'due_date' => CarbonImmutable::parse($date)->addDays(30)->toDateString(),
            'lines' => [[
                'account_id' => $account->id,
                'description' => $description,
                'quantity' => 1,
                'unit_price_cents' => $netCents,
                'tax_code_id' => $code->id,
            ]],
        ]);

        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    }

    protected function payBill(Contact $vendor, \App\Models\Bill $bill, string $date, Account $bank): void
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
    protected function expense(string $date, string $payee, Account $bank, array $lines): void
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
            ], $lines),
        ]);

        app(ExpensePoster::class)->post($expense);
    }
}
