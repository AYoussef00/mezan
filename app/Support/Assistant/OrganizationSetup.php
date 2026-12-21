<?php

namespace App\Support\Assistant;

use App\Enums\ContributionMethod;
use App\Enums\Country;
use App\Enums\Industry;
use App\Enums\OrganizationType;
use App\Rules\CompanyName;
use App\Support\Currency;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Only validated, user-reviewed values can reach the company creation action. */
final class OrganizationSetup
{
    public const REQUIRED = ['name', 'address_country', 'address_region'];

    public const FIELDS = [
        ...self::REQUIRED, 'legal_name', 'english_name', 'organization_type', 'industry',
        'contribution_method', 'charity_registration_number', 'company_registration_number',
        'charges_tax', 'tax_number', 'currency_code', 'fiscal_year_start_month', 'start_date',
        'timezone', 'address_line1', 'address_city', 'address_postal_code', 'phone', 'email', 'website',
    ];

    public const DOCUMENT_FIELDS = [
        'name', 'address_country', 'address_region', 'legal_name', 'english_name',
        'company_registration_number', 'tax_number', 'address_line1', 'address_city',
        'address_postal_code', 'phone', 'email', 'website', 'charity_registration_number',
    ];

    public function __construct(public array $state) {}

    public static function start(bool $first): array
    {
        return [
            'first' => $first, 'revision' => 0, 'step' => 'documents',
            'values' => [], 'skipped' => [], 'extracted' => [], 'files' => [],
        ];
    }

    public function country(): ?Country
    {
        return Country::tryFrom($this->state['values']['address_country'] ?? '');
    }

    public function fields(): array
    {
        $values = $this->state['values'];
        $type = OrganizationType::tryFrom($values['organization_type'] ?? '');
        $labels = trans('assistant.fields');
        $fields = [];
        foreach (self::FIELDS as $key) {
            $fields[$key] = $labels[$key];
        }
        if (! $type?->isNonProfit()) {
            unset($fields['contribution_method']);
        }
        if ($type !== OrganizationType::Charity) {
            unset($fields['charity_registration_number']);
        }
        if (in_array($this->country(), [Country::Canada, Country::UnitedStates], true)) {
            unset($fields['company_registration_number']);
        }
        if (($values['charges_tax'] ?? null) === 'no' && ! isset($values['tax_number'])) {
            unset($fields['tax_number']);
        }

        return $fields;
    }

    public function choices(string $field): array
    {
        return match ($field) {
            'address_country' => array_column(Country::options(), 'label', 'value'),
            'address_region' => array_map(fn ($name) => __($name), $this->country()?->regions() ?? []),
            'organization_type' => array_column(OrganizationType::options($this->country()), 'label', 'value'),
            'industry' => array_column(Industry::options(), 'label', 'value'),
            'contribution_method' => array_column(ContributionMethod::options(), 'label', 'value'),
            'currency_code' => Currency::selectable(),
            'fiscal_year_start_month' => collect(range(1, 12))->mapWithKeys(fn ($i) => [
                $i => Carbon::create(2026, $i, 1)->translatedFormat('F'),
            ])->all(),
            'timezone' => array_combine(timezone_identifiers_list(), timezone_identifiers_list()),
            'charges_tax' => ['yes' => __('Yes'), 'no' => __('No')],
            default => [],
        };
    }

    public function defaults(): array
    {
        $country = $this->country();

        return [
            'currency_code' => $country?->defaultCurrencyCode(),
            'fiscal_year_start_month' => $country?->defaultFiscalYearStartMonth(),
            'timezone' => $country?->defaultTimezone($this->state['values']['address_region'] ?? null),
            'industry' => Industry::General->value,
            'contribution_method' => ContributionMethod::default()->value,
        ];
    }

    public function display(string $field, string $value): string
    {
        return $this->choices($field)[$value] ?? $value;
    }

    public function score(): int
    {
        $fields = $this->fields();

        return (int) round(100 * count(array_intersect_key($this->state['values'], $fields)) / count($fields));
    }

    public function missingRequired(): array
    {
        return array_diff(self::REQUIRED, array_keys($this->state['values']));
    }

    public function review(): void
    {
        $this->state['step'] = 'review';
        unset($this->state['editing']);
    }

    public function edit(string $field): void
    {
        abort_unless(isset($this->fields()[$field]), 422);
        if ($field === 'address_region' && ! $this->country()) {
            $field = 'address_country';
        }
        $this->state['editing'] = $this->state['step'] === 'review';
        $this->state['step'] = $field;
    }

    public function advance(): void
    {
        if (! empty($this->state['editing'])) {
            $this->review();

            return;
        }
        $this->state['step'] = $this->nextQuestion() ?? 'review';
    }

    public function nextQuestion(): ?string
    {
        $remaining = array_diff_key($this->fields(), $this->state['values'], $this->state['skipped']);
        if (! $this->country()) {
            unset($remaining['address_region']);
        }

        return array_key_first($remaining);
    }

