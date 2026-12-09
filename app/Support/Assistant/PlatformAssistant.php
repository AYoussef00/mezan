<?php

namespace App\Support\Assistant;

use App\Enums\InvoiceStatus;
use App\Hr\Models\EmployeeProfile;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Scopes\CompanyScope;
use App\Support\Navigation\SidebarNavCatalog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Signed-in product assistant. Talks through OpenAI when a key is set, using a
 * snapshot of the current organization's books, and answers from that same
 * snapshot when the key is missing or the request fails.
 */
final class PlatformAssistant
{
    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function reply(string $message, array $history, string $locale, ?Company $company, ?User $user = null): string
    {
        $key = (string) config('services.openai.key');
        $books = $this->books($company, $user);

        if ($key !== '') {
            $remote = $this->askOpenAi($key, $message, $history, $locale, $books);

            if ($remote !== null) {
                return $remote;
            }
        }

        return $this->localReply($message, $locale, $books);
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  array{company: string, person: string, brief: string, menu: string, invoices: list<string>, bills: list<string>}  $books
     */
    private function askOpenAi(string $key, string $message, array $history, string $locale, array $books): ?string
    {
        $messages = [[
            'role' => 'system',
            'content' => $this->instructions($locale, $books),
        ]];

        foreach (array_slice($history, -16) as $turn) {
            if (! in_array($turn['role'] ?? '', ['user', 'assistant'], true) || ($turn['content'] ?? '') === '') {
                continue;
            }

            $messages[] = [
                'role' => $turn['role'],
                'content' => $turn['content'],
            ];
        }

        $messages[] = ['role' => 'user', 'content' => $message];

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout(30)
                ->post(rtrim((string) config('services.openai.base_url'), '/').'/chat/completions', [
                    'model' => (string) config('services.openai.model', 'gpt-4o-mini'),
                    'temperature' => 0.7,
                    'max_tokens' => 900,
                    'messages' => $messages,
                ]);

            if (! $response->successful()) {
                Log::warning('Platform assistant request failed.', [
                    'status' => $response->status(),
                    'body' => mb_substr((string) $response->body(), 0, 300),
                ]);

                return null;
            }

            $text = $response->json('choices.0.message.content');

            return is_string($text) && trim($text) !== '' ? trim($text) : null;
        } catch (Throwable $exception) {
            Log::warning('Platform assistant request errored.', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * @param  array{company: string, person: string, brief: string, menu: string, invoices: list<string>, bills: list<string>}  $books
     */
    private function instructions(string $locale, array $books): string
    {
        return implode("\n", [
            'You are the assistant inside mezan, sitting with '.$books['person'].' in the organization "'.$books['company'].'".',
            'Talk the way ChatGPT talks: intelligent, calm, and natural. Follow the conversation. Understand what they are trying to get done, even if they say it loosely.',
            'Match their language and tone. Casual Arabic gets casual Arabic. Default locale: '.$locale.'.',
            'If a greeting or small talk arrives, answer it like a person in one or two sentences. Do not bring up invoices or menus until they do.',
            'If their request is ambiguous, ask one clear question before you give steps. Example: a quote for a new customer or an existing one, which period for a statement, which invoice they mean.',
            'When you understand the task, explain it in normal sentences and, if there is a path through the product, add a short numbered list: sidebar group, screen name, then what they do there. Use only the menu and procedures below. Do not invent screens, buttons, or figures.',
            'When they ask about their own invoices, bills, customers, or balances, answer from the snapshot in sentences. List documents only when they asked to see them. If a document is not in the latest list, say you are looking at the latest records and name the screen.',
            'Keep each reply focused. Do not repeat the same offer at the end of every message.',
            'Screens they can open:',
            $books['menu'] !== '' ? $books['menu'] : 'Sales (invoices, customers, estimates), Purchases (bills, vendors), Banking, Reports, Accounting, Human Resources.',
            'Books snapshot:',
            $books['brief'],
            $books['invoices'] === [] ? 'No invoices yet.' : "Latest invoices:\n".implode("\n", $books['invoices']),
            $books['bills'] === [] ? 'No bills yet.' : "Latest bills:\n".implode("\n", $books['bills']),
            'Procedures:',
            $this->procedureNotes(),
        ]);
    }

    /**
     * @return array{company: string, person: string, brief: string, menu: string, invoices: list<string>, bills: list<string>}
     */
    private function books(?Company $company, ?User $user): array
    {
        $person = $user?->name ?: 'the signed-in user';

        if ($company === null) {
            return [
                'company' => 'the signed-in organization',
                'person' => $person,
                'brief' => 'No organization is selected, so there are no invoices to read yet.',
                'menu' => '',
                'invoices' => [],
                'bills' => [],
                'userCount' => 0,
            ];
        }

        $currency = (string) ($company->currency_code ?: '');
        $invoices = $this->invoiceLines($company, $currency);
        $bills = $this->billLines($company, $currency);
        $counts = $this->invoiceCounts($company);
        $openDue = $this->money($this->openInvoiceDueCents($company));
        $customers = $this->contactCount($company, 'is_customer');
        $vendors = $this->contactCount($company, 'is_vendor');
        $employees = $this->employeeCount($company);
        $users = $this->userCount($company);

        $countText = $counts === []
            ? 'no invoices yet'
            : implode(', ', array_map(fn ($count, $status) => $status.': '.$count, $counts, array_keys($counts)));

        return [
            'company' => (string) $company->name,
            'person' => $person,
            'brief' => implode("\n", array_filter([
                'Organization: '.$company->name,
                'Person: '.$person,
                'Home currency: '.($currency !== '' ? $currency : 'unset'),
                'Invoices by status: '.$countText,
                'Open invoice balance (posted and partial, unpaid portion): '.$openDue.' '.$currency,
                'Customers: '.$customers.' · Vendors: '.$vendors.($employees !== null ? ' · Employees: '.$employees : ''),
                'Users who can sign in: '.$users,
            ])),
            'menu' => $this->menu($company, $user),
            'invoices' => $invoices,
            'bills' => $bills,
            'userCount' => $users,
        ];
    }

    /**
     * @return list<string>
     */
    private function invoiceLines(Company $company, string $currency): array
    {
        $rows = Invoice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->with('contact:id,display_name')
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get([
                'id', 'contact_id', 'invoice_no', 'invoice_date', 'due_date', 'status',
                'total_cents', 'amount_paid_cents', 'currency_code',
            ]);

        return $rows->map(function (Invoice $invoice) use ($currency): string {
            $customer = $invoice->contact?->display_name ?: 'No customer';
            $money = $invoice->currency_code ?: $currency;

            return sprintf(
                '- %s | %s | %s | due %s | %s | total %s %s | paid %s | left %s',
                $invoice->invoice_no ?: '#'.$invoice->id,
                $customer,
                optional($invoice->invoice_date)->toDateString() ?: 'no date',
                optional($invoice->due_date)->toDateString() ?: 'no due date',
                $invoice->status?->value ?? 'unknown',
                $this->money((int) $invoice->total_cents),
                $money,
                $this->money((int) $invoice->amount_paid_cents),
                $this->money(max(0, (int) $invoice->total_cents - (int) $invoice->amount_paid_cents)),
            );
        })->all();
    }

    /**
     * @return list<string>
     */
    private function billLines(Company $company, string $currency): array
    {
        $rows = Bill::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->with('contact:id,display_name')
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->limit(15)
            ->get([
                'id', 'contact_id', 'bill_no', 'bill_date', 'due_date', 'status',
                'total_cents', 'amount_paid_cents', 'currency_code',
            ]);

        return $rows->map(function (Bill $bill) use ($currency): string {
            $vendor = $bill->contact?->display_name ?: 'No vendor';
            $money = $bill->currency_code ?: $currency;

            return sprintf(
                '- %s | %s | %s | %s | total %s %s | paid %s',
                $bill->bill_no ?: '#'.$bill->id,
                $vendor,
                optional($bill->bill_date)->toDateString() ?: 'no date',
                $bill->status?->value ?? 'unknown',
                $this->money((int) $bill->total_cents),
                $money,
                $this->money((int) $bill->amount_paid_cents),
            );
        })->all();
    }

    /**
     * @return array<string, int>
     */
    private function invoiceCounts(Company $company): array
    {
        return Invoice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    private function openInvoiceDueCents(Company $company): int
    {
        $due = Invoice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->selectRaw('coalesce(sum(total_cents - amount_paid_cents), 0) as due')
            ->value('due');

        return (int) $due;
    }

    private function contactCount(Company $company, string $flag): int
    {
        return (int) Contact::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->where($flag, true)
            ->count();
    }

    private function userCount(Company $company): int
    {
        return (int) $company->members()->count();
    }

    private function employeeCount(Company $company): ?int
    {
        try {
            return (int) EmployeeProfile::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $company->id)
                ->count();
        } catch (Throwable) {
            return null;
        }
    }

    private function menu(Company $company, ?User $user): string
    {
        if ($user === null) {
            return '';
        }

        try {
            $lines = [];

            foreach (SidebarNavCatalog::forUser($company, $user) as $group) {
                $items = [];

                foreach ($group['items'] as $item) {
                    if (($item['section'] ?? false) === true) {
                        continue;
                    }

                    $items[] = $item['label'];
                }

                if ($items !== []) {
                    $lines[] = $group['label'].': '.implode(', ', $items);
                }
            }

            return implode("\n", $lines);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @param  array{company: string, person: string, brief: string, menu: string, invoices: list<string>, bills: list<string>}  $books
     */
    private function localReply(string $message, string $locale, array $books): string
    {
        $arabic = str_starts_with($locale, 'ar') || preg_match('/\p{Arabic}/u', $message) === 1;
        $company = $books['company'];
        $person = $books['person'] !== 'the signed-in user' ? $books['person'] : ($arabic ? '' : '');

        $steps = $this->procedure($message, $arabic);

        if ($steps !== null) {
            return $steps;
        }

        if ($this->isGreeting($message)) {
            $name = $person !== '' ? ' '.$person : '';

            return $arabic
                ? "هلا فيك. أنا تمام. قولي وش تبي نسوي في {$company}."
                : "Hi{$name}. I'm good. What do you want to do in {$company}?";
        }

        if ($this->asksForUserCount($message)) {
            $count = (int) ($books['userCount'] ?? 0);

            return $arabic
                ? 'عدد المستخدمين في '.$company.' هو '.$count.'.'
                : $company.' has '.$count.' signed-in '.($count === 1 ? 'user' : 'users').'.';
        }

        $haystack = mb_strtolower($message);
        $topic = match (true) {
            str_contains($haystack, 'فواتير') || str_contains($haystack, 'فاتور') || str_contains($haystack, 'invoice') => 'invoices',
            str_contains($haystack, 'مورد') || str_contains($haystack, 'مشتري') || str_contains($haystack, 'bill') || str_contains($haystack, 'vendor') => 'bills',
            str_contains($haystack, 'موظف') || str_contains($haystack, 'اجاز') || str_contains($haystack, 'إجاز') || str_contains($haystack, 'راتب') || str_contains($haystack, 'عهد') || str_contains($haystack, 'hr') || str_contains($haystack, 'payroll') || str_contains($haystack, 'leave') => 'hr',
            str_contains($haystack, 'تقرير') || str_contains($haystack, 'report') => 'reports',
            str_contains($haystack, 'بنك') || str_contains($haystack, 'bank') => 'banking',
            str_contains($haystack, 'عميل') || str_contains($haystack, 'customer') => 'customers',
            default => 'general',
        };

        if ($topic === 'invoices') {
            if ($books['invoices'] === []) {
                return $arabic
                    ? "لسه مفيش فواتير في {$company}. تنشئها من المبيعات، والفاتورة المرحّلة بتكتب قيدًا متوازنًا."
                    : "{$company} has no invoices yet. Create them under Sales. A posted invoice writes a balanced journal entry.";
            }

            $lines = implode("\n", array_slice($books['invoices'], 0, 8));

            return $arabic
                ? "دي أحدث فواتير {$company}. القائمة الكاملة في المبيعات:\n{$lines}"
                : "Here are the latest invoices for {$company}. The full list is under Sales:\n{$lines}";
        }

        if ($topic === 'bills') {
            if ($books['bills'] === []) {
                return $arabic
                    ? "لسه مفيش فواتير مشتريات في {$company}. تلاقيها تحت المشتريات."
                    : "{$company} has no bills yet. They live under Purchases.";
            }

            $lines = implode("\n", array_slice($books['bills'], 0, 6));

            return $arabic
                ? "دي أحدث فواتير الموردين في {$company}:\n{$lines}"
                : "Here are the latest bills for {$company}:\n{$lines}";
        }

        if (! $arabic) {
            return match ($topic) {
                'hr' => 'Open Human Resources for employees, contracts, leave, attendance, custody, and payroll. '.$this->briefEnglish($books),
                'reports' => 'Open Reports for the trial balance, profit and loss, balance sheet, and aging. Those figures come from the general ledger.',
                'banking' => 'Open Banking to import a statement, match lines, and reconcile the account.',
                'customers' => $this->briefEnglish($books).' Customers and vendors are under Sales and Purchases.',
                default => 'Tell me what you want to do in '.$company.' and I will walk you through it.',
            };
        }

        return match ($topic) {
            'hr' => 'من الموارد البشرية تلاقي الموظفين والعقود والإجازات والحضور والعهد ومسيرات الرواتب. '.$this->briefArabic($books),
            'reports' => 'من التقارير تلاقي ميزان المراجعة وقائمة الدخل والميزانية وأعمار الديون. الأرقام تُقرأ من دفتر الأستاذ.',
            'banking' => 'من البنوك تستورد الكشف، تطابق الحركات، وتسوّي الحساب.',
            'customers' => $this->briefArabic($books).' العملاء تحت المبيعات والموردون تحت المشتريات.',
            default => 'حاضر. قولي اللي تبيه في '.$company.' وأرد عليك بشكل مباشر.',
        };
    }

    /**
     * @param  array{company: string, person: string, brief: string, menu: string, invoices: list<string>, bills: list<string>}  $books
     */
    private function briefEnglish(array $books): string
    {
        $count = count($books['invoices']);

        if ($count === 0) {
            return 'There are no invoices on file yet.';
        }

        return 'I can see the latest '.$count.($count === 30 ? ' of the invoices' : ' invoices').'.';
    }

    /**
     * @param  array{company: string, person: string, brief: string, menu: string, invoices: list<string>, bills: list<string>}  $books
     */
    private function briefArabic(array $books): string
    {
        $count = count($books['invoices']);

        if ($count === 0) {
            return 'لسه مفيش فواتير متسجلة.';
        }

        return 'شايف أحدث '.$count.' فاتورة.';
    }

    private function procedure(string $message, bool $arabic): ?string
    {
        $text = mb_strtolower($message);
        $asking = $this->isHowTo($text);
        $aboutTheirBooks = preg_match('/عندي|فواتيري|كم |رصيد|my |list|show me|وريني|أحدث|احدث/u', $text) === 1;

        $statements = preg_match('/قوائم|قائمة الدخل|ميزانية|ميزان المراجعة|تدفق|financial statement|income statement|balance sheet|trial balance|cash flow/u', $text) === 1;
        if ($statements) {
            return $this->statementSteps($arabic);
        }

        $estimate = preg_match('/عرض سعر|عروض|estimate|quotation|\bquote\b/u', $text) === 1;
        if ($estimate && ($asking || ! $aboutTheirBooks)) {
            return $this->estimateSteps($arabic);
        }

        $invoice = str_contains($text, 'فواتير') || str_contains($text, 'فاتور') || str_contains($text, 'invoice');
        if ($invoice && $asking && ! $aboutTheirBooks) {
            return $this->invoiceSteps($arabic);
        }

        $bill = str_contains($text, 'مشتري') || str_contains($text, 'مورد') || str_contains($text, 'bill') || str_contains($text, 'vendor');
        if ($bill && $asking && ! $aboutTheirBooks) {
            return $this->billSteps($arabic);
        }

        if ($asking && (str_contains($text, 'عميل') || str_contains($text, 'customer'))) {
            return $this->customerSteps($arabic);
        }

        if ($asking && (str_contains($text, 'قيد') || str_contains($text, 'يومية') || str_contains($text, 'journal'))) {
            return $this->journalSteps($arabic);
        }

        if ($asking && (str_contains($text, 'بنك') || str_contains($text, 'bank') || str_contains($text, 'تسو'))) {
            return $this->bankingSteps($arabic);
        }

        if ($asking && (str_contains($text, 'تقرير') || str_contains($text, 'report'))) {
            return $this->statementSteps($arabic);
        }

        if ($asking && (str_contains($text, 'موظف') || str_contains($text, 'موارد') || str_contains($text, 'اجاز') || str_contains($text, 'إجاز') || str_contains($text, 'payroll') || str_contains($text, 'leave'))) {
            return $this->hrSteps($arabic);
        }

        return null;
    }

    private function isHowTo(string $text): bool
    {
        return preg_match('/ازاي|إزاي|ازاى|كيف|طريقة|خطوات|فين|وين|منين|where|how|step/u', $text) === 1;
    }

    private function statementSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'القوائم المالية تُعرض من التقارير، وأرقامها تأتي من القيود المرحّلة.',
                '1. افتح «التقارير» من القائمة الجانبية.',
                '2. في قسم «الشركة والمالية» ستجد:',
                '   • «الميزانية العمومية»: الأصول والالتزامات وحقوق الملكية في تاريخ تحدده.',
                '   • «قائمة الدخل»: الإيرادات والمصروفات وصافي الربح خلال فترة.',
                '   • «التدفق النقدي»: حركة النقد من التشغيل والاستثمار والتمويل.',
                '3. في قسم «المحاسب والضرائب» ستجد «ميزان المراجعة» و«الأستاذ العام».',
                '4. افتح التقرير، حدّد التاريخ أو الفترة، ثم اعرضه أو اطبعه.',
                'المسودات غير المرحّلة لا تدخل هذه القوائم.',
            ]);
        }

        return implode("\n", [
            'The financial statements are under Reports. Their figures come from posted entries.',
            '1. Open Reports in the sidebar.',
            '2. Under Company & Financial you will find:',
            '   • Balance Sheet: assets, liabilities, and equity as of a date.',
            '   • Income Statement: income, expenses, and net profit for a period.',
            '   • Cash Flow: cash from operating, investing, and financing activity.',
            '3. Under Accountant & Taxes you will find the Trial Balance and the General Ledger.',
            '4. Open the report, set the date or period, then view or print it.',
            'Draft documents that are not posted stay out of these statements.',
        ]);
    }

    private function estimateSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'عرض السعر يُنشأ من المبيعات، ولا يرحّل قيدًا حتى يتحوّل إلى فاتورة.',
                '1. افتح «مبيعات» من القائمة الجانبية.',
                '2. اختر «عروض الأسعار».',
                '3. اضغط «عرض أسعار جديد».',
                '4. حدّد العميل، تاريخ العرض، وتاريخ الانتهاء.',
                '5. أضف البنود: الوصف، الكمية، وسعر الوحدة، ثم احفظ.',
                '6. من شاشة العرض يمكنك طباعته، أو تسجيل قبوله، أو تحويله إلى فاتورة بعد موافقة العميل.',
            ]);
        }

        return implode("\n", [
            'A quote is created under Sales. It does not post to the ledger until you convert it to an invoice.',
            '1. Open Sales in the sidebar.',
            '2. Choose Estimates.',
            '3. Click New estimate.',
            '4. Select the customer, the estimate date, and the expiry date.',
            '5. Add the lines: description, quantity, and unit price, then save.',
            '6. From the estimate you can print it, mark it accepted, or convert it to an invoice once the customer agrees.',
        ]);
    }

    private function invoiceSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'فاتورة البيع تُنشأ من المبيعات، والقيد يُكتب عند الترحيل.',
                '1. افتح «مبيعات» من القائمة الجانبية.',
                '2. اختر «الفواتير».',
                '3. اضغط «فاتورة جديدة».',
                '4. حدّد العميل وتاريخ الفاتورة وتاريخ الاستحقاق.',
                '5. أضف البنود، ثم احفظ.',
                '6. رحّل الفاتورة ليُكتب القيد ويتحدّث رصيد العميل.',
                '7. التحصيل يتم من «المقبوضات» داخل المبيعات، بربط المبلغ بالفاتورة.',
            ]);
        }

        return implode("\n", [
            'A sales invoice is created under Sales. The journal entry is written when you post it.',
            '1. Open Sales in the sidebar.',
            '2. Choose Invoices.',
            '3. Click New invoice.',
            '4. Select the customer, the invoice date, and the due date.',
            '5. Add the lines, then save.',
            '6. Post the invoice so the entry is written and the customer balance updates.',
            '7. Record the collection under Receipts in Sales, and apply the amount to the invoice.',
        ]);
    }

    private function billSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'فاتورة المورد تُسجَّل من المشتريات.',
                '1. افتح «المشتريات» من القائمة الجانبية.',
                '2. اختر «فواتير المشتريات».',
                '3. أنشئ فاتورة جديدة وحدّد المورد والتاريخ.',
                '4. أضف البنود ثم احفظ، ورحّلها ليُكتب القيد.',
                '5. السداد يتم من «مدفوعات الفواتير المستلمة» داخل المشتريات.',
            ]);
        }

        return implode("\n", [
            'A vendor bill is recorded under Purchases.',
            '1. Open Purchases in the sidebar.',
            '2. Choose Bills.',
            '3. Create a bill and select the vendor and the date.',
            '4. Add the lines, save, then post it so the entry is written.',
            '5. Pay it from Bill payments under Purchases.',
        ]);
    }

    private function customerSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'العميل يُضاف من المبيعات قبل إنشاء عرض السعر أو الفاتورة.',
                '1. افتح «مبيعات» ثم «العملاء».',
                '2. أنشئ عميلاً جديدًا واكتب الاسم وبيانات التواصل.',
                '3. احفظ. بعد ذلك يظهر في قائمة العملاء داخل عرض السعر والفاتورة.',
                'رصيد العميل يتحدّث من الفواتير والمقبوضات المرحّلة، لا من العروض.',
            ]);
        }

        return implode("\n", [
            'Add the customer under Sales before you create a quote or an invoice.',
            '1. Open Sales, then Customers.',
            '2. Create a customer and enter the name and contact details.',
            '3. Save. The customer then appears on estimates and invoices.',
            'The customer balance updates from posted invoices and receipts, not from quotes.',
        ]);
    }

    private function journalSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'القيد اليدوي يُكتب من المحاسبة.',
                '1. افتح «المحاسبة» من القائمة الجانبية.',
                '2. اختر «اليومية».',
                '3. أنشئ قيدًا، واختر الحسابات، واجعل المدين مساويًا للدائن.',
                '4. احفظ ثم رحّل القيد ليظهر في ميزان المراجعة والقوائم.',
                'دليل الحسابات في نفس القائمة إذا احتجت حسابًا غير موجود.',
            ]);
        }

        return implode("\n", [
            'A manual journal entry is written under Accounting.',
            '1. Open Accounting in the sidebar.',
            '2. Choose Journal.',
            '3. Create an entry, pick the accounts, and keep debits equal to credits.',
            '4. Save, then post it so it appears on the trial balance and the statements.',
            'The Chart of Accounts is in the same menu if you need an account that is not there yet.',
        ]);
    }

    private function bankingSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'التسوية البنكية تتم من الخدمات المصرفية.',
                '1. افتح «الخدمات المصرفية» ثم «سجل البنك».',
                '2. استورد كشف الحساب.',
                '3. طابق كل حركة في الكشف مع القيد أو المستند المقابل.',
                '4. أغلق التسوية عندما يتساوى رصيد الكشف مع رصيد الدفاتر.',
            ]);
        }

        return implode("\n", [
            'Bank reconciliation is done under Banking.',
            '1. Open Banking, then the Bank register.',
            '2. Import the statement.',
            '3. Match each statement line to the corresponding entry or document.',
            '4. Finish the reconciliation when the statement balance equals the book balance.',
        ]);
    }

    private function hrSteps(bool $arabic): string
    {
        if ($arabic) {
            return implode("\n", [
                'شؤون الموظفين داخل «الموارد البشرية».',
                '1. افتح «الموارد البشرية» من القائمة الجانبية.',
                '2. ملفات الموظفين والأقسام والعقود تحت قسم التنظيم.',
                '3. الإجازات والحضور تحت قسم الوقت والإجازات.',
                '4. مسيرات الرواتب والعهد في الأقسام التالية داخل نفس القائمة.',
            ]);
        }

        return implode("\n", [
            'People operations live under Human Resources.',
            '1. Open Human Resources in the sidebar.',
            '2. Employee profiles, departments, and contracts are under Organization.',
            '3. Leave and attendance are under Time & leave.',
            '4. Payroll runs and custody are the following sections in the same menu.',
        ]);
    }

    private function procedureNotes(): string
    {
        return implode("\n", [
            'Quote: Sales → Estimates → New estimate. It does not post until converted to an invoice.',
            'Invoice: Sales → Invoices → New invoice → save → post. Collect money under Sales → Receipts.',
            'Bill: Purchases → Bills → post. Pay under Purchases → Bill payments.',
            'Customer: Sales → Customers.',
            'Statements: Reports → Company & Financial (Balance Sheet, Income Statement, Cash Flow). Trial Balance and General Ledger are under Accountant & Taxes. Posted entries only.',
            'Journal: Accounting → Journal. Debits must equal credits, then post.',
            'Banking: Banking → Bank register → import statement → match → reconcile.',
            'HR: Human Resources → employee profiles, contracts, leave, attendance, payroll, custody.',
            'Users: the signed-in user count in the snapshot answers "how many users".',
        ]);
    }

    private function asksForUserCount(string $message): bool
    {
        $text = mb_strtolower($message);
        $aboutUsers = preg_match('/مستخدم|يوزر|\busers?\b/u', $text) === 1;
        $aboutCount = preg_match('/كم|كام|عدد|how many|count/u', $text) === 1;

        return $aboutUsers && $aboutCount;
    }

    private function isGreeting(string $message): bool
    {
        $text = mb_strtolower(trim($message));
        $text = (string) preg_replace('/[!?.،\s]+$/u', '', $text);

        if ($text === '' || mb_strlen($text) > 60) {
            return false;
        }

        return preg_match('/\b(hi|hello|hey|how are you|how r you|good morning|good evening|thanks|thank you)\b|هلا|حياك|يا هلا|اهلين|أهلين|اهلا|أهلا|مرحبا|مرحبًا|السلام|هاي|ازيك|إزيك|كيفك|كيف حالك|عامل ايه|عامل إيه|شكرا|شكرًا|صباح الخير|مساء الخير/u', $text) === 1;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
