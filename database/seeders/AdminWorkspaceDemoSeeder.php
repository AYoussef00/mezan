<?php

namespace Database\Seeders;

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Assets\SaveAsset;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveTransfer;
use App\Actions\Budgeting\SaveBudget;
use App\Actions\MasterData\SaveItem;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Purchasing\SavePurchaseOrder;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesOrder;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AssetStatus;
use App\Enums\EstimateStatus;
use App\Enums\Industry;
use App\Enums\ItemType;
use App\Enums\OrganizationType;
use App\Hr\Actions\CalculatePayRun;
use App\Hr\Actions\FinalizePayRun;
use App\Hr\Actions\PayPayRun;
use App\Hr\Actions\SaveContract;
use App\Hr\Actions\SaveEmployeeProfile;
use App\Hr\Actions\SavePayRun;
use App\Hr\Enums\ContractType;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\TransferPoster;
use App\Services\Posting\VendorCreditPoster;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

/**
 * Fills the site-admin workspace with a Riyadh supply company that has been
 * trading since 1 September 2025. Documents post through the same actions the
 * screens use, so invoices, stock, bank, payroll, and the ledger stay linked.
 *
 * Safe to re-run: it stops once the marker item RF-HELM exists.
 *
 *   php artisan db:seed --class=AdminWorkspaceDemoSeeder
 */
class AdminWorkspaceDemoSeeder extends Seeder
{
    private const START = '2025-09-01';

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

        if (Item::query()->where('sku', 'RF-HELM')->exists()) {
            $this->command?->info('Admin workspace already has the Rawafed operating book. Nothing added.');
            Auth::logout();
            app()->forgetInstance('current_company');

            return;
        }

        $user->forceFill(['locale' => 'ar'])->save();
        $this->profile($company);

        $vat = TaxCode::query()->where('code', 'VAT')->firstOrFail();
        TaxAgency::query()->firstOrFail()->update(['registration_number' => '311456789100003']);

        $bank = $this->account('1000');
        $savings = $this->account('1010');
        $today = CarbonImmutable::parse('2026-12-19');

        $this->capital($bank, $today);
        $items = $this->catalog($vat);
        $customers = $this->customers();
        $vendors = $this->vendors();
        $this->staff($today);

        $this->trade($customers, $vendors, $items, $vat, $bank, $today);
        $this->sideDocuments($customers, $vendors, $items, $vat, $bank, $savings, $today);
        $this->payroll($bank, $today);
        $this->budget();
        $this->asset($bank);

        Auth::logout();
        app()->forgetInstance('current_company');

