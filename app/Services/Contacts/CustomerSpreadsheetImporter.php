<?php

namespace App\Services\Contacts;

use App\Models\Company;
use App\Models\Contact;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\TaxCode;
use App\Services\Migration\Importers\CompanyCsvImporter;
use App\Services\Migration\ImportResult;
use App\Support\Currency;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Bulk-creates customers from an .xlsx workbook or a CSV file on the Customers page.
 * A row whose display name already exists in the organization is skipped.
 */
class CustomerSpreadsheetImporter implements CompanyCsvImporter
{
    private const PREVIEW_LIMIT = 200;

    /**
     * Header labels (English or Arabic) that map onto the template columns.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'name' => 'display_name',
        'customer' => 'display_name',
        'customer name' => 'display_name',
        'display name' => 'display_name',
        'الاسم' => 'display_name',
        'اسم العميل' => 'display_name',
        'اسم العرض' => 'display_name',
        'العميل' => 'display_name',
        'company' => 'company_name',
        'company name' => 'company_name',
        'اسم الشركة' => 'company_name',
        'الشركة' => 'company_name',
        'first name' => 'first_name',
        'الاسم الاول' => 'first_name',
        'الاسم الأول' => 'first_name',
        'last name' => 'last_name',
        'اسم العائلة' => 'last_name',
        'اسم العائله' => 'last_name',
        'job title' => 'job_title',
        'المسمى الوظيفي' => 'job_title',
        'المسمى' => 'job_title',
        'الوظيفة' => 'job_title',
        'email' => 'email',
        'e-mail' => 'email',
        'البريد' => 'email',
        'البريد الالكتروني' => 'email',
        'البريد الإلكتروني' => 'email',
        'الايميل' => 'email',
        'الإيميل' => 'email',
        'phone' => 'phone',
        'work phone' => 'phone',
        'telephone' => 'phone',
        'الهاتف' => 'phone',
        'هاتف' => 'phone',
        'هاتف العمل' => 'phone',
        'mobile' => 'mobile',
        'mobile phone' => 'mobile',
        'الجوال' => 'mobile',
        'جوال' => 'mobile',
        'الموبايل' => 'mobile',
        'موبايل' => 'mobile',
        'address' => 'billing_line1',
        'address line 1' => 'billing_line1',
        'billing address' => 'billing_line1',
        'العنوان' => 'billing_line1',
        'عنوان الفاتورة' => 'billing_line1',
        'address line 2' => 'billing_line2',
        'street' => 'billing_street_name',
        'street name' => 'billing_street_name',
        'الشارع' => 'billing_street_name',
        'اسم الشارع' => 'billing_street_name',
        'additional street' => 'billing_additional_street',
        'الشارع الفرعي' => 'billing_additional_street',
        'building' => 'billing_building_number',
        'building number' => 'billing_building_number',
        'رقم المبنى' => 'billing_building_number',
        'additional number' => 'billing_additional_number',
        'الرقم الاضافي' => 'billing_additional_number',
        'الرقم الإضافي' => 'billing_additional_number',
        'district' => 'billing_district',
        'الحي' => 'billing_district',
        'city' => 'billing_city',
        'المدينة' => 'billing_city',
        'region' => 'billing_region',
        'province' => 'billing_region',
        'state' => 'billing_region',
        'المنطقة' => 'billing_region',
        'postal code' => 'billing_postal_code',
        'postal' => 'billing_postal_code',
        'zip' => 'billing_postal_code',
        'الرمز البريدي' => 'billing_postal_code',
        'country' => 'billing_country',
        'الدولة' => 'billing_country',
        'tax number' => 'tax_number',
        'tax no' => 'tax_number',
        'vat' => 'tax_number',
        'vat number' => 'tax_number',
        'الرقم الضريبي' => 'tax_number',
        'الرقم الضريبى' => 'tax_number',
        'ccr' => 'ccr_number',
        'ccr number' => 'ccr_number',
        'crn' => 'ccr_number',
        'commercial registration' => 'ccr_number',
        'السجل التجاري' => 'ccr_number',
        'رقم السجل' => 'ccr_number',
        'credit limit' => 'credit_limit',
        'حد الائتمان' => 'credit_limit',
        'الحد الائتماني' => 'credit_limit',
        'credit days' => 'credit_days',
        'أيام الائتمان' => 'credit_days',
        'أيام الآجل' => 'credit_days',
        'مدة الائتمان' => 'credit_days',
        'security amount' => 'security_amount',
        'security' => 'security_amount',
        'الضمان' => 'security_amount',
        'مبلغ الضمان' => 'security_amount',
        'discount' => 'discount_limit',
        'discount limit' => 'discount_limit',
        'حد الخصم' => 'discount_limit',
        'نسبة الخصم' => 'discount_limit',
        'payment terms' => 'terms',
        'terms' => 'terms',
        'شروط الدفع' => 'terms',
        'tax code' => 'tax_code',
        'رمز الضريبة' => 'tax_code',
        'رمز ضريبي' => 'tax_code',
        'payment method' => 'payment_method',
        'طريقة الدفع' => 'payment_method',
        'currency' => 'currency_code',
        'العملة' => 'currency_code',
        'notes' => 'notes',
        'ملاحظات' => 'notes',
        'active' => 'is_active',
        'status' => 'is_active',
        'نشط' => 'is_active',
        'الحالة' => 'is_active',
        'parent' => 'parent_display_name',
        'parent customer' => 'parent_display_name',
        'العميل الرئيسي' => 'parent_display_name',
        'العميل الأب' => 'parent_display_name',
        'customername' => 'display_name',
        'customer code' => 'account_no',
        'customercode' => 'account_no',
        'كود العميل' => 'account_no',
        'رمز العميل' => 'account_no',
        'countrycode' => 'billing_country',
        'primaryphone' => 'phone',
        'postalcode' => 'billing_postal_code',
        'streetname' => 'billing_street_name',
        'additionalstreet' => 'billing_additional_street',
        'buildingnumber' => 'billing_building_number',
        'additionalnumber' => 'billing_additional_number',
        'vattaxid' => 'tax_number',
        'vat tax id' => 'tax_number',
        'groupvatnumber' => 'group_vat_number',
        'group vat number' => 'group_vat_number',
        'ccrnumber' => 'ccr_number',
        'creditdays' => 'credit_days',
        'securityamount' => 'security_amount',
        'discountlimit' => 'discount_limit',
        'accountcode' => 'gl_account_code',
        'account code' => 'gl_account_code',
    ];

    public function templateHeaders(): array
    {
        return [
            'display_name', 'account_no', 'company_name', 'first_name', 'last_name', 'job_title',
            'email', 'phone', 'mobile',
            'billing_line1', 'billing_line2', 'billing_street_name', 'billing_additional_street',
            'billing_building_number', 'billing_additional_number', 'billing_district',
            'billing_city', 'billing_region', 'billing_postal_code', 'billing_country',
            'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_region', 'shipping_postal_code', 'shipping_country',
            'tax_number', 'group_vat_number', 'ccr_number',
            'credit_limit', 'credit_days', 'security_amount', 'discount_limit',
            'terms', 'tax_code', 'payment_method', 'currency_code', 'gl_account_code',
            'parent_display_name', 'notes', 'is_active',
        ];
    }

    public function templateExampleRows(): array
    {
        return [[
            'display_name' => 'شركة الأفق',
            'account_no' => '1',
            'company_name' => 'شركة الأفق المحدودة',
            'first_name' => 'دانا',
            'last_name' => 'العلي',
            'job_title' => 'مدير',
            'email' => 'dana@example.com',
            'phone' => '0115550100',
            'mobile' => '0555550100',
            'billing_line1' => 'طريق الملك فهد',
            'billing_line2' => '',
            'billing_street_name' => 'الملك فهد',
            'billing_additional_street' => 'التحلية',
            'billing_building_number' => '1234',
            'billing_additional_number' => '5678',
            'billing_district' => 'العليا',
            'billing_city' => 'الرياض',
            'billing_region' => 'الرياض',
            'billing_postal_code' => '12211',
            'billing_country' => 'SA',
            'shipping_line1' => '',
            'shipping_line2' => '',
            'shipping_city' => '',
            'shipping_region' => '',
            'shipping_postal_code' => '',
            'shipping_country' => '',
            'tax_number' => '300000000000003',
            'group_vat_number' => '',
            'ccr_number' => '1010123456',
            'credit_limit' => '2500.00',
            'credit_days' => '30',
            'security_amount' => '1000.00',
            'discount_limit' => '10',
            'terms' => '',
            'tax_code' => '',
            'payment_method' => '',
            'currency_code' => '',
            'gl_account_code' => '',
            'parent_display_name' => '',
            'notes' => '',
            'is_active' => 'yes',
        ]];
    }

    public function previewForCompany(string $csvPath, Company $company): ImportResult
    {
        return $this->run($csvPath, $company, true);
    }

    public function commitForCompany(string $csvPath, Company $company): ImportResult
    {
        return $this->run($csvPath, $company, false);
    }

    protected function run(string $path, Company $company, bool $dryRun): ImportResult
    {
        try {
            $table = $this->readTable($path);
        } catch (Throwable $e) {
            return new ImportResult(
                isDryRun: $dryRun,
                previewRows: [],
                errors: [['row' => 0, 'message' => $e->getMessage()]],
            );
        }

        $existing = Contact::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->get(['id', 'display_name', 'is_customer']);

        /** @var array<string, list<Contact>> $existingByName */
        $existingByName = [];
        foreach ($existing as $contact) {
            $existingByName[mb_strtolower($contact->display_name)][] = $contact;
        }

