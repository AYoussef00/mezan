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

        foreach (array_slice($history, -8) as $turn) {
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
                    'temperature' => 0.8,
                    'max_tokens' => 700,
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
            'You are a colleague inside mezan, chatting with '.$books['person'].' about their organization "'.$books['company'].'".',
            'Talk like a person in a messaging app. Warm, plain, and short. Match the language they write in. Default locale: '.$locale.'.',
            'Answer the actual sentence they sent. If they say hello or ask how you are, answer that first in one sentence. Do not reply with a menu of screens unless they ask where to do something.',
            'You know their books from the snapshot below. When they ask about invoices, bills, customers, vendors, or balances, use those figures and names.',
            'The invoice and bill lists are the newest records. The counts cover every document. If they ask for one that is not in the list, say you are looking at the latest ones and point them to the screen. Never invent invoice numbers, names, or amounts.',
            'Screens they can open:',
            $books['menu'] !== '' ? $books['menu'] : 'Sales (invoices, customers), Purchases (bills, vendors), Banking, Reports, Human Resources.',
            'Books snapshot:',
            $books['brief'],
            $books['invoices'] === [] ? 'No invoices yet.' : "Latest invoices:\n".implode("\n", $books['invoices']),
            $books['bills'] === [] ? 'No bills yet.' : "Latest bills:\n".implode("\n", $books['bills']),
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
            ])),
            'menu' => $this->menu($company, $user),
            'invoices' => $invoices,
            'bills' => $bills,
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

        if ($this->isGreeting($message)) {
            $name = $person !== '' ? ' '.$person : '';

            return $arabic
                ? "أهلًا{$name}. أنا تمام، قدامي حساب {$company}. ".$this->briefArabic($books).' تحب نبص على فاتورة ولا على شاشة معينة؟'
                : "Hi{$name}. I'm good. I'm looking at {$company}. ".$this->briefEnglish($books).' Want me to check an invoice or point you to a screen?';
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
                default => $this->briefEnglish($books).' Ask me about an invoice, a bill, or the screen you need.',
            };
        }

        return match ($topic) {
            'hr' => 'من الموارد البشرية تلاقي الموظفين والعقود والإجازات والحضور والعهد ومسيرات الرواتب. '.$this->briefArabic($books),
            'reports' => 'من التقارير تلاقي ميزان المراجعة وقائمة الدخل والميزانية وأعمار الديون. الأرقام تُقرأ من دفتر الأستاذ.',
            'banking' => 'من البنوك تستورد الكشف، تطابق الحركات، وتسوّي الحساب.',
            'customers' => $this->briefArabic($books).' العملاء تحت المبيعات والموردون تحت المشتريات.',
            default => $this->briefArabic($books).' اسألني عن فاتورة، فاتورة مورد، أو الشاشة اللي محتاجها.',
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

    private function isGreeting(string $message): bool
    {
        $text = mb_strtolower(trim($message));
        $text = (string) preg_replace('/[!?.،\s]+$/u', '', $text);

        foreach ([
            'hi', 'hello', 'hey', 'how are you', 'how r you', 'good morning', 'good evening',
            'السلام عليكم', 'مرحبا', 'مرحبًا', 'اهلا', 'أهلا', 'هاي', 'ازيك', 'إزيك', 'كيفك', 'كيف حالك', 'عامل ايه', 'عامل إيه',
        ] as $needle) {
            if ($text === $needle || str_starts_with($text, $needle.' ')) {
                return true;
            }
        }

        return false;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
