<?php

namespace App\Support\Navigation;

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\Section;
use App\Hr\Support\HrPayrollJurisdiction;
use App\Models\Company;
use App\Models\User;
use App\Services\Pos\PosAccess;
use Illuminate\Support\Facades\Route;

/**
 * The directory of sidebar navigation groups and their links. A single source
 * of truth so the rendered sidebar ({@see resources/views/layouts/app/sidebar.blade.php})
 * and the per-user "Sidebar" settings page never drift.
 *
 * Visibility mirrors the gating that previously lived inline in the sidebar:
 * a group is included only when the user can access its {@see Section}, and
 * individual links are gated by company feature flags, registered-route checks,
 * and jurisdiction. The Dashboard (always-visible home) and the Reports
 * favorites list (its own Livewire island) are intentionally excluded.
 *
 * Each item carries a stable string key (e.g. "banking.import_statement") used
 * to persist a user's hide/show preference. These keys are persisted, so they
 * must remain stable. Group keys reuse the existing `data-sidebar-group` tokens
 * (e.g. "customers", "vendors") so saved expand/collapse cookies keep working.
 *
 * @phpstan-type NavItem array{key: string, label: string, icon: string, href: string, current: list<string>, section?: bool}
 * @phpstan-type NavGroup array{key: string, label: string, icon: string, items: list<NavItem>}
 */
