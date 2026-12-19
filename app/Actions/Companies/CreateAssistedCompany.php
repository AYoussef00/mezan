<?php

namespace App\Actions\Companies;

use App\Enums\ContributionMethod;
use App\Enums\Industry;
use App\Enums\LegalStructure;
use App\Enums\OrganizationType;
use App\Models\Account;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Models\User;
use App\Support\Assistant\OrganizationSetup;
use App\Support\Assistant\SetupCertificates;
use App\Support\Defaults\ChartTemplateBuilder;
use App\Support\Tax\ProvincialSalesTax;
use Illuminate\Support\Arr;

final class CreateAssistedCompany
{
    public function __construct(
        private CreateCompany $createCompany,
        private ChartTemplateBuilder $charts,
        private SetupCertificates $certificates,
    ) {}

    /** Called inside the locked draft transaction, only after explicit confirmation. */
    public function handle(User $user, OrganizationSetup $setup): Company
    {
        $data = $setup->validated();
        $country = $setup->country();
        $region = $data['address_region'];
        $industry = Industry::from($data['industry'] ?? Industry::General->value);
        $type = OrganizationType::from($data['organization_type'] ?? OrganizationType::Other->value);
        $features = $industry->recommendedFeatures();
        $tax = match ($data['charges_tax'] ?? null) {
            'yes' => true,
            'no' => false,
            default => null,
        };
        $preview = $this->charts->build(
            jurisdiction: $country,
            industry: $industry,
            orgType: $type,
            features: [
                ...$features,
                'sales_tax' => $tax ?? true,
                'pst' => $tax !== false && $country->value === 'CA' && ProvincialSalesTax::forRegion($region) !== null,
            ],
            region: $region,
        );
        $codes = array_column(array_filter($preview, fn ($row) => $row['locked'] || $row['default_selected']), 'code');
        $attributes = Arr::only($data, [
            'legal_name', 'english_name', 'company_registration_number', 'tax_number', 'organization_type',
            'charity_registration_number', 'phone', 'email', 'website', 'address_line1', 'address_city',
            'address_postal_code', 'fiscal_year_start_month',
        ]);
        foreach ($features as $key => $enabled) {
            $attributes['features_'.$key] = $enabled;
        }
        if ($type->isNonProfit()) {
            $attributes['legal_structure'] = LegalStructure::fromOrganizationType($type)?->value;
            $attributes['contribution_method'] = $data['contribution_method'] ?? ContributionMethod::default()->value;
        }
        $company = $this->createCompany->handle(
            user: $user,
            name: $data['name'],
            country: $country,
            regionCode: $region,
            currencyCode: $data['currency_code'] ?? null,
            timezone: $data['timezone'] ?? null,
            attributes: [
                ...$attributes,
                'industry' => $industry->value,
                'setup_completed_at' => now(),
                'settings' => ['setup' => [
                    'start_date' => $data['start_date'] ?? null,
                    'charges_tax' => $tax,
                ]],
            ],
            pendingChartAccounts: ChartTemplateBuilder::toSeedRows($preview, $codes),
            discardAssistantFiles: false,
        );

        $this->certificates->attachToCompany(
            $company,
            $user,
            is_array($setup->state['files'] ?? null) ? $setup->state['files'] : [],
        );

        if (isset($data['tax_number'])) {
            $payable = Account::withoutGlobalScopes()->where('company_id', $company->id)
                ->where('code', '2200')->value('id');
            if ($payable) {
                TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)
                    ->where('payable_account_id', $payable)->first()
                    ?->update(['registration_number' => $data['tax_number']]);
            }
        }

        return $company;
    }
}