    public static function isSkip(string $answer): bool
    {
        return preg_match('/^(?:ما معي|ما عندي|مو عندي|مو معي|مو متاح[ةه]?|ما أدري|ما ادري|مو الحين|مش معايا|مش عندي|معنديش|ما ?عنديش|مش متاح[ةه]?|مش عارف|مش دلوقتي|بعدين|لاحق[اً]?|تخط[يى]|سكيب|skip|not now|passer)(?: (?:دلوقتي|الحين))?[.!؟،\s]*$/iu', trim($answer)) === 1;
    }

    public function answer(string $answer): void
    {
        $step = $this->state['step'];
        $answer = trim($answer);
        $skip = self::isSkip($answer);
        if ($step === 'documents') {
            if (! $skip) {
                throw ValidationException::withMessages(['draft' => trans('assistant.start_hint')]);
            }
        } elseif (isset($this->fields()[$step])) {
            if ($skip) {
                $this->state['skipped'][$step] = true;
                unset($this->state['values'][$step], $this->state['extracted'][$step]);
                if ($step === 'address_country') {
                    $this->clearJurisdiction();
                }
            } else {
                $this->put($step, $answer);
                unset($this->state['extracted'][$step]);
            }
        } else {
            abort(422);
        }
        $this->prune();
        $this->advance();
    }

    /** Validate every proposed answer in dependency order. No partial changes on a rejected turn. */
    public function applyAnswers(array $values): void
    {
        $copy = clone $this;
        foreach (self::FIELDS as $key) {
            if (! isset($values[$key])) {
                continue;
            }
            if (! isset($copy->fields()[$key])) {
                throw ValidationException::withMessages(['draft' => trans('assistant.clarify')]);
            }
            $copy->put($key, $values[$key]);
            unset($copy->state['extracted'][$key]);
        }
        $copy->prune();
        $step = $copy->state['step'];
        if ($step === 'documents' || isset($values[$step]) || ($step !== 'review' && ! isset($copy->fields()[$step]))) {
            $copy->advance();
        }
        $this->state = $copy->state;
    }

    public function prompt(): string
    {
        $step = $this->state['step'];
        if ($step === 'review') {
            return trans('assistant.review_title');
        }
        if ($step === 'documents') {
            return trans('assistant.intro');
        }
        $prompts = trans('assistant.prompts');

        return $prompts[$step] ?? trans('assistant.ask', ['field' => $this->fields()[$step]]);
    }

    public function certificateValue(string $field): ?string
    {
        if (! in_array($field, self::DOCUMENT_FIELDS, true) || ! isset($this->fields()[$field])) {
            return null;
        }

        $saved = $this->state['certificate'][$field] ?? (isset($this->state['extracted'][$field]) ? $this->state['values'][$field] : null);
        if ($saved === null) {
            return null;
        }
        // A country selected after the upload can change the identifier format.
        $value = $this->normalize($field, $saved);
        try {
            $this->validateValue($field, $value);
        } catch (ValidationException) {
            return null;
        }

        return $value;
    }

    public function restoreCertificateValue(string $field): bool
    {
        $value = $this->certificateValue($field);
        if ($value === null || isset($this->state['values'][$field])) {
            return false;
        }
        $this->applyAnswers([$field => $value]);
        $this->state['extracted'][$field] = true;

        return true;
    }

    /**
     * @param  array{disk: string, path: string, original_filename: string, mime_type: string, size_bytes: int}  $file
     */
    public function rememberFile(array $file): void
    {
        $files = is_array($this->state['files'] ?? null) ? $this->state['files'] : [];
        $files[] = $file;
        $this->state['files'] = $files;
    }

    /** Merge one document without replacing earlier answers or accepting accounting instructions. */
    public function extract(array $suggestions): int
    {
        $added = 0;
        $country = $suggestions['address_country'] ?? null;
        if (is_string($country) && filled($country) && $this->country()
            && strtoupper(trim($country)) !== $this->country()->value) {
            return 0;
        }
        // A second document must not silently mix two organizations' contact details.
        foreach (['tax_number', 'company_registration_number'] as $key) {
            $incoming = $suggestions[$key] ?? null;
            $existing = $this->state['values'][$key] ?? null;
            if ($existing && is_string($incoming) && filled($incoming)) {
                $incoming = $this->normalize($key, trim($incoming));
                if (mb_strtoupper($incoming) !== mb_strtoupper($existing)) {
                    return 0;
                }
            }
        }
        foreach (self::DOCUMENT_FIELDS as $field) {
            $value = $suggestions[$field] ?? null;
            if (! is_string($value) || blank($value) || isset($this->state['values'][$field])
                || ! isset($this->fields()[$field]) || ($field === 'address_region' && ! $this->country())) {
                continue;
            }
            try {
                $this->put($field, trim($value));
                $this->state['extracted'][$field] = true;
                // Keep validated facts so a skipped value can be recalled later.
                $this->state['certificate'][$field] = $this->state['values'][$field];
                $added++;
            } catch (ValidationException) {
                // Leave uncertain fields empty so the assistant asks for them.
            }
        }
        $this->prune();

        return $added;
    }

