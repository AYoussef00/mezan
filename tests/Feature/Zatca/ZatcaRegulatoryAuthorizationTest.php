<?php

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\ZatcaRegulatoryPermission;
use App\Enums\ZatcaRegulatoryRecordStatus;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Models\ZatcaRegulatoryPhaseRecord;
use App\Services\Zatca\ZatcaRegulatoryAccess;
use App\Services\Zatca\ZatcaRegulatoryPhaseWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Owners manage the regulatory phase; Admins only with a grant; Accountants
| read it on a dedicated page without Settings access and see evidence only
| with a grant. Platform roles confer nothing, and tenants never cross.
*/

function authzMember(Company $company, CompanyRole $role, array $grants = []): User
{
    $user = User::factory()->create();
    $company->members()->attach($user, ['role' => $role->value]);

    if ($grants !== []) {
        authzMembership($company, $user)->forceFill(['zatca_permissions' => $grants])->save();
    }

    return $user;
}

function authzMembership(Company $company, User $user): Membership
{
    return Membership::query()->where('company_id', $company->id)->where('user_id', $user->id)->firstOrFail();
}

function authzPdf(string $marker = 'notice'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($marker.'.pdf', "%PDF-1.4\n% {$marker}\n%%EOF\n");
}

function authzPhase2(): array
{
    return [
        'regulatory_phase' => 'phase_2',
        'phase_2_enforcement_date' => '2025-06-01',
        'phase_verification_source' => 'official_zatca_notification',
    ];
}

function authzRecord(Company $company, User $owner): ZatcaRegulatoryPhaseRecord
{
    $workflow = app(ZatcaRegulatoryPhaseWorkflow::class);

    return $workflow->verify($workflow->submit($company, $owner, authzPhase2(), [authzPdf()]), $owner);
}