class SidebarNavCatalog
{
    /**
     * The ordered, gated navigation groups visible to the given user, with
     * every link's URL pre-resolved. Groups with no visible links are dropped.
     *
     * @return list<NavGroup>
     */
    public static function forUser(Company $company, User $user): array
    {
        $jurisdiction = $company->jurisdiction ?? Country::Canada;

        $featuresEmployees = (bool) ($company->features_employees ?? true);
        $featuresHr = $company->usesHr();
        $featuresInventory = (bool) ($company->features_inventory ?? true);
        $featuresFixedAssets = (bool) ($company->features_fixed_assets ?? true);
        $featuresEstimates = (bool) ($company->features_estimates ?? true);
        $featuresSalesOrders = (bool) ($company->features_sales_orders ?? true);
        $featuresPurchaseOrders = (bool) ($company->features_purchase_orders ?? true);
        $featuresRecurringInvoices = (bool) ($company->features_recurring_invoices ?? true);
        $featuresRecurringBills = (bool) ($company->features_recurring_bills ?? true);
        $featuresBudgets = (bool) ($company->features_budgets ?? true);
        $featuresFundraising = (bool) ($company->features_fundraising ?? false);
        $featuresMembership = (bool) ($company->features_membership ?? false);
        $featuresPos = $company->posEnabled();
        $isNonProfit = (bool) $company->organization_type?->isNonProfit();

        // A section shows only when the user may access it AND it is enabled
        // platform-wide (the site admin's global kill switch). Folding the
        // global check in here gates every group below in one place.
        // Company::sectionEnabled() layers in per-company admin overrides
        // (currently Payroll only) on top of the global kill switch.
        $can = fn (Section $section): bool => $company->sectionEnabled($section)
            && $user->canAccessSection($company, $section);

        $showFundraising = $featuresFundraising && $can(Section::Fundraising)
            && ($company->isRegisteredCharity()
                || Route::has('donations.index')
                || Route::has('grants.index'));

        $groups = [];

        if ($can(Section::Banking)) {
            $groups[] = self::group('banking', __('Banking'), 'building-library', [
                self::item('banking.bank_register', __('Bank register'), 'building-library', 'banking.register', ['banking.register']),
                self::item('banking.cheques', $jurisdiction->cheque('plural'), 'check', 'cheques.index', ['cheques.*']),
                self::item('banking.deposits', __('Deposits'), 'banknotes', 'deposits.index', ['deposits.*']),
                self::item('banking.transfers', __('Transfers'), 'arrows-right-left', 'transfers.index', ['transfers.*']),
            ]);
        }

        if ($showFundraising) {
            $items = [];
            if (Route::has('donations.index')) {
                $items[] = self::item('fundraising.donations', __('Donations'), 'gift', 'donations.index', ['donations.*']);
            }
            if (Route::has('grants.index')) {
                $items[] = self::item('fundraising.grants', __('Grants'), 'banknotes', 'grants.index', ['grants.*']);
            }
            if ($company->isRegisteredCharity()) {
                $items[] = self::item('fundraising.donation_receipts', __('Donation receipts'), 'document-check', 'donation-receipts.index', ['donation-receipts.*']);
            }
            $groups[] = self::group('fundraising', __('Fundraising'), 'gift', $items);
        }

        if ($can(Section::Customers)) {
            $items = [self::item('sales.customers', __('Customers'), 'users', 'customers.index', ['customers.*'])];
            if ($featuresMembership) {
                $items[] = self::item('sales.members', __('Members'), 'identification', 'members.index', ['members.*']);
            }
            if ($featuresEstimates) {
                $items[] = self::item('sales.estimates', __('Estimates'), 'clipboard-document-list', 'estimates.index', ['estimates.*']);
            }
            if ($featuresSalesOrders) {
                $items[] = self::item('sales.sales_orders', __('Sales orders'), 'clipboard-document-check', 'sales-orders.index', ['sales-orders.*']);
            }
            $items[] = self::item('sales.invoices', __('Invoices'), 'document-text', 'invoices.index', ['invoices.*']);
            $items[] = self::item('sales.invoice_templates', __('Invoice templates'), 'document-duplicate', 'invoice-templates.index', ['invoice-templates.*']);
            $items[] = self::item('sales.sales_receipts', __('Sales receipts'), 'currency-dollar', 'sales-receipts.index', ['sales-receipts.*']);
            if ($featuresPos) {
                // The cashier app is its own document (service worker, no Livewire), so no wire:navigate.
                $items[] = ['standalone' => true] + self::item('sales.pos_terminal', __('pos.nav.terminal'), 'calculator', 'pos.terminal', ['pos.terminal']);
                if (PosAccess::manages($user, $company)) {
                    $items[] = self::item('sales.pos_registers', __('pos.nav.registers'), 'computer-desktop', 'pos.registers.index', ['pos.registers.*']);
                    $items[] = self::item('sales.pos_sessions', __('pos.nav.sessions'), 'clock', 'pos.sessions.index', ['pos.sessions.*']);
                }
            }
            $items[] = self::item('sales.credit_memos', __('Credit memos'), 'receipt-refund', 'credit-memos.index', ['credit-memos.*']);
            if ($featuresRecurringInvoices) {
                $items[] = self::item('sales.recurring_invoices', __('Recurring'), 'arrow-path', 'recurring.index', ['recurring.*'], ['type' => 'invoice']);
            }
            $items[] = self::item('sales.receipts', __('Receipts'), 'banknotes', 'receipts.index', ['receipts.*']);
            // Non-profits frame incoming money as "Revenues" rather than "Sales".
            // The group key stays "customers" so saved expand/collapse state holds.
            $groups[] = self::group('customers', $isNonProfit ? __('Revenues') : __('Sales'), 'shopping-bag', $items);
        }

        if ($can(Section::Vendors)) {
            $items = [self::item('purchases.vendors', __('Vendors'), 'building-storefront', 'vendors.index', ['vendors.*'])];
            if ($featuresPurchaseOrders) {
                $items[] = self::item('purchases.purchase_orders', __('Purchase orders'), 'clipboard-document-check', 'purchase-orders.index', ['purchase-orders.*']);
            }
            $items[] = self::item('purchases.bills', __('Bills'), 'document-text', 'bills.index', ['bills.*']);
            $items[] = self::item('purchases.vendor_credits', __('Vendor credits'), 'receipt-refund', 'vendor-credits.index', ['vendor-credits.*']);
            $items[] = self::item('purchases.bill_payments', __('Bill payments'), 'credit-card', 'bill-payments.index', ['bill-payments.*']);
            $items[] = self::item('purchases.expenses', __('Expenses'), 'banknotes', 'expenses.index', ['expenses.*']);
            if ($featuresRecurringBills) {
                $items[] = self::item('purchases.recurring_bills', __('Recurring'), 'arrow-path', 'recurring.index', ['recurring.*'], ['type' => 'bill']);
            }
            $groups[] = self::group('vendors', __('Purchases'), 'clipboard-document-list', $items);
        }

        if ($featuresInventory && $can(Section::Inventory)) {
            $groups[] = self::group('inventory', __('Inventory'), 'archive-box', [
                self::item('inventory.stock_on_hand', __('Stock on hand'), 'archive-box', 'inventory.index', ['inventory.index']),
                self::item('inventory.warehouses', __('warehouses.title'), 'building-storefront', 'inventory.warehouses.index', ['inventory.warehouses.*']),
                self::item('inventory.transfers', __('stock_transfers.title'), 'arrows-right-left', 'inventory.transfers.index', ['inventory.transfers.*']),
                self::item('inventory.counts', __('stock_counts.title'), 'clipboard-document-check', 'inventory.counts.index', ['inventory.counts.*']),
                self::item('inventory.barcodes', __('inventory_barcodes.title'), 'qr-code', 'inventory.barcodes.index', ['inventory.barcodes.*']),
                self::item('inventory.adjustments', __('Adjustments'), 'adjustments-horizontal', 'inventory.adjustments.index', ['inventory.adjustments.*']),
            ]);
        }

        if ($featuresEmployees && $can(Section::Employees)) {
            $groups[] = self::group('employees', __('Employees'), 'user-group', [
                self::item('employees.employees', __('Employees'), 'identification', 'employees.index', ['employees.*']),
                self::item('employees.reimbursements', __('Reimbursements'), 'receipt-percent', 'reimbursements.index', ['reimbursements.*']),
            ]);
        }

        if ($featuresHr && $can(Section::Hr)) {
            // Standalone HR module. Canadian payroll is gone; SA (then EG) payroll
            // lives under this group when HrPayrollJurisdiction allows it.
            $hrItems = [
                self::item('hr.overview', __('Overview'), 'home', 'hr.index', ['hr.index']),
                self::section('hr.org_header', __('Organization')),
                self::item('hr.employees', __('Employee profiles'), 'identification', 'hr.employees.index', ['hr.employees.index', 'hr.employees.show']),
                self::item('hr.departments', __('Departments & positions'), 'building-office', 'hr.departments.index', ['hr.departments.*']),
                self::item('hr.contracts', __('Contracts'), 'document-text', 'hr.contracts.index', ['hr.contracts.*']),
                self::section('hr.time_header', __('Time & leave')),
                self::item('hr.leave_policies', __('Leave policies'), 'calendar-days', 'hr.leave.policies', ['hr.leave.policies']),
                self::item('hr.leave_requests', __('Leave requests'), 'clipboard-document-check', 'hr.leave.requests', ['hr.leave.requests']),
                self::item('hr.attendance', __('Attendance'), 'clock', 'hr.attendance.index', ['hr.attendance.*']),
            ];

            if (HrPayrollJurisdiction::supports($company)) {
                $hrItems[] = self::section('hr.payroll_header', HrPayrollJurisdiction::label($company));
                $hrItems[] = self::item('hr.payroll', __('Payroll runs'), 'banknotes', 'hr.payroll.index', ['hr.payroll.*', 'hr.payslips.*']);
            }

            $hrItems[] = self::section('hr.custody_header', __('Custody'));
            $hrItems[] = self::item('hr.custody_items', __('Custody items'), 'cube', 'hr.custody.items', ['hr.custody.items']);
            $hrItems[] = self::item('hr.custody_assignments', __('Assignments'), 'arrow-path-rounded-square', 'hr.custody.assignments', ['hr.custody.assignments']);

            $groups[] = self::group('hr', __('Human Resources'), 'user-circle', $hrItems);
        }

        if ($can(Section::Accounting)) {
            $items = [
                self::item('accounting.chart_of_accounts', __('Chart of Accounts'), 'book-open-text', 'accounts.index', ['accounts.index', 'accounts.template']),
                self::item('accounting.cost_centers', __('Cost centers'), 'squares-2x2', 'accounts.cost-centers', ['accounts.cost-centers']),
                self::item('accounting.journal', __('Journal'), 'document-text', 'journal.index', ['journal.*']),
                self::item('accounting.journal_templates', __('Journal templates'), 'document-duplicate', 'journal-entry-templates.index', ['journal-entry-templates.*']),
                self::item('accounting.recurring_entries', __('Recurring entries'), 'arrow-path', 'recurring-journal.index', ['recurring-journal.*']),
            ];
            if ($featuresFixedAssets) {
                $items[] = self::item('accounting.fixed_assets', __('Fixed assets'), 'cube', 'assets.index', ['assets.*']);
            }
            // Owner-only, matching the route's :owner middleware — showing it to
            // anyone else would link straight to a 403.
            if ($user->ownsCompany($company)) {
                $items[] = self::item('accounting.opening_balances', __('Opening balances'), 'scale', 'opening-balances.index', ['opening-balances.*']);
            }
            if (in_array($user->companyRole($company), [CompanyRole::Owner, CompanyRole::Admin], true)) {
                $items[] = self::item('accounting.fiscal_year_close', __('Close fiscal year'), 'lock-closed', 'fiscal-year-close.index', ['fiscal-year-close.*']);
            }
            $groups[] = self::group('accounting', __('Accounting'), 'book-open', $items);
        }

        if ($can(Section::Reports)) {
            $items = [self::item('reports.all_reports', __('All Reports'), 'chart-bar', 'reports.index', ['reports.*', 'tax-returns.*'])];
            if ($featuresBudgets) {
                $items[] = self::item('reports.budgets', __('Budgets'), 'calculator', 'budgets.index', ['budgets.*']);
            }
            $groups[] = self::group('reports', __('Reports'), 'chart-bar-square', $items);
        }

        if ($can(Section::Documents)) {
            $groups[] = self::group('documents', __('Documents'), 'folder', [
                self::item('documents.repository', __('Repository'), 'folder', 'documents.index', ['documents.index', 'documents.show']),
                self::item('documents.attachment_index', __('Attachment index'), 'paper-clip', 'documents.attached-index', ['documents.attached-index']),
            ]);
        }

        if ($can(Section::Inbox)) {
            $groups[] = self::group('inbox', __('Inbox'), 'inbox', [
                self::item('inbox.review_queue', __('Review queue'), 'inbox-arrow-down', 'inbox.index', ['inbox.*']),
            ]);
        }

        return array_values(array_filter($groups, fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * A flat key => label map of every group and item key available to the
     * user. Used to validate and bound the keys a user may persist.
     *
     * @return array<string, string>
     */
    public static function flattenKeys(Company $company, User $user): array
    {
        $keys = [];

        foreach (self::forUser($company, $user) as $group) {
            $keys[$group['key']] = $group['label'];

            foreach ($group['items'] as $item) {
                if (! ($item['section'] ?? false)) {
                    $keys[$item['key']] = $item['label'];
                }
            }
        }

        return $keys;
    }

    /**
     * @param  list<NavItem>  $items
     * @return NavGroup
     */
    protected static function group(string $key, string $label, string $icon, array $items): array
    {
        return ['key' => $key, 'label' => $label, 'icon' => $icon, 'items' => $items];
    }

    /**
     * @param  list<string>  $current  Route patterns matched for the active state.
     * @param  array<string, mixed>  $params  Route parameters for the href.
     * @return NavItem
     */
    protected static function item(string $key, string $label, string $icon, string $route, array $current, array $params = []): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'href' => route($route, $params),
            'current' => $current,
        ];
    }

    /**
     * A non-link section divider rendered as a label within a nav group.
     * Section items are excluded from user-hideable keys.
     *
     * @return NavItem
     */
    protected static function section(string $key, string $label): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'icon' => '',
            'href' => '',
            'current' => [],
            'section' => true,
        ];
    }
}
