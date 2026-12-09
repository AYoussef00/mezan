<?php

namespace App\Support\Assistant;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Signed-in product assistant. Uses Anthropic when a key is configured,
 * and a local guide otherwise so the panel still answers without a key.
 */
final class PlatformAssistant
{
    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function reply(string $message, array $history, string $locale, ?string $companyName): string
    {
        $key = (string) config('services.anthropic.key');

        if ($key !== '') {
            $remote = $this->askClaude($key, $message, $history, $locale, $companyName);

            if ($remote !== null) {
                return $remote;
            }
        }

        return $this->localGuide($message, $locale, $companyName);
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    private function askClaude(string $key, string $message, array $history, string $locale, ?string $companyName): ?string
    {
        $messages = [];

        foreach (array_slice($history, -8) as $turn) {
            if (! in_array($turn['role'], ['user', 'assistant'], true) || $turn['content'] === '') {
                continue;
            }

            $messages[] = [
                'role' => $turn['role'],
                'content' => $turn['content'],
            ];
        }

        $messages[] = ['role' => 'user', 'content' => $message];

        $company = $companyName !== null && $companyName !== ''
            ? "The signed-in organization is \"{$companyName}\"."
            : 'No organization is selected.';

        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->timeout(25)->post(rtrim((string) config('services.anthropic.base_url'), '/').'/v1/messages', [
                'model' => (string) config('insights.ai.model', 'claude-sonnet-4-6'),
                'max_tokens' => 700,
                'system' => implode("\n", [
                    'You are the in-app assistant for mezan, an Arabic-first cloud accounting platform.',
                    'Help the signed-in user navigate accounting, invoices, bills, banking, reports, and the HR module (employees, contracts, leave, attendance, custody, payroll).',
                    'Reply in the same language the user writes in. Default locale: '.$locale.'.',
                    $company,
                    'Do not invent balances, invoice numbers, or tax figures. If a number is not in the conversation, say you can point them to the screen instead of guessing.',
                    'Keep answers short, concrete, and professional. No markdown headings.',
                ]),
                'messages' => $messages,
            ]);

            if (! $response->successful()) {
                Log::warning('Platform assistant request failed.', ['status' => $response->status()]);

                return null;
            }

            $text = $response->json('content.0.text');

            return is_string($text) && trim($text) !== '' ? trim($text) : null;
        } catch (Throwable $exception) {
            Log::warning('Platform assistant request errored.', ['message' => $exception->getMessage()]);

            return null;
        }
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