beforeEach(function () {
    Storage::fake('local');
    $this->company = chainTestCompany();
    $this->owner = authzMember($this->company, CompanyRole::Owner);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('grants each role exactly its regulatory permissions', function (CompanyRole $role, array $grants, array $expected) {
    $user = authzMember($this->company, $role, $grants);

    $actual = collect(ZatcaRegulatoryPermission::cases())
        ->filter(fn (ZatcaRegulatoryPermission $p) => ZatcaRegulatoryAccess::can($user, $this->company, $p))
        ->map->value->values()->all();

    expect($actual)->toBe($expected);
})->with([
    'owner' => [CompanyRole::Owner, [], ['view', 'evidence', 'manage']],
    'admin' => [CompanyRole::Admin, [], ['view', 'evidence']],
    'admin with manage grant' => [CompanyRole::Admin, ['manage'], ['view', 'evidence', 'manage']],
    'accountant' => [CompanyRole::Accountant, [], ['view']],
    'accountant with evidence grant' => [CompanyRole::Accountant, ['evidence'], ['view', 'evidence']],
    'accountant cannot hold manage' => [CompanyRole::Accountant, ['manage'], ['view']],
    'custom' => [CompanyRole::Custom, [], []],
    'custom with view grant' => [CompanyRole::Custom, ['view'], ['view']],
    'custom cannot hold evidence or manage' => [CompanyRole::Custom, ['evidence', 'manage'], []],
]);

it('gives platform roles no authority over a company they do not belong to', function () {
    $siteAdmin = User::factory()->siteAdmin()->create();
    $platformOwner = User::factory()->create(['platform_owner' => true]);

    foreach ([$siteAdmin, $platformOwner] as $user) {
        foreach (ZatcaRegulatoryPermission::cases() as $permission) {
            expect(ZatcaRegulatoryAccess::can($user, $this->company, $permission))->toBeFalse();
        }
    }

    $this->actingAs($siteAdmin)->get(route('zatca.regulatory', $this->company))->assertForbidden();
});

it('refuses submissions and verifications without the manage permission', function (CompanyRole $role, array $grants) {
    $user = authzMember($this->company, $role, $grants);
    $workflow = app(ZatcaRegulatoryPhaseWorkflow::class);

    expect(fn () => $workflow->submit($this->company, $user, authzPhase2(), [authzPdf()]))->toThrow(AuthorizationException::class);

    $pending = $workflow->submit($this->company, $this->owner, authzPhase2(), [authzPdf()]);
    expect(fn () => $workflow->verify($pending, $user))->toThrow(AuthorizationException::class);
    expect(fn () => $workflow->reject($pending, $user, 'Not my call to make here.'))->toThrow(AuthorizationException::class);
    expect($pending->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Pending);
})->with([
    'admin without grant' => [CompanyRole::Admin, []],
    'accountant even with a stored manage grant' => [CompanyRole::Accountant, ['manage']],
    'custom' => [CompanyRole::Custom, ['view']],
]);

it('lets an admin with the manage grant verify', function () {
    $admin = authzMember($this->company, CompanyRole::Admin, ['manage']);
    $workflow = app(ZatcaRegulatoryPhaseWorkflow::class);

    $record = $workflow->verify($workflow->submit($this->company, $admin, authzPhase2(), [authzPdf()]), $admin);

    expect($record->status)->toBe(ZatcaRegulatoryRecordStatus::Verified);
});

it('keeps tenants apart', function () {
    $record = authzRecord($this->company, $this->owner);
    $other = Company::factory()->create(['address_country' => 'SA']);
    $otherOwner = authzMember($other, CompanyRole::Owner);
    $workflow = app(ZatcaRegulatoryPhaseWorkflow::class);

    $pending = $workflow->submit($this->company, $this->owner, [
        ...authzPhase2(),
        'phase_2_wave' => 'Wave 20',
        'change_reason' => 'Adding the wave label from the notice.',
    ], [authzPdf('wave')]);

    expect(fn () => $workflow->verify($pending, $otherOwner))->toThrow(AuthorizationException::class);
    expect(ZatcaRegulatoryAccess::can($otherOwner, $this->company, ZatcaRegulatoryPermission::View))->toBeFalse();

    $this->actingAs($otherOwner)->get(route('zatca.regulatory', $this->company))->assertForbidden();
    $this->actingAs($otherOwner)
        ->get(route('zatca.regulatory.evidence', [$other, $record->evidence()->sole()->id]))
        ->assertNotFound();
});

it('lets only an owner change grants, within each role\'s limits, and audits it', function () {
    $access = app(ZatcaRegulatoryAccess::class);
    $admin = authzMember($this->company, CompanyRole::Admin);
    $accountant = authzMember($this->company, CompanyRole::Accountant);

    $access->setGrant($this->company, $this->owner, authzMembership($this->company, $admin), ZatcaRegulatoryPermission::Manage, true);
    $access->setGrant($this->company, $this->owner, authzMembership($this->company, $accountant), ZatcaRegulatoryPermission::Evidence, true);

    expect(ZatcaRegulatoryAccess::can($admin, $this->company, ZatcaRegulatoryPermission::Manage))->toBeTrue()
        ->and(ZatcaRegulatoryAccess::can($accountant, $this->company, ZatcaRegulatoryPermission::Evidence))->toBeTrue()
        ->and(AccountingAuditLog::query()->withoutGlobalScopes()->where('action', AuditAction::ZatcaRegulatoryPermissionGranted->value)->count())->toBe(2);

    expect(fn () => $access->setGrant($this->company, $this->owner, authzMembership($this->company, $accountant), ZatcaRegulatoryPermission::Manage, true))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $access->setGrant($this->company, $admin, authzMembership($this->company, $accountant), ZatcaRegulatoryPermission::Evidence, false))
        ->toThrow(AuthorizationException::class);

    $access->setGrant($this->company, $this->owner, authzMembership($this->company, $admin), ZatcaRegulatoryPermission::Manage, false);
    expect(ZatcaRegulatoryAccess::can($admin, $this->company, ZatcaRegulatoryPermission::Manage))->toBeFalse()
        ->and(AccountingAuditLog::query()->withoutGlobalScopes()->where('action', AuditAction::ZatcaRegulatoryPermissionRevoked->value)->count())->toBe(1);
});

it('does not accept regulatory grants through mass assignment', function () {
    $user = User::factory()->create();
    $membership = Membership::query()->create([
        'company_id' => $this->company->id,
        'user_id' => $user->id,
        'role' => CompanyRole::Admin->value,
        'zatca_permissions' => ['manage'],
    ]);

    expect($membership->fresh()->zatca_permissions)->toBeNull()
        ->and(ZatcaRegulatoryAccess::can($user, $this->company, ZatcaRegulatoryPermission::Manage))->toBeFalse();
});

// Accountant read-only access

it('shows the accountant a read-only page without settings access', function () {
    authzRecord($this->company, $this->owner);
    $accountant = authzMember($this->company, CompanyRole::Accountant);

    $this->actingAs($accountant)->get(route('zatca.regulatory', $this->company))
        ->assertOk()
        ->assertSee('data-test="regulatory-history-row"', false)
        ->assertDontSee('data-test="regulatory-form"', false)
        ->assertDontSee('data-test="regulatory-evidence-link"', false);

    $this->actingAs($accountant)->get(route('settings.zatca', $this->company))->assertForbidden();
});

it('lets an accountant with the evidence grant download verified evidence, audited', function () {
    $record = authzRecord($this->company, $this->owner);
    $evidence = $record->evidence()->sole();
    $plain = authzMember($this->company, CompanyRole::Accountant);
    $granted = authzMember($this->company, CompanyRole::Accountant, ['evidence']);

    $this->actingAs($plain)->get(route('zatca.regulatory.evidence', [$this->company, $evidence->id]))->assertForbidden();

    $this->actingAs($granted)->get(route('zatca.regulatory', $this->company))
        ->assertSee('data-test="regulatory-evidence-link"', false);
    $response = $this->actingAs($granted)->get(route('zatca.regulatory.evidence', [$this->company, $evidence->id]));

    $response->assertOk();
    expect($response->getContent())->toBe("%PDF-1.4\n% notice\n%%EOF\n")
        ->and(AccountingAuditLog::query()->withoutGlobalScopes()->where('action', AuditAction::ZatcaRegulatoryEvidenceDownloaded->value)->count())->toBe(1);
});

it('refuses to serve evidence that fails its integrity check', function () {
    $evidence = authzRecord($this->company, $this->owner)->evidence()->sole();
    Storage::disk('local')->put($evidence->path, 'tampered');

    $this->actingAs($this->owner)->get(route('zatca.regulatory.evidence', [$this->company, $evidence->id]))->assertStatus(409);
});

it('hides the page from custom members unless granted view', function () {
    $custom = authzMember($this->company, CompanyRole::Custom);
    $this->actingAs($custom)->get(route('zatca.regulatory', $this->company))->assertForbidden();

    authzMembership($this->company, $custom)->forceFill(['zatca_permissions' => ['view']])->save();
    $this->actingAs($custom)->get(route('zatca.regulatory', $this->company))->assertOk();
});

it('enforces permissions on the page actions server-side', function () {
    $accountant = authzMember($this->company, CompanyRole::Accountant);
    app()->instance('current_company', $this->company);
    $this->actingAs($accountant);

    Livewire::test('pages::zatca.regulatory', ['company' => $this->company])
        ->set('regulatory_phase', 'phase_2')
        ->set('phase_2_enforcement_date', '2025-06-01')
        ->set('phase_verification_source', 'official_zatca_notification')
        ->set('evidence', [authzPdf()])
        ->call('submit')
        ->assertForbidden();

    $admin = authzMember($this->company, CompanyRole::Admin);
    Livewire::test('pages::zatca.regulatory', ['company' => $this->company])
        ->call('setGrant', authzMembership($this->company, $admin)->id, 'manage', true)
        ->assertForbidden();

    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(0)
        ->and(authzMembership($this->company, $admin)->zatca_permissions)->toBeNull();
});

it('lets the owner record and verify the phase from the page', function () {
    app()->instance('current_company', $this->company);
    $this->actingAs($this->owner);

    $page = Livewire::test('pages::zatca.regulatory', ['company' => $this->company])
        ->set('regulatory_phase', 'phase_2')
        ->set('phase_2_enforcement_date', '2025-06-01')
        ->set('phase_verification_source', 'official_zatca_notification')
        ->set('evidence', [authzPdf()])
        ->call('submit')
        ->assertHasNoErrors();

    $record = ZatcaRegulatoryPhaseRecord::query()->sole();
    $page->call('verify', $record->id)->assertHasNoErrors();

    expect($record->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Verified);
});
