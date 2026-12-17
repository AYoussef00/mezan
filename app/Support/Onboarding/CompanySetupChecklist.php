<?php

namespace App\Support\Onboarding;

use App\Enums\JurisdictionCapability;
use App\Enums\OrganizationType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Services\Zatca\ZatcaCompanySettings;

/**
 * Scores how complete an organization's setup is for the company settings
 * page: a percentage ring plus a clickable list of what is still missing.
 *
 * Profile fields can be overridden with in-form values so the ring updates
 * before the user hits Save. Counted items that live on other pages (items,
 * customers, team, ZATCA) always read from the database.
 *
 * @phpstan-type SetupItem array{
 *     key: string,
 *     label: string,
 *     description: string,
 *     done: bool,
 *     route: ?string,
 *     route_label: ?string,
 *     anchor: ?string
 * }
 * @phpstan-type SetupSnapshot array{
 *     percent: int,
 *     completed: int,
 *     total: int,
 *     items: list<SetupItem>,
 *     missing: list<SetupItem>
 * }
 */
class CompanySetupChecklist
{
    /**
     * Optional overrides for fields currently being edited on the company form.
     *
     * @param  array{
     *     legal_name?: string|null,
     *     address_line1?: string|null,
     *     address_city?: string|null,
     *     phone?: string|null,
     *     email?: string|null,
     *     tax_number?: string|null,
     *     company_registration_number?: string|null,
     *     organization_type?: string|null,
     *     logo_path?: string|null,
     *     document_logo_path?: string|null,
     *     tax_certificate_path?: string|null,
     * }  $overrides
     */
    public function __construct(
        private readonly Company $company,
        private readonly array $overrides = [],
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function for(Company $company, array $overrides = []): self
    {
        return new self($company, $overrides);
    }

    /**
     * @return SetupSnapshot
     */
    public function snapshot(): array
    {
        $items = $this->items();
        $total = count($items);
        $completed = count(array_filter($items, static fn (array $item): bool => $item['done']));
        $percent = $total === 0 ? 100 : (int) round(($completed / $total) * 100);

        return [
            'percent' => $percent,
            'completed' => $completed,
            'total' => $total,
            'items' => $items,
            'missing' => array_values(array_filter($items, static fn (array $item): bool => ! $item['done'])),
        ];
    }

    /**
     * @return list<SetupItem>
     */
    public function items(): array
    {
        $items = [
            $this->item(
                key: 'legal_name',
                label: __('Legal name'),
                description: __('Registered legal name printed on documents and receipts.'),
                done: filled($this->value('legal_name')),
                anchor: 'company-legal-name-input',
            ),
            $this->item(
                key: 'address',
                label: __('Business address'),
                description: __('Street address and city so documents show where you operate.'),
                done: filled($this->value('address_line1')) && filled($this->value('address_city')),
                anchor: 'company-address-input',
            ),
            $this->item(
                key: 'phone',
                label: __('Telephone number'),
                description: __('A contact number for customers and printed documents.'),
                done: filled($this->value('phone')),
                anchor: 'company-phone-input',
            ),
            $this->item(
                key: 'email',
                label: __('Email address'),
                description: __('Shown on printed documents when the email field is enabled.'),
                done: filled($this->value('email')),
                anchor: 'company-email-input',
            ),
            $this->item(
                key: 'tax_number',
                label: $this->company->jurisdiction->taxNumberLabel(),
                description: __('Required for tax reporting and for printing on invoices.'),
                done: filled($this->value('tax_number')),
                anchor: 'company-tax-number-input',
            ),
        ];

        if ($this->company->jurisdiction->companyRegistrationNumberLabel() !== null) {
            $items[] = $this->item(
                key: 'company_registration_number',
                label: $this->company->jurisdiction->companyRegistrationNumberLabel(),
                description: __('Printed on invoices when set.'),
                done: filled($this->value('company_registration_number')),
                anchor: 'company-registration-number-input',
            );
        }

        $items[] = $this->item(
            key: 'organization_type',
            label: __('Organization type'),
            description: __('Locks in how the organization is classified for reporting.'),
            done: filled($this->value('organization_type'))
                || $this->company->organization_type instanceof OrganizationType,
            anchor: 'company-organization-type-select',
        );

        $items[] = $this->item(
            key: 'logo',
            label: __('Document logo'),
            description: __('Logo used on invoices and other printed documents.'),
            done: filled($this->value('document_logo_path')) || filled($this->value('logo_path')),
            anchor: 'company-document-logo-input',
        );

        if ($this->company->supports(JurisdictionCapability::ZatcaEInvoicing)) {
            $zatca = ZatcaCompanySettings::for($this->company);
            $items[] = $this->item(
                key: 'zatca',
                label: __('ZATCA e-invoicing'),
                description: __('Connect Fatoora credentials so e-invoices can be reported.'),
                done: $zatca->enabled() && ($zatca->isReadyForLocalQr() || $zatca->hasComplianceCredentials() || $zatca->hasProductionCredentials()),
                route: 'settings.zatca',
                routeLabel: __('Open ZATCA settings'),
            );
        }

        $items[] = $this->item(
            key: 'items',
            label: __('Items'),
            description: __('Add at least one product or service for invoices and bills.'),
            done: Item::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->exists(),
            route: 'lists.items',
            routeLabel: __('Open items'),
        );

        $items[] = $this->item(
            key: 'customers',
            label: __('Customers'),
            description: __('Add at least one customer to start invoicing.'),
            done: Contact::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('is_customer', true)
                ->exists(),
            route: 'customers.index',
            routeLabel: __('Open customers'),
        );

        $items[] = $this->item(
            key: 'team',
            label: __('Team members'),
            description: __('Invite a colleague so work is not locked to one login.'),
            done: $this->company->members()->count() > 1
                || $this->company->invitations()->exists(),
            anchor: 'invite-member-button',
        );

        return $items;
    }

    /**
     * @return SetupItem
     */
    private function item(
        string $key,
        string $label,
        string $description,
        bool $done,
        ?string $route = null,
        ?string $routeLabel = null,
        ?string $anchor = null,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'description' => $description,
            'done' => $done,
            'route' => $route,
            'route_label' => $routeLabel,
            'anchor' => $anchor,
        ];
    }

    private function value(string $key): mixed
    {
        if (array_key_exists($key, $this->overrides)) {
            return $this->overrides[$key];
        }

        return $this->company->getAttribute($key);
    }
}
