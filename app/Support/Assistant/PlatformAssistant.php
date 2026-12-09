<?php

namespace App\Support\Assistant;

use App\Models\Company;
use App\Models\Invoice;
use App\Scopes\CompanyScope;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Signed-in product assistant. Uses OpenAI when a key is configured, with a
 * snapshot of the current organization's invoices, and a local guide otherwise.
 */
final class PlatformAssistant
{
    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function reply(string $message, array $history, string $locale, ?Company $company): string
    {
        $key = (string) config('services.openai.key');

        if ($key !== '') {
            $remote = $this->askOpenAi($key, $message, $history, $locale, $company);

            if ($remote !== null) {
                return $remote;
            }
        }

        return $this->localGuide($message, $locale, $company?->name);
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    private function askOpenAi(string $key, string $message, array $history, string $locale, ?Company $company): ?string
    {
        $messages = [[
            'role' => 'system',
            'content' => $this->instructions($locale, $company),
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
                    'temperature' => 0.7,
                    'max_tokens' => 700,
                    'messages' => $messages,
                ]);

            if (! $response->successful()) {
                Log::warning('Platform assistant request failed.', ['status' => $response->status()]);

                return null;
            }

            $text = $response->json('choices.0.message.content');

            return is_string($text) && trim($text) !== '' ? trim($text) : null;
        } catch (Throwable $exception) {
            Log::warning('Platform assistant request errored.', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    private function instructions(string $locale, ?Company $company): string
    {
        $name = $company?->name ?: 'the signed-in organization';

        return implode("\n", [
            'You are the in-app assistant for mezan, sitting with a colleague who uses the accounting system.',
            'Talk like a person: warm, plain, and brief. Two to six sentences. No markdown headings, no bullet walls unless they asked for a list.',
            'Reply in the same language the user writes in. Default locale: '.$locale.'.',
            'Help them find the screen and explain how mezan works: sales invoices, bills, customers, vendors, banking, reports, and human resources (employees, contracts, leave, attendance, custody, payroll).',
            'The organization in front of them is "'.$name.'". Use only the snapshot below for numbers, names, and invoice facts.',
            'If an invoice or figure is not in the snapshot, say you are looking at the latest invoices and point them to Sales for the full list. Never invent invoice numbers, totals, or balances.',
            'Snapshot:',
            $this->snapshot($company),
        ]);
    }

    private function snapshot(?Company $company): string
    {
        if ($company === null) {
            return 'No organization is selected.';
        }

        $currency = (string) ($company->currency_code ?: '');
        $invoices = Invoice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->with('contact:id,display_name')
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->limit(25)
            ->get([
                'id', 'contact_id', 'invoice_no', 'invoice_date', 'due_date', 'status',
                'total_cents', 'amount_paid_cents', 'currency_code',
            ]);

        $counts = Invoice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $lines = [
            'Name: '.$company->name,
            'Home currency: '.($currency !== '' ? $currency : 'unset'),
            'Invoice counts by status: '.($counts->isEmpty() ? 'none' : $counts->map(fn ($count, $status) => $status.': '.$count)->implode(', ')),
            'Latest invoices (newest first, up to 25):',
        ];

        if ($invoices->isEmpty()) {
            $lines[] = 'This organization has no invoices yet. They are created under Sales.';

            return implode("\n", $lines);
        }

        foreach ($invoices as $invoice) {
            $contact = $invoice->contact;
            $customer = $contact?->display_name ?: 'No customer';
            $total = number_format(((int) $invoice->total_cents) / 100, 2, '.', '');
            $paid = number_format(((int) $invoice->amount_paid_cents) / 100, 2, '.', '');
            $money = $invoice->currency_code ?: $currency;
            $lines[] = sprintf(
                '- %s | %s | %s | due %s | %s | total %s %s | paid %s',
                $invoice->invoice_no ?: '#'.$invoice->id,
                $customer,
                optional($invoice->invoice_date)->toDateString() ?: 'no date',
                optional($invoice->due_date)->toDateString() ?: 'no due date',
                $invoice->status?->value ?? 'unknown',
                $total,
                $money,
                $paid,
            );
        }

        return implode("\n", $lines);
    }

    private function localGuide(string $message, string $locale, ?string $companyName): string
    {
        $arabic = str_starts_with($locale, 'ar') || preg_match('/\p{Arabic}/u', $message) === 1;
        $haystack = mb_strtolower($message);
        $company = $companyName ?: ($arabic ? 'منشأتك' : 'your organization');

        $topic = match (true) {
            str_contains($haystack, 'فواتير') || str_contains($haystack, 'فاتور') || str_contains($haystack, 'invoice') => 'invoices',
            str_contains($haystack, 'موظف') || str_contains($haystack, 'اجاز') || str_contains($haystack, 'إجاز') || str_contains($haystack, 'راتب') || str_contains($haystack, 'عهد') || str_contains($haystack, 'hr') || str_contains($haystack, 'payroll') || str_contains($haystack, 'leave') => 'hr',
            str_contains($haystack, 'تقرير') || str_contains($haystack, 'report') => 'reports',
            str_contains($haystack, 'بنك') || str_contains($haystack, 'bank') => 'banking',
            str_contains($haystack, 'مورد') || str_contains($haystack, 'customer') || str_contains($haystack, 'vendor') => 'contacts',
            default => 'general',
        };

        if (! $arabic) {
            return match ($topic) {
                'invoices' => "Open Sales to create or review invoices for {$company}. A posted invoice writes a balanced journal entry, and the customer balance updates from that entry.",
                'hr' => 'Open Human Resources for employees, contracts, leave, attendance, custody, and payroll. Payroll runs are still gross-only until deductions are added.',
                'reports' => 'Open Reports for the trial balance, profit and loss, balance sheet, and aging. Those figures are read from the general ledger.',
                'banking' => 'Open Banking to import a statement, match lines, and reconcile the account.',
                'contacts' => 'Customers and vendors live under Sales and Purchases. Each contact keeps its own balance from posted documents.',
                default => "I can help you move around {$company}: invoices, bills, banking, reports, and human resources. Ask where to do a task and I will point you to the screen.",
            };
        }

        return match ($topic) {
            'invoices' => "من المبيعات تقدر تنشئ فاتورة أو تراجع فواتير {$company}. الفاتورة المرحّلة تكتب قيدًا متوازنًا، ورصيد العميل يتحدث من القيد.",
            'hr' => 'من الموارد البشرية تلاقي الموظفين والعقود والإجازات والحضور والعهد ومسيرات الرواتب. المسير الحالي يحسب الإجمالي قبل خصومات التأمينات.',
            'reports' => 'من التقارير تلاقي ميزان المراجعة وقائمة الدخل والميزانية وأعمار الديون. الأرقام تُقرأ من دفتر الأستاذ.',
            'banking' => 'من البنوك تستورد الكشف، تطابق الحركات، وتسوّي الحساب.',
            'contacts' => 'العملاء والموردون تحت المبيعات والمشتريات. رصيد كل جهة يأتي من المستندات المرحّلة.',
            default => "أقدر أساعدك تتنقل داخل {$company}: الفواتير، المشتريات، البنوك، التقارير، والموارد البشرية. اسألني عن المهمة وأقولك الشاشة المناسبة.",
        };
    }
}