        $termsByName = [];
        foreach (PaymentTerm::withoutGlobalScopes()->where('company_id', $company->id)->get(['id', 'name']) as $term) {
            $termsByName[mb_strtolower($term->name)] = $term->id;
        }

        $taxByCode = [];
        foreach (TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->get(['id', 'code']) as $code) {
            $taxByCode[mb_strtolower((string) $code->code)] = $code->id;
        }

        $methodsByName = [];
        foreach (PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->get(['id', 'name']) as $method) {
            $methodsByName[mb_strtolower($method->name)] = $method->id;
        }

        $errors = [];
        $preview = [];
        $skipped = 0;
        $creatable = 0;
        /** @var list<array<string, mixed>> $toCreate */
        $toCreate = [];
        $batchNames = [];

        foreach ($table as $record) {
            $rowNum = $record['row'];
            $cells = $record['cells'];
            $name = $cells['display_name'] ?? null;

            if ($name === null) {
                if ($this->rowHasContent($cells)) {
                    $errors[] = ['row' => $rowNum, 'message' => __('Display name is required.')];
                }

                continue;
            }

            $key = mb_strtolower($name);

            if (isset($existingByName[$key])) {
                $skipped++;
                if (count($preview) < self::PREVIEW_LIMIT) {
                    $preview[] = ['row' => $rowNum, 'name' => $name, 'action' => 'skip (exists)'];
                }

                continue;
            }

            if (isset($batchNames[$key])) {
                $code = $cells['account_no'] ?? null;
                $qualified = $code !== null ? $name.' ('.$code.')' : null;
                $qualifiedKey = $qualified !== null ? mb_strtolower($qualified) : null;

                if ($qualifiedKey !== null && ! isset($batchNames[$qualifiedKey]) && ! isset($existingByName[$qualifiedKey])) {
                    $name = $qualified;
                    $key = $qualifiedKey;
                    $cells['display_name'] = $name;
                } else {
                    $errors[] = ['row' => $rowNum, 'message' => __('This display name is repeated in this file.')];

                    continue;
                }
            }

            $payload = $this->payloadFor($cells, $rowNum, $company, $termsByName, $taxByCode, $methodsByName, $errors);

            if ($payload === null) {
                continue;
            }

            $batchNames[$key] = true;
            $payload['_row'] = $rowNum;
            $payload['_name'] = $name;
            $toCreate[] = $payload;
            $creatable++;

            if (count($preview) < self::PREVIEW_LIMIT) {
                $preview[] = ['row' => $rowNum, 'name' => $name, 'action' => 'create'];
            }
        }