        $this->command?->info('Rawafed operating book is on /admins-company/dashboard ('.AdminUserSeeder::EMAIL.').');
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
            'address_building_number' => '7421',
            'address_city' => 'الرياض',
            'address_region' => '01',
            'address_postal_code' => '12631',
            'features_hr' => true,
            'features_payroll' => true,
            'features_employees' => true,
            'features_inventory' => true,
            'features_fixed_assets' => true,
            'features_estimates' => true,
            'features_sales_orders' => true,
            'features_purchase_orders' => true,
            'features_recurring_invoices' => true,
            'features_budgets' => true,
        ]);

        $company->forceFill(['slug' => 'admins-company'])->saveQuietly();
    }

    protected function capital(Account $bank, CarbonImmutable $today): void
    {
        $entry = app(SaveJournalEntry::class)->handle([
            'entry_date' => self::START,
            'memo' => 'رأس مال تشغيلي — بداية النشاط في سبتمبر 2025',
            'lines' => [
                ['account_id' => $bank->id, 'debit_cents' => 180_000_000, 'credit_cents' => 0],
                ['account_id' => $this->account('3100')->id, 'debit_cents' => 0, 'credit_cents' => 180_000_000],
            ],
        ]);
        app(JournalPoster::class)->post($entry);

        $fee = app(SaveJournalEntry::class)->handle([
            'entry_date' => $today->startOfMonth()->toDateString(),
            'memo' => 'رسوم الحساب البنكي — ديسمبر 2026',
            'lines' => [
                ['account_id' => $this->account('6010')->id, 'debit_cents' => 3500, 'credit_cents' => 0],
                ['account_id' => $bank->id, 'debit_cents' => 0, 'credit_cents' => 3500],
            ],
        ]);
        app(JournalPoster::class)->post($fee);
    }

    /**
     * @return array<string, Item>
     */
    protected function catalog(TaxCode $vat): array
    {
        $sales = $this->account('4000');
        $services = $this->account('4100');
        $inventory = $this->account('1400');
        $cogs = $this->account('5000');

        $rows = [
            ['RF-HELM', 'خوذة سلامة', ItemType::Inventory, 8500, 5500, 40],
            ['RF-BOOT', 'حذاء سلامة', ItemType::Inventory, 14500, 9500, 30],
            ['RF-CEMENT', 'أسمنت مقاوم 50 كجم', ItemType::Inventory, 1850, 1200, 200],
            ['RF-REBAR12', 'حديد تسليح 12 مم', ItemType::Inventory, 248000, 210000, 4],
            ['RF-PLY', 'أبلكاش 18 مم', ItemType::Inventory, 9200, 6200, 40],
            ['RF-PAINT', 'دهان خارجي جالون', ItemType::Inventory, 16800, 11000, 12],
            ['RF-HAUL', 'توريد ونقل للموقع', ItemType::Service, 45000, null, null],
            ['RF-SCAFF', 'إيجار سقالة شهري', ItemType::Service, 320000, null, null],
        ];

        $items = [];
        foreach ($rows as [$sku, $name, $type, $price, $cost, $reorder]) {
            $tracked = $type === ItemType::Inventory;
            $items[$sku] = app(SaveItem::class)->handle([
                'name' => $name,
                'sku' => $sku,
                'description' => $name,
                'type' => $type,
                'income_account_id' => $tracked ? $sales->id : $services->id,
                'expense_account_id' => $tracked ? $cogs->id : $this->account('6090')->id,
                'default_tax_code_id' => $vat->id,
                'default_price_cents' => $price,
                'inventory_asset_account_id' => $tracked ? $inventory->id : null,
                'cogs_account_id' => $tracked ? $cogs->id : null,
                'reorder_point' => $reorder,
            ]);
            $items[$sku]->setAttribute('demo_cost_cents', $cost);
        }

        return $items;
    }

    /**
     * @return list<Contact>
     */
    protected function customers(): array
    {
        $rows = [
            ['شركة تباري كيان المحدودة', 'ap@tabari.example', 'حي العليا'],
            ['شركة أفيرا الخليجية للتطوير العقاري', 'billing@avera.example', 'حي النرجس'],
            ['شركة رواد الخليج العربية للتجارة', 'accounts@rwad.example', 'السلي'],
            ['شركة جلف وود للأبواب والنوافذ', 'finance@gulfwood.example', 'الملز'],
            ['شركة الرواف للمقاولات', 'ap@rawaf.example', 'اليرموك'],
            ['شركة عاصمة التوريد للتجارة', 'ap@tourid.example', 'الشفا'],
            ['شركة ليم برو كلين', 'pay@leem.example', 'الورود'],
            ['شركة المفهوم العميق لإدارة المرافق', 'ap@deco.example', 'العقيق'],
            ['شركة فنون التأسيس للمقاولات', 'finance@funun.example', 'طويق'],
            ['شركة نور الخليج الطبية', 'accounts@noor.example', 'الملقا'],
        ];

        $customers = [];
        foreach ($rows as $i => [$name, $email, $district]) {
            $customers[] = Contact::factory()->customer()->create([
                'company_id' => app('current_company')->id,
                'display_name' => $name,
                'company_name' => $name,
                'email' => $email,
                'phone' => '0114'.str_pad((string) (100000 + $i), 6, '0', STR_PAD_LEFT),
                'billing_line1' => $district,
                'billing_city' => 'الرياض',
                'billing_region' => '01',
                'billing_country' => 'SA',
                'billing_postal_code' => '1'.str_pad((string) (2200 + $i), 4, '0', STR_PAD_LEFT),
            ]);
        }

        return $customers;
    }

    /**
     * @return array<string, Contact>
     */
    protected function vendors(): array
    {
        $rows = [
            'steel' => ['مصنع حديد اليمامة', 'sales@yamama-steel.example'],
            'safety' => ['مستودع السلامة الوطنية', 'orders@wataniya-ppe.example'],
            'build' => ['مواد البناء المتحدة', 'buy@muttahida.example'],
            'haul' => ['نقل الرياض السريع', 'dispatch@riyadh-haul.example'],
            'rent' => ['مستودعات الملز العقارية', 'leases@malaz-stores.example'],
            'power' => ['شركة الكهرباء — حساب المنشأة', 'billing@sec.example'],
        ];

        $vendors = [];
        foreach ($rows as $key => [$name, $email]) {
            $vendors[$key] = Contact::factory()->vendor()->create([
                'company_id' => app('current_company')->id,
                'display_name' => $name,
                'company_name' => $name,
                'email' => $email,
                'phone' => '011488'.str_pad((string) (strlen($key) * 111), 4, '0', STR_PAD_LEFT),
                'billing_city' => 'الرياض',
                'billing_country' => 'SA',
            ]);
        }

        return $vendors;
    }

    protected function staff(CarbonImmutable $today): void
    {
        $people = [
            ['نورة', 'العتيبي', 'مديرة الحسابات', '1098123456', 900_000, 225_000, 80_000],
            ['فهد', 'الدوسري', 'مندوب مبيعات', '1087654321', 700_000, 175_000, 90_000],
            ['ماجد', 'القحطاني', 'أمين مستودع', '1076543210', 550_000, 137_500, 60_000],
            ['سعد', 'الشمري', 'سائق توصيل', '1065432109', 480_000, 120_000, 70_000],
        ];

        foreach ($people as $i => [$first, $last, $title, $nid, $salary, $housing, $transport]) {
            $contact = Contact::query()->create([
                'company_id' => app('current_company')->id,
                'display_name' => $first.' '.$last,
                'first_name' => $first,
                'last_name' => $last,
                'email' => 'staff'.($i + 1).'@rawafed.example',
                'is_employee' => true,
                'is_active' => true,
            ]);

            $profile = app(SaveEmployeeProfile::class)->handle([
                'contact_id' => $contact->id,
                'employee_number' => 'RW-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                'employment_status' => EmploymentStatus::Active->value,
                'national_id' => $nid,
                'id_document_type' => IdDocumentType::NationalId->value,
                'iban' => 'SA03800000006080101675'.str_pad((string) ($i + 10), 2, '0', STR_PAD_LEFT),
                'bank_name' => 'مصرف الراجحي',
                'hired_on' => self::START,
            ]);

            app(SaveContract::class)->handle([
                'employee_profile_id' => $profile->id,
                'contract_type' => ContractType::FullTime->value,
                'title' => $title,
                'starts_on' => self::START,
                'salary_cents' => $salary,
                'housing_allowance_cents' => $housing,
                'transport_allowance_cents' => $transport,
                'other_allowance_cents' => 0,
                'currency' => 'SAR',
                'is_active' => true,
            ]);
        }
    }

    /**
     * @param  list<Contact>  $customers
     * @param  array<string, Contact>  $vendors
     * @param  array<string, Item>  $items
     */
    protected function trade(array $customers, array $vendors, array $items, TaxCode $vat, Account $bank, CarbonImmutable $today): void
    {
        $month = CarbonImmutable::parse(self::START)->startOfMonth();
        $index = 0;

        while ($month->lte($today)) {
            $buyOn = $this->day($month, 2, $today);
            $this->restock($vendors, $items, $vat, $bank, $buyOn, $today);

            foreach ([6, 12, 18, 24] as $offset => $day) {
                $soldOn = $this->day($month, $day, $today);
                if ($soldOn === null) {
                    continue;
                }

                $customer = $customers[($index + $offset) % count($customers)];
                $invoice = $this->invoice($customer, $items, $vat, $soldOn, $index + $offset);
                $this->collect($customer, $invoice, $bank, $today);
            }

            $rentOn = $this->day($month, 1, $today);
            if ($rentOn !== null) {
                $this->expense($rentOn, $vendors['rent']->display_name, $bank, $this->account('6060'), 'إيجار المستودع — الملز', 1_800_000, $vat);
            }

            $powerOn = $this->day($month, 8, $today);
            if ($powerOn !== null) {
                $bill = $this->bill($vendors['power'], $powerOn, 'كهرباء المستودع والمكتب', 1, 420_00, $vat, $this->account('6100'), null);
                if ($bill->bill_date->lt($today->subDays(20))) {
                    $this->payBill($vendors['power'], $bill, $bill->bill_date->addDays(10)->min($today)->toDateString(), $bank);
                }
            }

            $index += 4;
            $month = $month->addMonth();
        }

        $draftCustomer = $customers[0];
        app(SaveInvoice::class)->handle([
            'contact_id' => $draftCustomer->id,
            'invoice_date' => $today->toDateString(),
            'due_date' => $today->addDays(30)->toDateString(),
            'memo' => 'مسودة — بانتظار تأكيد كميات الأبلكاش',
            'lines' => [$this->saleLine($items['RF-PLY'], 12), $this->saleLine($items['RF-HAUL'], 1)],
        ]);
    }

    /**
     * @param  array<string, Contact>  $vendors
     * @param  array<string, Item>  $items
     */
    protected function restock(array $vendors, array $items, TaxCode $vat, Account $bank, ?string $date, CarbonImmutable $today): void
    {
        if ($date === null) {
            return;
        }

        $safety = $this->bill($vendors['safety'], $date, 'توريد مهمات وقاية للمستودع', 40, (int) $items['RF-HELM']->getAttribute('demo_cost_cents'), $vat, $this->account('1400'), $items['RF-HELM']);
        $boots = $this->bill($vendors['safety'], $date, 'أحذية سلامة — دفعة المستودع', 30, (int) $items['RF-BOOT']->getAttribute('demo_cost_cents'), $vat, $this->account('1400'), $items['RF-BOOT']);
        $build = $this->bill($vendors['build'], $date, 'أسمنت وأبلكاش ودهان', 120, (int) $items['RF-CEMENT']->getAttribute('demo_cost_cents'), $vat, $this->account('1400'), $items['RF-CEMENT'], [
            $this->buyLine($items['RF-PLY'], 40),
            $this->buyLine($items['RF-PAINT'], 16),
        ]);
        $steel = $this->bill($vendors['steel'], $date, 'حديد تسليح 12 مم', 4, (int) $items['RF-REBAR12']->getAttribute('demo_cost_cents'), $vat, $this->account('1400'), $items['RF-REBAR12']);

        foreach ([$safety, $boots, $build, $steel] as $bill) {
            if ($bill->bill_date->lte($today->subDays(18))) {
                $this->payBill($bill->contact, $bill, $bill->bill_date->addDays(12)->toDateString(), $bank);
            }
        }
    }

    /**
     * @param  array<string, Item>  $items
     */
    protected function invoice(Contact $customer, array $items, TaxCode $vat, string $date, int $seq): Invoice
    {
        $catalog = [
            [['RF-HELM', 8], ['RF-BOOT', 8], ['RF-HAUL', 1]],
            [['RF-CEMENT', 40], ['RF-PLY', 10], ['RF-HAUL', 2]],
            [['RF-REBAR12', 1], ['RF-HAUL', 1]],
            [['RF-PAINT', 6], ['RF-SCAFF', 1]],
        ];

        $lines = [];
        foreach ($catalog[$seq % 4] as [$sku, $qty]) {
            $lines[] = $this->saleLine($items[$sku], $qty);
        }

        $invoice = app(SaveInvoice::class)->handle([
            'contact_id' => $customer->id,
            'invoice_date' => $date,
            'due_date' => CarbonImmutable::parse($date)->addDays(30)->toDateString(),
            'customer_po' => 'PO-'.CarbonImmutable::parse($date)->format('ym').'-'.str_pad((string) ($seq + 1), 3, '0', STR_PAD_LEFT),
            'memo' => 'توريد موقع — '.$customer->display_name,
            'lines' => $lines,
        ]);

        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    }

    protected function collect(Contact $customer, Invoice $invoice, Account $bank, CarbonImmutable $today): void
    {
        $age = CarbonImmutable::parse($invoice->invoice_date)->diffInDays($today);
        $ratio = $age >= 40 ? 1 : ($age >= 15 ? 0.5 : 0);
        if ($ratio === 0) {
            return;
        }

        $amount = (int) round($invoice->total_cents * $ratio);
        $paidOn = CarbonImmutable::parse($invoice->invoice_date)->addDays(14);
        if ($paidOn->gt($today)) {
            $paidOn = $today;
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

    /**
     * @param  list<Contact>  $customers
     * @param  array<string, Contact>  $vendors
     * @param  array<string, Item>  $items
     */
    protected function sideDocuments(array $customers, array $vendors, array $items, TaxCode $vat, Account $bank, Account $savings, CarbonImmutable $today): void
    {

        $quotes = [
            [$customers[1], '2026-11-28', '2026-12-28', EstimateStatus::Accepted, 'عرض سقالات الربع الأول', [['RF-SCAFF', 3], ['RF-HAUL', 3]]],
            [$customers[3], '2026-12-04', '2027-01-03', EstimateStatus::Pending, 'عرض دهان واجهة الفرع', [['RF-PAINT', 24], ['RF-HAUL', 1]]],
            [$customers[7], '2026-12-08', '2027-01-07', EstimateStatus::Pending, 'عرض مهمات وقاية لعقد المرافق', [['RF-HELM', 40], ['RF-BOOT', 40]]],
            [$customers[9], '2026-12-02', '2026-12-16', EstimateStatus::Rejected, 'عرض تشطيب عيادة الملقا', [['RF-PAINT', 18], ['RF-PLY', 20]]],
        ];

        foreach ($quotes as [$customer, $date, $expires, $status, $memo, $lines]) {
            $estimate = app(SaveEstimate::class)->handle([
                'contact_id' => $customer->id,
                'estimate_date' => $date,
                'expires_on' => $expires,
                'memo' => $memo,
                'customer_message' => 'الأسعار شاملة ضريبة القيمة المضافة حسب البنود، والتوريد داخل الرياض.',
                'lines' => array_map(fn (array $line) => $this->saleLine($items[$line[0]], $line[1]), $lines),
            ]);
            if ($status !== EstimateStatus::Pending) {
                $estimate->update(['status' => $status]);
            }
        }

        app(SaveSalesOrder::class)->handle([
            'contact_id' => $customers[4]->id,
            'order_date' => '2026-12-10',
            'expected_date' => '2026-12-22',
            'customer_po' => 'RW-610',
            'memo' => 'أمر بيع مفتوح — تعزيز سلامة الموقع',
            'lines' => [$this->saleLine($items['RF-HELM'], 15), $this->saleLine($items['RF-BOOT'], 15)],
        ]);

        app(SavePurchaseOrder::class)->handle([
            'contact_id' => $vendors['steel']->id,
            'po_date' => '2026-12-14',
            'expected_date' => '2026-12-24',
            'memo' => 'طلب حديد يناير — بانتظار التأكيد',
            'lines' => [$this->buyLine($items['RF-REBAR12'], 6)],
        ]);

        $credit = app(SaveCreditMemo::class)->handle([
            'contact_id' => $customers[2]->id,
            'credit_memo_date' => '2026-12-11',
            'memo' => 'مرتجع أبلكاش تالف من توريد نوفمبر',
            'lines' => [$this->saleLine($items['RF-PLY'], 2)],
        ]);
        app(CreditMemoPoster::class)->post($credit);

        $vendorCredit = app(SaveVendorCredit::class)->handle([
            'contact_id' => $vendors['build']->id,
            'vendor_credit_date' => '2026-12-09',
            'memo' => 'خصم مورد عن أكياس أسمنت ممزقة',
            'lines' => [$this->buyLine($items['RF-CEMENT'], 8)],
        ]);
        app(VendorCreditPoster::class)->post($vendorCredit);

        $cash = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $customers[6]->id,
            'receipt_date' => '2026-12-15',
            'deposit_to_account_id' => $bank->id,
            'memo' => 'بيع نقدي — سترات وقاية',
            'lines' => [$this->saleLine($items['RF-HELM'], 4)],
        ]);
        app(SalesReceiptPoster::class)->post($cash);

        $transfer = app(SaveTransfer::class)->handle([
            'from_account_id' => $bank->id,
            'to_account_id' => $savings->id,
            'transfer_date' => '2026-12-01',
            'from_amount_cents' => 5_000_000,
            'to_amount_cents' => 5_000_000,
            'memo' => 'تحويل احتياطي تشغيلي إلى حساب التوفير',
        ]);
        app(TransferPoster::class)->post($transfer);

        $cheque = app(SaveCheque::class)->handle([
            'bank_account_id' => $bank->id,
            'cheque_no' => '1008',
            'cheque_date' => '2026-12-06',
            'payee_contact_id' => $vendors['haul']->id,
            'payee_name' => $vendors['haul']->display_name,
            'memo' => 'أجور نقل مواقع — نوفمبر',
            'lines' => [[
                'account_id' => $this->account('6090')->id,
                'description' => 'نقل توريدات المواقع',
                'amount_cents' => 186_000,
                'tax_code_id' => $vat->id,
            ]],
        ]);
        app(ChequePoster::class)->post($cheque);

        app(SaveRecurringDocument::class)->handle([
            'document_type' => 'invoice',
            'contact_id' => $customers[1]->id,
            'name' => 'إيجار سقالات برج النرجس',
            'frequency' => 'monthly',
            'start_date' => '2026-01-01',
            'day_of_month' => 1,
            'end_type' => 'never',
            'memo' => 'إيجار سقالة شهري لموقع برج النرجس',
            'lines' => [$this->saleLine($items['RF-SCAFF'], 1)],
        ]);

        app(SaveRecurringDocument::class)->handle([
            'document_type' => 'bill',
            'contact_id' => $vendors['rent']->id,
            'name' => 'إيجار المستودع الشهري',
            'frequency' => 'monthly',
            'start_date' => '2026-01-01',
            'day_of_month' => 1,
            'end_type' => 'never',
            'memo' => 'إيجار مستودع الملز',
            'lines' => [[
                'account_id' => $this->account('6060')->id,
                'description' => 'إيجار المستودع',
                'quantity' => 1,
                'unit_price_cents' => 1_800_000,
                'tax_code_id' => $vat->id,
            ]],
        ]);
    }

    protected function payroll(Account $bank, CarbonImmutable $today): void
    {
        $month = CarbonImmutable::parse(self::START)->startOfMonth();

        while ($month->lt($today->startOfMonth())) {
            $payRun = app(SavePayRun::class)->handle([
                'period_start' => $month->toDateString(),
                'period_end' => $month->endOfMonth()->toDateString(),
                'pay_date' => $month->endOfMonth()->toDateString(),
                'notes' => 'مسير رواتب '.$month->translatedFormat('F Y'),
            ]);
            $payRun = app(CalculatePayRun::class)->handle($payRun);
            $payRun = app(FinalizePayRun::class)->handle($payRun);
            app(PayPayRun::class)->handle($payRun, $bank->id);

            $month = $month->addMonth();
        }
    }

    protected function budget(): void
    {
        $lines = [];
        foreach (['4000' => 180_000_00, '4100' => 40_000_00, '5000' => 110_000_00, '6060' => 18_000_00, '6350' => 42_000_00] as $code => $monthly) {
            $row = ['account_id' => $this->account($code)->id];
            for ($m = 1; $m <= 12; $m++) {
                $row['month_'.$m.'_cents'] = $monthly;
            }
            $lines[] = $row;
        }

        app(SaveBudget::class)->handle([
            'name' => 'موازنة 2026',
            'fiscal_year' => 2026,
            'notes' => 'موازنة تشغيل شركة روافد للسنة المالية 2026',
            'lines' => $lines,
        ]);
    }

    protected function asset(Account $bank): void
    {
        $purchase = app(SaveJournalEntry::class)->handle([
            'entry_date' => '2025-10-12',
            'memo' => 'شراء شاحنة توصيل إيسوزو',
            'lines' => [
                ['account_id' => $this->account('1500')->id, 'debit_cents' => 14_500_000, 'credit_cents' => 0],
                ['account_id' => $bank->id, 'debit_cents' => 0, 'credit_cents' => 14_500_000],
            ],
        ]);
        app(JournalPoster::class)->post($purchase);

        app(SaveAsset::class)->handle([
            'name' => 'شاحنة توصيل إيسوزو',
            'description' => 'شاحنة توزيع مواقع داخل الرياض',
            'asset_account_id' => $this->account('1500')->id,
            'accumulated_depreciation_account_id' => $this->account('1510')->id,
            'depreciation_expense_account_id' => $this->account('6900')->id,
            'acquired_date' => '2025-10-12',
            'in_service_date' => '2025-10-15',
            'cost_cents' => 14_500_000,
            'salvage_value_cents' => 2_000_000,
            'useful_life_months' => 60,
            'status' => AssetStatus::InService->value,
            'location' => 'مستودع الملز',
        ]);
    }

    protected function day(CarbonImmutable $month, int $day, CarbonImmutable $today): ?string
    {
        $date = $month->day(min($day, $month->daysInMonth));
        if ($date->lt(CarbonImmutable::parse(self::START)) || $date->gt($today)) {
            return null;
        }

        return $date->toDateString();
    }

    /**
     * @param  list<array<string, mixed>>  $extra
     */
    protected function bill(Contact $vendor, string $date, string $description, float $qty, int $unitCost, TaxCode $vat, Account $account, ?Item $item, array $extra = []): Bill
    {
        $lines = [[
            'item_id' => $item?->id,
            'account_id' => $account->id,
            'description' => $description,
            'quantity' => $qty,
            'unit_price_cents' => $unitCost,
            'tax_code_id' => $vat->id,
        ]];

        $bill = app(SaveBill::class)->handle([
            'contact_id' => $vendor->id,
            'bill_date' => $date,
            'due_date' => CarbonImmutable::parse($date)->addDays(30)->toDateString(),
            'memo' => $description,
            'lines' => array_merge($lines, $extra),
        ]);
        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    }

    protected function payBill(Contact $vendor, Bill $bill, string $date, Account $bank): void
    {
        $amount = $bill->fresh()->balanceCents();
        if ($amount <= 0) {
            return;
        }

        $payment = app(SaveBillPayment::class)->handle([
            'contact_id' => $vendor->id,
            'payment_date' => $date,
            'paid_from_account_id' => $bank->id,
            'amount_cents' => $amount,
            'applications' => [['bill_id' => $bill->id, 'amount_cents' => $amount]],
        ]);
        app(BillPaymentPoster::class)->post($payment);
    }

    protected function expense(string $date, string $payee, Account $bank, Account $account, string $description, int $amount, TaxCode $vat): void
    {
        $expense = app(SaveExpense::class)->handle([
            'payment_account_id' => $bank->id,
            'expense_date' => $date,
            'payee_name' => $payee,
            'lines' => [[
                'account_id' => $account->id,
                'description' => $description,
                'amount_cents' => $amount,
                'tax_code_id' => $vat->id,
            ]],
        ]);
        app(ExpensePoster::class)->post($expense);
    }

    /**
     * @return array<string, mixed>
     */
    protected function saleLine(Item $item, float $qty): array
    {
        return [
            'item_id' => $item->id,
            'account_id' => $item->income_account_id,
            'description' => $item->name,
            'quantity' => $qty,
            'unit_price_cents' => (int) $item->default_price_cents,
            'tax_code_id' => $item->default_tax_code_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buyLine(Item $item, float $qty): array
    {
        return [
            'item_id' => $item->id,
            'account_id' => $item->inventory_asset_account_id,
            'description' => $item->name,
            'quantity' => $qty,
            'unit_price_cents' => (int) $item->getAttribute('demo_cost_cents'),
            'tax_code_id' => $item->default_tax_code_id,
        ];
    }

    protected function account(string $code): Account
    {
        return Account::query()->where('code', $code)->firstOrFail();
    }
}