    private function prune(): void
    {
        $fields = $this->fields();
        foreach (['values', 'extracted', 'skipped'] as $key) {
            $this->state[$key] = array_intersect_key($this->state[$key], $fields);
        }
    }

    private function normalize(string $field, string $value): string
    {
        if ($field === 'address_country') {
            $value = match ($value) {
                'السعودية', 'السعوديه', 'المملكة', 'KSA' => 'SA',
                'أمريكا', 'امريكا', 'USA' => 'US',
                'بريطانيا', 'UK' => 'GB',
                'كندا' => 'CA',
                default => $value,
            };
        }
        if (! in_array($field, ['name', 'legal_name', 'english_name', 'address_line1', 'address_city'], true)) {
            $value = strtr($value, array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩'), range(0, 9)));
        }
        $country = $this->country();
        if ($field === 'address_region' && $country === Country::SaudiArabia && ctype_digit($value)) {
            $value = str_pad($value, 2, '0', STR_PAD_LEFT);
        }
        $choices = $this->choices($field);
        foreach ($choices as $code => $label) {
            if (in_array(mb_strtolower($value), [mb_strtolower((string) $code), mb_strtolower($label)], true)) {
                $value = (string) $code;
                break;
            }
        }
        if ($country && $field === 'tax_number') {
            return (string) $country->normalizeTaxNumber($value);
        }
        if ($country && $field === 'company_registration_number') {
            return (string) $country->normalizeCompanyRegistrationNumber($value);
        }

        return $value;
    }

    private function put(string $field, string $value): void
    {
        $country = $this->country();
        $value = $this->normalize($field, $value);
        $this->validateValue($field, $value);

        if ($field === 'address_country' && $value !== $country?->value) {
            if ($country) {
                $this->clearJurisdiction();
            } else {
                $selected = Country::from($value);
                if (isset($this->state['values']['tax_number'])) {
                    $tax = $selected->normalizeTaxNumber($this->state['values']['tax_number']);
                    if ($selected->isValidTaxNumber($tax)) {
                        $this->state['values']['tax_number'] = $tax;
                    } else {
                        unset($this->state['values']['tax_number'], $this->state['extracted']['tax_number']);
                    }
                }
                if (isset($this->state['values']['company_registration_number'])) {
                    $this->state['values']['company_registration_number'] = $selected->normalizeCompanyRegistrationNumber($this->state['values']['company_registration_number']);
                }
            }
            if ($value !== 'CA' && ($this->state['values']['organization_type'] ?? '') === 'charity') {
                unset($this->state['values']['organization_type']);
            }
        }
        $this->state['values'][$field] = $value;
        unset($this->state['skipped'][$field]);
    }

    private function clearJurisdiction(): void
    {
        unset($this->state['certificate']);
        foreach (['address_region', 'tax_number', 'company_registration_number', 'currency_code', 'timezone', 'fiscal_year_start_month'] as $key) {
            unset($this->state['values'][$key], $this->state['extracted'][$key], $this->state['skipped'][$key]);
        }
    }

    private function validateValue(string $field, string $value): void
    {
        $rules = match ($field) {
            'name' => [new CompanyName, 'regex:/[\pL\pN]/u'],
            'email' => ['email'],
            'phone' => ['max:50', 'regex:/^(?=(?:\D*\d){6,})\+?[\d() .-]+$/'],
            'website' => ['url:http,https'],
            'address_postal_code' => ['max:32'],
            'company_registration_number' => ['max:32', 'regex:/^[A-Za-z0-9]+$/'],
            'charity_registration_number' => ['regex:/^\d{9}RR\d{4}$/'],
            'start_date' => ['date_format:Y-m-d'],
            'tax_number' => ['max:50', 'regex:/[0-9]/'],
            'legal_name', 'english_name', 'address_line1', 'address_city' => [],
            default => [Rule::in(array_keys($this->choices($field)))],
        };
        $validator = Validator::make(['draft' => $value], ['draft' => ['required', 'string', 'max:255', ...$rules]]);
        if ($validator->fails() || ($field === 'tax_number' && $this->country()?->isValidTaxNumber($value) === false)) {
            if ($field === 'tax_number' && $this->country() === Country::SaudiArabia) {
                throw ValidationException::withMessages(['draft' => trans('assistant.sa_tax')]);
            }
            throw ValidationException::withMessages(['draft' => trans('assistant.invalid', ['field' => $this->fields()[$field]])]);
        }
    }

    public function validated(): array
    {
        if ($this->state['step'] !== 'review' || $this->missingRequired()) {
            throw ValidationException::withMessages(['draft' => trans('assistant.required')]);
        }
        $values = array_intersect_key($this->state['values'], $this->fields());
        foreach ($values as $field => $value) {
            $this->validateValue($field, $value);
        }

        return $values;
    }
}