        $this->validateParents($toCreate, $existingByName, $batchNames, $errors);

        $created = 0;

        if (! $dryRun && $errors === [] && $toCreate !== []) {
            try {
                $created = DB::transaction(fn () => $this->persist($toCreate, $company, $existingByName));
            } catch (Throwable $e) {
                $errors[] = ['row' => 0, 'message' => __('Import aborted: :message', ['message' => $e->getMessage()])];
                $created = 0;
            }
        }

        return new ImportResult(
            isDryRun: $dryRun,
            previewRows: $preview,
            errors: $errors,
            summary: [
                'created' => $created,
                'skipped_existing' => $skipped,
                'creatable' => $errors === [] ? $creatable : 0,
                'rows' => count($table),
            ],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $toCreate
     * @param  array<string, list<Contact>>  $existingByName
     * @param  array<string, true>  $batchNames
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function validateParents(array $toCreate, array $existingByName, array $batchNames, array &$errors): void
    {
        foreach ($toCreate as $payload) {
            $parentKey = $payload['_parent_key'];

            if ($parentKey === null) {
                continue;
            }

            if ($parentKey === mb_strtolower($payload['_name'])) {
                $errors[] = ['row' => $payload['_row'], 'message' => __('A customer cannot be its own parent.')];

                continue;
            }

            $existingParent = $existingByName[$parentKey][0] ?? null;

            if ($existingParent !== null && $existingParent->is_customer) {
                continue;
            }

            if (isset($batchNames[$parentKey])) {
                continue;
            }

            $errors[] = [
                'row' => $payload['_row'],
                'message' => __('Parent customer ":name" was not found.', ['name' => $payload['_parent_label']]),
            ];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $toCreate
     * @param  array<string, list<Contact>>  $existingByName
     */
    private function persist(array $toCreate, Company $company, array $existingByName): int
    {
        /** @var array<string, int> $createdIds */
        $createdIds = [];
        $pending = $toCreate;
        $guard = 0;

        while ($pending !== []) {
            $guard++;
            $deferred = [];

            foreach ($pending as $payload) {
                $parentKey = $payload['_parent_key'];
                $parentId = null;

                if ($parentKey !== null) {
                    if (isset($createdIds[$parentKey])) {
                        $parentId = $createdIds[$parentKey];
                    } elseif (isset($existingByName[$parentKey][0]) && $existingByName[$parentKey][0]->is_customer) {
                        $parentId = $existingByName[$parentKey][0]->id;
                    } else {
                        $deferred[] = $payload;

                        continue;
                    }
                }

                $contact = Contact::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'parent_id' => $parentId,
                    'display_name' => $payload['display_name'],
                    'account_no' => $payload['account_no'],
                    'account_code' => $payload['account_code'],
                    'company_name' => $payload['company_name'],
                    'first_name' => $payload['first_name'],
                    'last_name' => $payload['last_name'],
                    'job_title' => $payload['job_title'],
                    'email' => $payload['email'],
                    'phone' => $payload['phone'],
                    'mobile' => $payload['mobile'],
                    'billing_line1' => $payload['billing_line1'],
                    'billing_line2' => $payload['billing_line2'],
                    'billing_street_name' => $payload['billing_street_name'],
                    'billing_additional_street' => $payload['billing_additional_street'],
                    'billing_building_number' => $payload['billing_building_number'],
                    'billing_additional_number' => $payload['billing_additional_number'],
                    'billing_district' => $payload['billing_district'],
                    'billing_city' => $payload['billing_city'],
                    'billing_region' => $payload['billing_region'],
                    'billing_postal_code' => $payload['billing_postal_code'],
                    'billing_country' => $payload['billing_country'],
                    'shipping_line1' => $payload['shipping_line1'],
                    'shipping_line2' => $payload['shipping_line2'],
                    'shipping_city' => $payload['shipping_city'],
                    'shipping_region' => $payload['shipping_region'],
                    'shipping_postal_code' => $payload['shipping_postal_code'],
                    'shipping_country' => $payload['shipping_country'],
                    'tax_number' => $payload['tax_number'],
                    'ccr_number' => $payload['ccr_number'],
                    'credit_limit_cents' => $payload['credit_limit_cents'],
                    'credit_days' => $payload['credit_days'],
                    'security_amount_cents' => $payload['security_amount_cents'],
                    'discount_limit_percent' => $payload['discount_limit_percent'],
                    'default_terms_id' => $payload['default_terms_id'],
                    'default_tax_code_id' => $payload['default_tax_code_id'],
                    'preferred_payment_method_id' => $payload['preferred_payment_method_id'],
                    'currency_code' => $payload['currency_code'],
                    'notes' => $payload['notes'],
                    'is_active' => $payload['is_active'],
                    'is_customer' => true,
                    'is_vendor' => false,
                    'is_employee' => false,
                ]);

                $createdIds[mb_strtolower($payload['display_name'])] = $contact->id;
            }

            if ($deferred !== [] && count($deferred) === count($pending)) {
                throw new \RuntimeException(__('These rows refer to each other as parents. Fix the parent column and try again.'));
            }

            if ($guard > count($toCreate) + 1) {
                throw new \RuntimeException(__('These rows refer to each other as parents. Fix the parent column and try again.'));
            }

            $pending = $deferred;
        }

        return count($createdIds);
    }

    /**
     * @param  array<string, ?string>  $cells
     * @param  array<string, int>  $termsByName
     * @param  array<string, int>  $taxByCode
     * @param  array<string, int>  $methodsByName
     * @param  list<array{row:int, message:string}>  $errors
     * @return array<string, mixed>|null
     */
    private function payloadFor(array $cells, int $rowNum, Company $company, array $termsByName, array $taxByCode, array $methodsByName, array &$errors): ?array
    {
        $before = count($errors);

        $limits = [
            'display_name' => 255,
            'account_no' => 100,
            'company_name' => 255,
            'first_name' => 255,
            'last_name' => 255,
            'job_title' => 255,
            'email' => 255,
            'phone' => 50,
            'mobile' => 50,
            'billing_line1' => 255,
            'billing_line2' => 255,
            'billing_street_name' => 255,
            'billing_additional_street' => 255,
            'billing_building_number' => 20,
            'billing_additional_number' => 20,
            'billing_district' => 255,
            'billing_city' => 255,
            'billing_region' => 255,
            'billing_postal_code' => 255,
            'shipping_line1' => 255,
            'shipping_line2' => 255,
            'shipping_city' => 255,
            'shipping_region' => 255,
            'shipping_postal_code' => 255,
            'tax_number' => 50,
            'ccr_number' => 50,
            'notes' => 10000,
        ];

        $text = [];
        foreach ($limits as $column => $max) {
            $value = $cells[$column] ?? null;
            if ($value !== null && mb_strlen($value) > $max) {
                $errors[] = ['row' => $rowNum, 'message' => __(':column is too long.', ['column' => $column])];
                $value = null;
            }
            $text[$column] = $value;
        }

        if ($text['email'] !== null && filter_var($text['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = ['row' => $rowNum, 'message' => __('Email is not valid.')];
        }

        $billingCountry = $this->country($cells['billing_country'] ?? null, $rowNum, 'billing_country', $errors, $company);
        $shippingCountry = $this->country($cells['shipping_country'] ?? null, $rowNum, 'shipping_country', $errors, $company);

        $creditLimit = $this->money($cells['credit_limit'] ?? null, $rowNum, __('Credit limit'), $errors);
        $security = $this->money($cells['security_amount'] ?? null, $rowNum, __('Security amount'), $errors);
        $creditDays = $this->creditDays($cells['credit_days'] ?? null, $rowNum, $errors);
        $discount = $this->percent($cells['discount_limit'] ?? null, $rowNum, $errors);
        $active = $this->active($cells['is_active'] ?? null, $rowNum, $errors);

        $termsId = $this->lookup($cells['terms'] ?? null, $termsByName, $rowNum, 'Payment terms ":name" were not found.', $errors);
        $taxId = $this->lookup($cells['tax_code'] ?? null, $taxByCode, $rowNum, 'Tax code ":code" was not found.', $errors, 'code');
        $methodId = $this->lookup($cells['payment_method'] ?? null, $methodsByName, $rowNum, 'Payment method ":name" was not found.', $errors);

        $currency = $this->blank($cells['currency_code'] ?? null);
        if ($currency !== null) {
            $currency = strtoupper($currency);
            if (! array_key_exists($currency, Currency::selectable())) {
                $errors[] = ['row' => $rowNum, 'message' => __('Currency :code is not available.', ['code' => $currency])];
                $currency = null;
            } elseif ($company->isHomeCurrency($currency)) {
                $currency = null;
            }
        }

        $accountCode = $this->blank($cells['gl_account_code'] ?? null);
        if ($accountCode !== null && mb_strlen($accountCode) > 50) {
            $errors[] = ['row' => $rowNum, 'message' => __(':column is too long.', ['column' => 'account_code'])];
            $accountCode = null;
        }

        $groupVat = $this->blank($cells['group_vat_number'] ?? null);
        $notes = $text['notes'];
        if ($groupVat !== null) {
            $notes = trim(($notes ?? '')."\n".'Group VAT: '.$groupVat);
        }
        $text['notes'] = $notes !== '' ? $notes : null;

        if (count($errors) > $before) {
            return null;
        }

        return [
            ...$text,
            'billing_country' => $billingCountry,
            'shipping_country' => $shippingCountry,
            'credit_limit_cents' => $creditLimit,
            'credit_days' => $creditDays,
            'security_amount_cents' => $security,
            'discount_limit_percent' => $discount,
            'default_terms_id' => $termsId,
            'default_tax_code_id' => $taxId,
            'preferred_payment_method_id' => $methodId,
            'currency_code' => $currency,
            'account_code' => $accountCode,
            'is_active' => $active,
            '_parent_key' => ($parent = $this->blank($cells['parent_display_name'] ?? null)) !== null ? mb_strtolower($parent) : null,
            '_parent_label' => $parent,
        ];
    }

    /**
     * @param  array<string, int>  $index
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function lookup(?string $value, array $index, int $rowNum, string $message, array &$errors, string $placeholder = 'name'): ?int
    {
        $value = $this->blank($value);

        if ($value === null) {
            return null;
        }

        $id = $index[mb_strtolower($value)] ?? null;

        if ($id === null) {
            $errors[] = ['row' => $rowNum, 'message' => __($message, [$placeholder => $value])];
        }

        return $id;
    }

    /**
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function country(?string $value, int $rowNum, string $column, array &$errors, ?Company $company = null): ?string
    {
        $value = $this->blank($value);

        if ($value === null) {
            return null;
        }

        $key = mb_strtolower($value);
        $mapped = [
            'sa' => 'SA', 'sau' => 'SA', 'saudi arabia' => 'SA', 'ksa' => 'SA', 'السعودية' => 'SA', 'المملكة العربية السعودية' => 'SA',
            '682' => 'SA',
            // Numeric id used by the CustomersBulkUpload workbook for Saudi Arabia.
            '174' => 'SA',
            'ca' => 'CA', 'can' => 'CA', 'canada' => 'CA', 'كندا' => 'CA', '124' => 'CA',
            'us' => 'US', 'usa' => 'US', 'united states' => 'US', 'امريكا' => 'US', 'أمريكا' => 'US', '840' => 'US',
            'gb' => 'GB', 'uk' => 'GB', 'united kingdom' => 'GB', '826' => 'GB',
            'ae' => 'AE', 'uae' => 'AE', 'are' => 'AE', 'الامارات' => 'AE', 'الإمارات' => 'AE', '784' => 'AE',
            'eg' => 'EG', 'egypt' => 'EG', 'مصر' => 'EG', '818' => 'EG',
        ][$key] ?? null;

        if ($mapped !== null) {
            return $mapped;
        }

        if (preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
            return strtoupper($value);
        }

        if ($company !== null && ctype_digit($value)) {
            return $company->jurisdiction->value;
        }

        $errors[] = ['row' => $rowNum, 'message' => __(':column must be a 2-letter country code.', ['column' => $column])];

        return null;
    }

    /**
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function money(?string $value, int $rowNum, string $label, array &$errors): ?int
    {
        $value = $this->blank($value);

        if ($value === null) {
            return null;
        }

        $normalized = str_replace([',', ' '], '', $this->westernDigits($value));

        if (is_numeric($normalized)) {
            $normalized = number_format(round((float) $normalized, 2), 2, '.', '');
        }

        $parsed = Money::tryFromString($normalized);

        if ($parsed === null) {
            $errors[] = ['row' => $rowNum, 'message' => __(':label is not a valid amount.', ['label' => $label])];

            return null;
        }

        return $parsed->cents;
    }

    /**
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function creditDays(?string $value, int $rowNum, array &$errors): ?int
    {
        $value = $this->blank($value);

        if ($value === null) {
            return null;
        }

        $value = $this->westernDigits($value);

        if (preg_match('/^\d+$/', $value) !== 1 || (int) $value > 3650) {
            $errors[] = ['row' => $rowNum, 'message' => __('Credit days must be a whole number from 0 to 3650.')];

            return null;
        }

        return (int) $value;
    }

    /**
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function percent(?string $value, int $rowNum, array &$errors): ?string
    {
        $value = $this->blank($value);

        if ($value === null) {
            return null;
        }

        $value = str_replace(['%', '٪'], '', $this->westernDigits($value));
        $value = trim($value);

        if (str_contains($value, ',') && ! str_contains($value, '.')) {
            $value = str_replace(',', '.', $value);
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            $errors[] = ['row' => $rowNum, 'message' => __('Discount limit must be a percent from 0 to 100.')];

            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @param  list<array{row:int, message:string}>  $errors
     */
    private function active(?string $value, int $rowNum, array &$errors): bool
    {
        $value = $this->blank($value);

        if ($value === null) {
            return true;
        }

        $key = mb_strtolower($value);

        if (in_array($key, ['yes', 'y', 'true', '1', 'active', 'نعم', 'نشط'], true)) {
            return true;
        }

        if (in_array($key, ['no', 'n', 'false', '0', 'inactive', 'لا', 'غير نشط'], true)) {
            return false;
        }

        $errors[] = ['row' => $rowNum, 'message' => __('Active must be yes or no.')];

        return true;
    }

    /**
     * @param  array<string, ?string>  $cells
     */
    private function rowHasContent(array $cells): bool
    {
        foreach ($cells as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{row: int, cells: array<string, ?string>}>
     */
    private function readTable(string $path): array
    {
        $rows = $this->isXlsx($path) ? $this->readXlsx($path) : $this->readCsv($path);

        $header = null;
        $headerRow = 0;

        foreach ($rows as $index => $cells) {
            $map = $this->headerMap($cells);

            if ($map !== null) {
                $header = $map;
                $headerRow = $index;

                break;
            }

            if ($index > 25) {
                break;
            }
        }

        if ($header === null) {
            throw new \RuntimeException(__('Could not find a header row. Download the template and keep the column names.'));
        }

        $records = [];

        foreach ($rows as $index => $cells) {
            if ($index <= $headerRow) {
                continue;
            }

            $assoc = array_fill_keys($this->templateHeaders(), null);

            foreach ($header as $column => $position) {
                $assoc[$column] = $this->blank($cells[$position] ?? null);
            }

            if (! $this->rowHasContent($assoc)) {
                continue;
            }

            $records[] = ['row' => $index + 1, 'cells' => $assoc];
        }

        return $records;
    }

    /**
     * @param  list<string>  $cells
     * @return array<string, int>|null
     */
    private function headerMap(array $cells): ?array
    {
        $map = [];

        foreach ($cells as $position => $cell) {
            $canonical = $this->canonicalHeader($cell);

            if ($canonical === null || isset($map[$canonical])) {
                continue;
            }

            $map[$canonical] = $position;
        }

        return isset($map['display_name']) ? $map : null;
    }

    private function canonicalHeader(string $header): ?string
    {
        $header = mb_strtolower(trim($this->toUtf8($header)));
        $header = preg_replace('/\s+/u', ' ', $header) ?? $header;

        if (in_array($header, $this->templateHeaders(), true)) {
            return $header;
        }

        return self::ALIASES[$header] ?? null;
    }

    private function isXlsx(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException(__('Could not read this file. Upload an .xlsx workbook or a .csv file.'));
        }

        $magic = fread($handle, 4) ?: '';
        fclose($handle);

        return str_starts_with($magic, "PK\x03\x04");
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsx(string $path): array
    {
        $reader = new Reader;

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw new \RuntimeException(__('Could not read this file. Upload an .xlsx workbook or a .csv file.'));
        }

        $rows = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map($this->cellString(...), $row->toArray());
                }

                break;
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(string $path): array
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException(__('Could not read this file. Upload an .xlsx workbook or a .csv file.'));
        }

        $first = fgets($handle);

        if ($first === false) {
            fclose($handle);

            throw new \RuntimeException(__('Could not find a header row. Download the template and keep the column names.'));
        }

        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        rewind($handle);

        $rows = [];

        while (($cells = fgetcsv($handle, separator: $delimiter, escape: '')) !== false) {
            if ($cells === [null]) {
                continue;
            }

            $rows[] = array_map(fn ($cell) => $this->cellString($cell), $cells);
        }

        fclose($handle);

        return $rows;
    }

    private function cellString(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (abs($value - round($value)) < 0.0000001) {
                return (string) (int) round($value);
            }

            return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        }

        return trim($this->toUtf8((string) ($value ?? '')));
    }

    private function blank(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($this->westernDigits($value));

        return $value === '' ? null : $value;
    }

    private function westernDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    private function toUtf8(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }

        if (str_starts_with($value, "\u{FEFF}")) {
            $value = substr($value, 3);
        }

        return mb_scrub($value, 'UTF-8');
    }
}
