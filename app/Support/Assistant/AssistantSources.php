<?php

namespace App\Support\Assistant;

use App\Enums\AccountType;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\User;
use App\Scopes\CompanyScope;
use App\Services\Inventory\InventoryLookup;
use App\Services\Reporting\ReportCalculator;
use App\Support\Onboarding\CompanySetupChecklist;
use App\Support\Translation\KeyExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class AssistantSources
{
    private array $chapters = [];

    private const RECORDS = [
        'invoices' => Section::Customers,
        'customers' => Section::Customers,
        'bills' => Section::Vendors,
        'vendors' => Section::Vendors,
        'accounts' => Section::Accounting,
        'organization' => Section::Settings,
        'profit' => Section::Reports,
        'receivables' => Section::Customers,
        'payables' => Section::Vendors,
        'inventory' => Section::Inventory,
    ];

    public function __construct(private User $user, private ?Company $company)
    {
        foreach (glob(resource_path('views/pages/docs/⚡*.blade.php')) ?: [] as $path) {
            $chapter = Str::after(basename($path, '.blade.php'), '⚡');
            if ($chapter !== 'site-administration' || $user->site_admin) {
                $this->chapters[$chapter] = $path;
            }
        }
    }

    public function tools(): array
    {
        $tools = [$this->tool('read_handbook', 'Consult an actual product guide. Select a chapter and use short English keywords, even for Arabic questions. Sales invoices are in customers, purchases in vendors.', array_keys($this->chapters))];
        $records = array_filter(self::RECORDS, fn ($section) => $this->allowed($section));
        if ($records) {
            $tools[] = $this->tool('lookup', 'Read up to 12 matching records in this organization by document number, account code or contact name. Empty query for latest entries. inventory: item name, SKU, exact barcode or warehouse; stock per visible warehouse. organization: setup checklist. profit: YYYY-MM-DD/YYYY-MM-DD inclusive, empty for current fiscal YTD. receivables / payables: ALL outstanding sales invoices / vendor bills grouped by currency including overdue subset, empty query only. Not a net control account balance. Monetary fields in cents; divide by 100.', array_keys($records));
        }

        return $tools;
    }

    private function tool(string $name, string $description, array $topics): array
    {
        return ['type' => 'function', 'function' => [
            'name' => $name, 'description' => $description,
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'topic' => ['type' => 'string', 'enum' => $topics],
                    'query' => ['type' => 'string'],
                ],
                'required' => ['topic', 'query'], 'additionalProperties' => false,
            ],
        ]];
    }

    public function read(string $name, array $args): string
    {
        $topic = $args['topic'] ?? null;
        $query = $args['query'] ?? '';
        if (! is_string($topic) || ! is_string($query) || mb_strlen($query) > 120) {
            return 'Unavailable';
        }
        if ($name === 'read_handbook' && isset($this->chapters[$topic])) {
            return $this->handbook($topic, $query);
        }
        if ($name !== 'lookup' || ! isset(self::RECORDS[$topic]) || ! $this->allowed(self::RECORDS[$topic])) {
            return 'Unavailable';
        }

        return json_encode($this->lookup($topic, trim($query)), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function allowed(Section $section): bool
    {
        return $this->company && $this->company->sectionEnabled($section)
            && $this->user->canAccessSection($this->company, $section)
            && ($section !== Section::Inventory || $this->company->usesInventory())
            && ($section !== Section::Settings || $this->user->can('update', $this->company));
    }

    public function inventory(string $query): array
    {
        if (! $this->allowed(Section::Inventory) || mb_strlen($query) > 120) {
            return [];
        }

        $lookup = InventoryLookup::forMember($this->company, $this->user);
        if ($lookup->warehouses->isEmpty()) {
            return [];
        }

        return $lookup->balances(search: $query)->orderBy('items.name')->orderBy('site.code')
            ->limit(12)->get()->map(fn (Item $row) => $lookup->describe($row, includeCost: true))->all();
    }

    private function handbook(string $topic, string $query): string
    {
        // Only static, user-facing copy. Never send Blade source, evaluate a template or open a model-supplied path.
        $source = file_get_contents($this->chapters[$topic]);
        $sections = preg_split('/<flux:heading\b/', $source);
        $words = array_unique(preg_split('/[^\pL\pN]+/u', mb_strtolower($query), flags: PREG_SPLIT_NO_EMPTY));
        $ranked = [];
        foreach ($sections as $section) {
            $lines = KeyExtractor::keysIn($section);
            if (! $lines) {
                continue;
            }
            $text = implode("\n", $lines);
            $heading = mb_strtolower($lines[0]);
            $body = mb_strtolower($text);
            $score = 0;
            foreach ($words as $word) {
                $score += str_contains($heading, $word) ? 4 : (int) str_contains($body, $word);
            }
            $ranked[] = ['score' => $score, 'text' => $text];
        }
        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);

        $currentRules = match ($topic) {
            'opening-balances' => 'Current rule overriding older docs: only the owner can access this. Edits stay in draft until explicit finalization, which is irreversible; existing legacy postings are read-only.',
            'creating-a-company' => 'Current supported countries: CA, US, GB, SA. Chat setup saves drafts separately from the wizard.',
            default => '',
        };

        return $currentRules."\n".mb_substr(implode("\n\n", array_column($ranked, 'text')), 0, 6500);
    }

    private function lookup(string $topic, string $query): array
    {
        $company = $this->company;
        if ($topic === 'inventory') {
            return $this->inventory($query);
        }
        if ($topic === 'profit') {
            return $this->profit($company, $query);
        }
        if (in_array($topic, ['receivables', 'payables'], true)) {
            return $query === '' ? $this->outstanding($company, $topic === 'receivables')
                : ['error' => 'Only current, organization-wide invoice totals are supported.'];
        }
        if ($topic === 'organization') {
            $items = CompanySetupChecklist::for($company)->items();
            $missing = array_filter($items, function ($item) {
                return ! $item['done'] && match ($item['key']) {
                    'customers' => $this->allowed(Section::Customers),
                    'items' => $this->allowed(Section::Lists),
                    default => true,
                };
            });

            return ['missing_setup_steps' => array_values(array_column($missing, 'label'))] + $company->only([
                'name', 'legal_name', 'english_name', 'address_country', 'address_region', 'address_city',
                'address_line1', 'address_postal_code', 'phone', 'email', 'website', 'tax_number',
                'company_registration_number', 'currency_code', 'fiscal_year_start_month', 'timezone',
                'organization_type', 'industry',
            ]);
        }
        $like = '%'.addcslashes($query, '%_\\').'%';
        if ($topic === 'accounts') {
            return Account::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)
                ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like))
                ->orderBy('code')->limit(12)->get(['code', 'name', 'type', 'is_active'])->toArray();
        }
        if (in_array($topic, ['customers', 'vendors'], true)) {
            return Contact::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)
                ->where($topic === 'customers' ? 'is_customer' : 'is_vendor', true)
                ->where('display_name', 'like', $like)->latest('id')->limit(12)
                ->get(['display_name', 'is_active', 'currency_code'])->toArray();
        }

        $invoice = $topic === 'invoices';
        $number = $invoice ? 'invoice_no' : 'bill_no';
        $date = $invoice ? 'invoice_date' : 'bill_date';
        $model = $invoice ? Invoice::class : Bill::class;

        return $model::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)
            ->when(! $invoice, fn ($q) => $q->vendor())
            ->with(['contact' => fn ($contact) => $contact->where('company_id', $company->id)->select('id', 'display_name')])
            ->when($query !== '', fn ($q) => $q->where(fn ($q) => $q->where($number, 'like', $like)
                ->orWhereHas('contact', fn ($c) => $c->where('company_id', $company->id)->where('display_name', 'like', $like))))
            ->latest($date)->latest('id')->limit(12)
            ->get([$number, $date, 'contact_id', 'status', 'due_date', 'total_cents', 'amount_paid_cents', 'reconciled_cents', 'currency_code'])
            ->map(fn ($document) => [
                ...$document->only([$number, 'status', 'total_cents', 'amount_paid_cents', 'reconciled_cents']),
                'outstanding_cents' => $document->status?->isOpen() ? max(0, $document->balanceCents()) : 0,
                'contact' => $document->contact?->display_name,
                'date' => $document->getRawOriginal($date),
                'due' => $document->getRawOriginal('due_date'),
                'currency' => $document->currency_code ?: $company->currency_code,
            ])->all();
    }

    /** Current open documents only. Credits not applied to a document are not payments. */
    private function outstanding(Company $company, bool $sales): array
    {
        $today = $company->currentDateTime()->toDateString();
        $model = $sales ? Invoice::class : Bill::class;
        $due = 'total_cents - amount_paid_cents - reconciled_cents';
        $rows = $model::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)
            ->when(! $sales, fn ($q) => $q->vendor())->openWithBalance()
            ->selectRaw("COALESCE(NULLIF(currency_code, ''), ?) AS currency, COUNT(*) AS documents, SUM($due) AS outstanding_cents", [$company->currency_code])
            ->selectRaw("SUM(CASE WHEN due_date < ? THEN $due ELSE 0 END) AS overdue_cents", [$today])
            ->selectRaw('SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END) AS overdue_documents', [$today])
            ->groupBy('currency')->orderBy('currency')->toBase()->get();

        return ['as_of' => $today, 'currencies' => $rows->all()];
    }

    private function profit(Company $company, string $period): array
    {
        $reports = app(ReportCalculator::class);
        $end = $company->currentDateTime();
        $start = $reports->fiscalYearStart($company, $end);
        if ($period !== '') {
            [$from, $through] = array_pad(explode('/', $period, 2), 2, null);
            if (Validator::make(compact('from', 'through'), [
                'from' => ['required', 'date_format:Y-m-d'],
                'through' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ])->fails()) {
                return ['error' => 'Please specify a valid start and end date.'];
            }
            $start = CarbonImmutable::parse($from);
            $end = CarbonImmutable::parse($through);
        }
        $income = $reports->totalForType($company, AccountType::Income, $start, $end, excludeClosing: true);
        $expenses = $reports->totalForType($company, AccountType::Expense, $start, $end, excludeClosing: true);

        return [
            'basis' => 'posted ledger, accrual', 'currency' => $company->currency_code,
            'from' => $start->toDateString(), 'through' => $end->toDateString(),
            'income_cents' => $income, 'expense_cents' => $expenses, 'net_cents' => $income - $expenses,
        ];
    }
}
