<?php

use App\Actions\Companies\PurgeCompany;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\ZatcaIntegrationStatus;
use App\Enums\ZatcaRegulatoryPermission;
use App\Enums\ZatcaRegulatoryPhase;
use App\Enums\ZatcaRegulatoryRecordStatus;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Models\ZatcaRegulatoryEvidenceFile;
use App\Models\ZatcaRegulatoryPhaseRecord;
use App\Notifications\Zatca\ZatcaRegulatoryExceptionNotification;
use App\Services\Backup\BackupTableRegistry;
use App\Services\Restore\IdMapper;
use App\Services\Restore\RowTransformer;
use App\Services\Zatca\ZatcaArtifactIntegrityException;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaPhaseApplicability;
use App\Services\Zatca\ZatcaRegulatoryAccess;
use App\Services\Zatca\ZatcaRegulatoryEvidenceStore;
use App\Services\Zatca\ZatcaRegulatoryPhaseWorkflow;
use App\Services\Zatca\ZatcaRegulatoryProfile;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The regulatory phase is a recorded, verified fact with an effective date.
| Fatoora credentials never decide it, missing facts resolve to Unknown, and
| every change is a new immutable version backed by hash-checked evidence.
*/

function regMember(Company $company, CompanyRole $role, array $grants = []): User
{
    $user = User::factory()->create();
    $company->members()->attach($user, ['role' => $role->value]);

    if ($grants !== []) {
        Membership::query()->where('company_id', $company->id)->where('user_id', $user->id)->firstOrFail()
            ->forceFill(['zatca_permissions' => $grants])->save();
    }

    return $user;
}

function regPdf(string $marker = 'notice'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($marker.'.pdf', "%PDF-1.4\n% {$marker}\n%%EOF\n");
}

function regPhase2(array $overrides = []): array
{
    return [
        'regulatory_phase' => 'phase_2',
        'phase_2_enforcement_date' => '2025-06-01',
        'phase_2_wave' => 'Wave 20',
        'phase_2_notification_date' => '2025-01-10',
        'phase_2_notification_reference' => 'ZATCA-NOTICE-1',
        'phase_verification_source' => 'official_zatca_notification',
        ...$overrides,
    ];
}

function regWorkflow(): ZatcaRegulatoryPhaseWorkflow
{
    return app(ZatcaRegulatoryPhaseWorkflow::class);
}

function regVerified(Company $company, User $owner, array $input = [], string $marker = 'initial'): ZatcaRegulatoryPhaseRecord
{
    $record = regWorkflow()->submit($company, $owner, regPhase2($input), [regPdf($marker)]);

    return regWorkflow()->verify($record, $owner);
}

function regAuditCount(Company $company, AuditAction $action): int
{
    return AccountingAuditLog::query()->withoutGlobalScopes()
        ->where('company_id', $company->id)->where('action', $action->value)->count();
}

beforeEach(function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow('2026-12-23 10:00:00');
    $this->company = chainTestCompany();
    $this->owner = regMember($this->company, CompanyRole::Owner);
    $this->actingAs($this->owner);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    app()->forgetInstance('current_company');
});

// Phase recording and effective-date resolution

it('stays unknown without a verified record, even with production credentials', function () {
    expect(ZatcaCompanySettings::for($this->company)->hasProductionCredentials())->toBeTrue()
        ->and(ZatcaRegulatoryProfile::for($this->company)->applicableOn(now())->phase)->toBe(ZatcaRegulatoryPhase::Unknown)
        ->and(ZatcaRegulatoryProfile::for($this->company)->applicableOn(now())->basis)->toBe(ZatcaPhaseApplicability::BASIS_NO_VERIFIED_RECORD);
});

it('reports the Fatoora connection separately from the phase', function () {
    expect(ZatcaCompanySettings::for($this->company)->integrationStatus())->toBe(ZatcaIntegrationStatus::Sandbox);

    $bare = Company::factory()->create(['address_country' => 'SA']);
    expect(ZatcaCompanySettings::for($bare)->integrationStatus())->toBe(ZatcaIntegrationStatus::NotStarted)
        ->and(ZatcaRegulatoryProfile::for($bare)->applicableOn(now())->phase)->toBe(ZatcaRegulatoryPhase::Unknown);
});

it('does not apply a submitted phase until it is verified', function () {
    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2(), [regPdf()]);

    expect($record->status)->toBe(ZatcaRegulatoryRecordStatus::Pending)
        ->and(ZatcaRegulatoryProfile::for($this->company)->applicableOn(now())->phase)->toBe(ZatcaRegulatoryPhase::Unknown);

    regWorkflow()->verify($record, $this->owner);

    expect(ZatcaRegulatoryProfile::for($this->company)->applicableOn(now())->phase)->toBe(ZatcaRegulatoryPhase::Phase2);
});

it('resolves by the enforcement date in the company timezone', function () {
    regVerified($this->company, $this->owner);
    $profile = ZatcaRegulatoryProfile::for($this->company);

    expect($profile->applicableOn(CarbonImmutable::parse('2025-05-31 20:59:59', 'UTC'))->phase)->toBe(ZatcaRegulatoryPhase::Phase1)
        ->and($profile->applicableOn(CarbonImmutable::parse('2025-05-31 20:59:59', 'UTC'))->basis)->toBe(ZatcaPhaseApplicability::BASIS_BEFORE_PHASE_2)
        ->and($profile->applicableOn(CarbonImmutable::parse('2025-05-31 21:00:00', 'UTC'))->phase)->toBe(ZatcaRegulatoryPhase::Phase2)
        ->and($profile->applicableOn(CarbonImmutable::parse('2025-05-31 21:00:00', 'UTC'))->basis)->toBe(ZatcaPhaseApplicability::BASIS_MANDATORY);
});

it('applies a voluntary adoption from its own effective date', function () {
    regVerified($this->company, $this->owner, [
        'voluntary_phase_2_enabled' => true,
        'voluntary_phase_2_effective_date' => '2025-03-01',
    ]);
    $profile = ZatcaRegulatoryProfile::for($this->company);

    expect($profile->applicableOn(CarbonImmutable::parse('2025-02-28 12:00', 'Asia/Riyadh'))->phase)->toBe(ZatcaRegulatoryPhase::Phase1)
        ->and($profile->applicableOn(CarbonImmutable::parse('2025-03-01 00:00', 'Asia/Riyadh'))->basis)->toBe(ZatcaPhaseApplicability::BASIS_VOLUNTARY);
});

it('records a verified Phase 1 without any Phase 2 dates', function () {
    $record = regWorkflow()->submit($this->company, $this->owner, [
        'regulatory_phase' => 'phase_1',
        'phase_verification_source' => 'official_document',
    ], [regPdf()]);
    regWorkflow()->verify($record, $this->owner);

    expect(ZatcaRegulatoryProfile::for($this->company)->applicableOn(now())->phase)->toBe(ZatcaRegulatoryPhase::Phase1);
});

it('refuses incomplete or contradictory phase facts', function (array $input, string $field) {
    expect(fn () => regWorkflow()->submit($this->company, $this->owner, $input, [regPdf()]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));

    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(0);
})->with([
    'phase 2 without a date' => [regPhase2(['phase_2_enforcement_date' => null]), 'phase_2_enforcement_date'],
    'phase 1 with a phase 2 date' => [regPhase2(['regulatory_phase' => 'phase_1']), 'regulatory_phase'],
    'voluntary without its date' => [regPhase2(['voluntary_phase_2_enabled' => true]), 'voluntary_phase_2_effective_date'],
    'voluntary date without adoption' => [regPhase2(['voluntary_phase_2_effective_date' => '2025-03-01']), 'voluntary_phase_2_effective_date'],
    'administrative without notes' => [regPhase2(['phase_verification_source' => 'documented_administrative_verification']), 'verification_notes'],
    'unknown phase' => [['regulatory_phase' => 'phase_3', 'phase_verification_source' => 'official_document'], 'regulatory_phase'],
]);

it('treats a contradictory record as unknown', function () {
    $record = new ZatcaRegulatoryPhaseRecord;
    $record->forceFill([
        'id' => 1,
        'status' => ZatcaRegulatoryRecordStatus::Verified,
        'regulatory_phase' => ZatcaRegulatoryPhase::Phase2,
        'voluntary_phase_2_enabled' => false,
    ]);

    expect(ZatcaRegulatoryProfile::resolve($record, '2026-01-01')->phase)->toBe(ZatcaRegulatoryPhase::Unknown)
        ->and(ZatcaRegulatoryProfile::resolve($record, '2026-01-01')->basis)->toBe(ZatcaPhaseApplicability::BASIS_CONTRADICTORY);
});

it('never lets rejected or superseded records govern', function () {
    $first = regVerified($this->company, $this->owner);
    $rejected = regWorkflow()->submit($this->company, $this->owner, regPhase2([
        'phase_2_enforcement_date' => '2027-01-01',
        'change_reason' => 'The notice was misread; the wave date is later.',
        'confirm_historical' => true,
    ]), [regPdf('later')]);
    regWorkflow()->reject($rejected, $this->owner, 'Not supported by the notice.');

    expect(ZatcaRegulatoryProfile::for($this->company)->current()->id)->toBe($first->id)
        ->and($rejected->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Rejected);

    $second = regWorkflow()->submit($this->company, $this->owner, regPhase2([
        'phase_2_wave' => 'Wave 20 (corrected label)',
        'change_reason' => 'Correcting the wave label from the notice.',
    ]), [regPdf('label')]);
    regWorkflow()->verify($second, $this->owner);

    expect($first->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Superseded)
        ->and($first->fresh()->superseded_by_id)->toBe($second->id)
        ->and($second->version)->toBe(3)
        ->and($second->supersedes_id)->toBe($first->id)
        ->and(ZatcaRegulatoryProfile::for($this->company)->current()->id)->toBe($second->id);
});

it('allows only one pending record at a time', function () {
    regWorkflow()->submit($this->company, $this->owner, regPhase2(), [regPdf()]);

    expect(fn () => regWorkflow()->submit($this->company, $this->owner, regPhase2(), [regPdf('two')]))
        ->toThrow(ValidationException::class);
});

it('keeps record contents immutable and records undeletable', function () {
    $record = regVerified($this->company, $this->owner);

    expect(fn () => $record->forceFill(['phase_2_enforcement_date' => '2020-01-01'])->save())->toThrow(LogicException::class);
    expect(fn () => $record->fresh()->forceFill(['status' => ZatcaRegulatoryRecordStatus::Pending])->save())->toThrow(LogicException::class);
    expect(fn () => $record->fresh()->forceFill(['verified_by' => 999])->save())->toThrow(LogicException::class);
    expect(fn () => $record->fresh()->delete())->toThrow(LogicException::class);
});

it('cannot be set through the connection settings', function () {
    expect(fn () => ZatcaCompanySettings::for($this->company)->merge(['regulatory_phase' => 'phase_1']))->toThrow(LogicException::class);
    expect(fn () => ZatcaCompanySettings::for($this->company)->merge(['phase_2_enforcement_date' => '2025-01-01']))->toThrow(LogicException::class);

    ZatcaCompanySettings::for($this->company)->merge(['branch_name' => 'Riyadh']);
    expect(ZatcaCompanySettings::for($this->company->fresh())->branchName())->toBe('Riyadh');
});

it('leaves the phase alone when credentials are removed', function () {
    regVerified($this->company, $this->owner);
    ZatcaCompanySettings::for($this->company)->merge(['csid' => null, 'private_key_encrypted' => null]);

    expect(ZatcaCompanySettings::for($this->company->fresh())->hasProductionCredentials())->toBeFalse()
        ->and(ZatcaRegulatoryProfile::for($this->company)->applicableOn(now())->phase)->toBe(ZatcaRegulatoryPhase::Phase2);
});

// Evidence integrity and versioning

it('stores evidence write-once under its SHA-256 and audits the upload', function () {
    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2(), [regPdf()]);
    $file = $record->evidence()->sole();

    expect($file->sha256)->toBe(hash('sha256', "%PDF-1.4\n% notice\n%%EOF\n"))
        ->and($file->path)->toBe("zatca/regulatory-evidence/{$this->company->id}/{$file->sha256}.pdf")
        ->and($file->mime_type)->toBe('application/pdf')
        ->and(regAuditCount($this->company, AuditAction::ZatcaRegulatoryEvidenceUploaded))->toBe(1);

    expect(fn () => $file->forceFill(['sha256' => str_repeat('0', 64)])->save())->toThrow(LogicException::class);
    expect(fn () => $file->delete())->toThrow(LogicException::class);
});

it('requires evidence for a documentary basis', function () {
    expect(fn () => regWorkflow()->submit($this->company, $this->owner, regPhase2(), []))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('evidence'));
});

it('refuses file types other than PDF, PNG and JPG', function () {
    $text = UploadedFile::fake()->createWithContent('notice.txt', 'plain text');

    expect(fn () => regWorkflow()->submit($this->company, $this->owner, regPhase2(), [$text]))
        ->toThrow(ValidationException::class);
    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(0);
});

it('refuses to verify when the evidence no longer matches its hash', function () {
    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2(), [regPdf()]);
    Storage::disk('local')->put($record->evidence()->sole()->path, 'tampered');

    expect(fn () => regWorkflow()->verify($record, $this->owner))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('evidence'));
    expect($record->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Pending);
});

it('never overwrites a stored evidence file', function () {
    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2(), [regPdf()]);
    $path = $record->evidence()->sole()->path;
    Storage::disk('local')->put($path, 'something else');

    expect(fn () => app(ZatcaRegulatoryEvidenceStore::class)->put($record, regPdf(), $this->owner->id))
        ->toThrow(ZatcaArtifactIntegrityException::class);
    expect(Storage::disk('local')->get($path))->toBe('something else');
});

// Backdated corrections and second approvers

it('flags a backdated correction and requires acknowledgement and a reason', function () {
    regVerified($this->company, $this->owner);

    expect(fn () => regWorkflow()->submit($this->company, $this->owner, regPhase2(['phase_2_enforcement_date' => '2025-01-01']), [regPdf('b')]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKeys(['change_reason', 'confirm_historical']));

    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2([
        'phase_2_enforcement_date' => '2025-01-01',
        'change_reason' => 'The official notice gives an earlier date.',
        'confirm_historical' => true,
    ]), [regPdf('b')]);

    expect($record->is_backdated)->toBeTrue()->and($record->is_downgrade)->toBeFalse();
});

it('flags moving Phase 2 later or back to Phase 1 as a downgrade', function () {
    regVerified($this->company, $this->owner);

    $record = regWorkflow()->submit($this->company, $this->owner, [
        'regulatory_phase' => 'phase_1',
        'phase_verification_source' => 'official_document',
        'change_reason' => 'ZATCA withdrew the Phase 2 notification for this VAT number.',
        'confirm_historical' => true,
    ], [regPdf('withdrawn')]);

    expect($record->is_downgrade)->toBeTrue();
});

it('needs a different approver for a high-impact correction', function () {
    regVerified($this->company, $this->owner);
    $admin = regMember($this->company, CompanyRole::Admin, ['manage']);

    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2([
        'phase_2_enforcement_date' => '2025-01-01',
        'change_reason' => 'The official notice gives an earlier date.',
        'confirm_historical' => true,
    ]), [regPdf('b')]);

    expect(fn () => regWorkflow()->verify($record, $this->owner))->toThrow(ValidationException::class);

    regWorkflow()->verify($record, $admin);

    expect($record->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Verified)
        ->and($record->fresh()->verified_by)->toBe($admin->id)
        ->and($record->fresh()->single_person_exception)->toBeFalse();
});

it('never lets the submitter verify an administrative verification', function () {
    $admin = regMember($this->company, CompanyRole::Admin, ['manage']);
    $record = regWorkflow()->submit($this->company, $this->owner, regPhase2([
        'phase_verification_source' => 'documented_administrative_verification',
        'verification_notes' => 'Confirmed by phone with the ZATCA call centre, ticket 55512, agent confirmed the wave date.',
    ]), []);

    expect(fn () => regWorkflow()->verify($record, $this->owner))->toThrow(ValidationException::class);

    regWorkflow()->verify($record, $admin);
    expect($record->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Verified);
});

// Single-person exception

function regBackdated(array $extra = []): array
{
    return [
        ...regPhase2([
            'phase_2_enforcement_date' => '2025-01-01',
            'change_reason' => 'The official notice gives an earlier date.',
            'confirm_historical' => true,
        ]),
        'exception_reason' => 'I am the only owner and there is no admin; the accountant cannot approve regulatory changes.',
        ...$extra,
    ];
}

it('lets the only manager approve a high-impact correction with step-up and notifies owners', function () {
    Notification::fake();
    regVerified($this->company, $this->owner);

    $record = regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true);

    expect($record->status)->toBe(ZatcaRegulatoryRecordStatus::Verified)
        ->and($record->single_person_exception)->toBeTrue()
        ->and($record->step_up_method)->toBe('password')
        ->and($record->exception_notification_status)->toBe('sent')
        ->and(regAuditCount($this->company, AuditAction::ZatcaRegulatoryPhaseSingleApproverException))->toBe(1);

    Notification::assertSentTo($this->owner, ZatcaRegulatoryExceptionNotification::class);
});

it('refuses the exception when someone else can approve', function () {
    regVerified($this->company, $this->owner);
    regMember($this->company, CompanyRole::Admin, ['manage']);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true))
        ->toThrow(ValidationException::class);
    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1);
});

it('counts an admin without the grant, or an accountant, as no second approver', function () {
    Notification::fake();
    regVerified($this->company, $this->owner);
    regMember($this->company, CompanyRole::Admin);
    regMember($this->company, CompanyRole::Accountant, ['manage', 'evidence']);

    $record = regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true);

    expect($record->single_person_exception)->toBeTrue();
});

it('refuses the exception when the approver lookup fails', function () {
    regVerified($this->company, $this->owner);
    $access = Mockery::mock(ZatcaRegulatoryAccess::class)->makePartial();
    $access->shouldReceive('otherManagers')->andThrow(new RuntimeException('lookup failed'));
    app()->instance(ZatcaRegulatoryAccess::class, $access);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true))
        ->toThrow(ValidationException::class);
    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1);
});

it('refuses a wrong password and audits the failed step-up', function () {
    regVerified($this->company, $this->owner);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'wrong', null, true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('password'));

    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1)
        ->and(regAuditCount($this->company, AuditAction::ZatcaRegulatoryPhaseStepUpFailed))->toBe(1);
});

it('requires a fresh two-factor code when two-factor authentication is on', function () {
    Notification::fake();
    regVerified($this->company, $this->owner);
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $this->owner->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', '000000', true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('two_factor_code'));

    $record = regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', (new Google2FA)->getCurrentOtp($secret), true);

    expect($record->step_up_method)->toBe('password_and_two_factor');
});

it('refuses the exception without a detailed reason, confirmation, or new evidence', function (array $input, bool $confirmed, string $evidence, string $field) {
    regVerified($this->company, $this->owner);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated($input), [regPdf($evidence)], 'password', null, $confirmed))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));
    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1);
})->with([
    'short reason' => [['exception_reason' => 'only me'], true, 'fresh', 'exception_reason'],
    'not confirmed' => [[], false, 'fresh', 'exception_confirmed'],
    'evidence already on file' => [[], true, 'initial', 'evidence'],
]);

it('refuses the exception for a change that does not need it', function () {
    regVerified($this->company, $this->owner);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated([
        'phase_2_enforcement_date' => '2025-06-01',
        'phase_2_wave' => 'Wave 20 (label)',
    ]), [regPdf('fresh')], 'password', null, true))->toThrow(ValidationException::class);
    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1);
});

it('keeps a failed owner notification on record and can retry it', function () {
    regVerified($this->company, $this->owner);
    Notification::shouldReceive('sendNow')->once()->andThrow(new RuntimeException('mail down'));

    $record = regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true);

    expect($record->status)->toBe(ZatcaRegulatoryRecordStatus::Verified)
        ->and($record->exception_notification_status)->toBe('failed');

    Notification::swap(new NotificationFake);
    $this->artisan('zatca:regulatory-phase', ['action' => 'retry-notification', 'company' => $this->company->id, '--record' => $record->id])
        ->assertSuccessful();

    expect($record->fresh()->exception_notification_status)->toBe('sent');
});

// Step-up hardening

function regStepUpFailures(Company $company, string $failed): int
{
    return AccountingAuditLog::query()->withoutGlobalScopes()
        ->where('company_id', $company->id)
        ->where('action', AuditAction::ZatcaRegulatoryPhaseStepUpFailed->value)
        ->get()
        ->filter(fn (AccountingAuditLog $log) => ($log->payload['failed'] ?? null) === $failed)
        ->count();
}

it('locks the step-up after five failures, even for the right password', function () {
    regVerified($this->company, $this->owner);
    RateLimiter::clear('zatca-regulatory-stepup:'.$this->company->id.':'.$this->owner->id);

    foreach (range(1, ZatcaRegulatoryPhaseWorkflow::STEP_UP_MAX_ATTEMPTS) as $attempt) {
        expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'wrong', null, true))
            ->toThrow(ValidationException::class, 'The password is incorrect.');
    }

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['password'][0])->toStartWith('Too many attempts.'));

    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1)
        ->and(regStepUpFailures($this->company, 'password'))->toBe(ZatcaRegulatoryPhaseWorkflow::STEP_UP_MAX_ATTEMPTS)
        ->and(regStepUpFailures($this->company, 'throttled'))->toBe(1);

    RateLimiter::clear('zatca-regulatory-stepup:'.$this->company->id.':'.$this->owner->id);
});

it('checks eligibility before it ever checks the password', function () {
    regVerified($this->company, $this->owner);
    regMember($this->company, CompanyRole::Admin, ['manage']);
    $hashChecks = 0;
    Hash::swap(tap(Mockery::mock(app('hash'))->makePartial(), function ($hash) use (&$hashChecks) {
        $hash->shouldReceive('check')->andReturnUsing(function () use (&$hashChecks) {
            $hashChecks++;

            return false;
        });
    }));

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'wrong', null, true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('record')->not->toHaveKey('password'));

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated([
        'phase_verification_source' => 'documented_administrative_verification',
    ]), [regPdf('fresh')], 'wrong', null, true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->not->toHaveKey('password'));

    expect($hashChecks)->toBe(0)
        ->and(regAuditCount($this->company, AuditAction::ZatcaRegulatoryPhaseStepUpFailed))->toBe(0)
        ->and(RateLimiter::attempts('zatca-regulatory-stepup:'.$this->company->id.':'.$this->owner->id))->toBe(0);
});

it('refuses a two-factor code that was already used', function () {
    Notification::fake();
    regVerified($this->company, $this->owner);
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $this->owner->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
    $code = (new Google2FA)->getCurrentOtp($secret);

    regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', $code, true);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated([
        'phase_2_enforcement_date' => '2024-12-01',
    ]), [regPdf('fresher')], 'password', $code, true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('two_factor_code'));
});

it('fails closed when the two-factor replay record cannot be read', function () {
    regVerified($this->company, $this->owner);
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $this->owner->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
    Log::spy();

    Cache::partialMock()->shouldReceive('get')
        ->withArgs(fn ($key) => is_string($key) && str_starts_with($key, 'fortify.2fa_timestep.'))
        ->andThrow(new RuntimeException('cache down: '.$secret));

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', (new Google2FA)->getCurrentOtp($secret), true))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('two_factor_code'));

    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ($context['exception'] ?? null) === RuntimeException::class
        && ! str_contains(json_encode($context), $secret));
});

it('logs only the exception class when the approver lookup fails', function () {
    regVerified($this->company, $this->owner);
    Log::spy();
    $access = Mockery::mock(ZatcaRegulatoryAccess::class)->makePartial();
    $access->shouldReceive('otherManagers')->andThrow(new RuntimeException('SQLSTATE secret-host details'));
    app()->instance(ZatcaRegulatoryAccess::class, $access);

    expect(fn () => regWorkflow()->correctAsSingleApprover($this->company, $this->owner, regBackdated(), [regPdf('fresh')], 'password', null, true))
        ->toThrow(ValidationException::class);

    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context === [
        'company_id' => $this->company->id,
        'user_id' => $this->owner->id,
        'exception' => RuntimeException::class,
    ]);
});

it('clears the password and code even when the upload is invalid', function () {
    regVerified($this->company, $this->owner);

    Livewire::test('pages::zatca.regulatory', ['company' => $this->company])
        ->set('password', 'password')
        ->set('two_factor_code', '123456')
        ->set('evidence', [UploadedFile::fake()->create('notes.exe', 5)])
        ->call('submitAsSingleApprover')
        ->assertHasErrors(['evidence.0'])
        ->assertSet('password', '')
        ->assertSet('two_factor_code', '');
});

// Retention, purge and backup

it('refuses to purge an organization holding regulatory records', function () {
    regVerified($this->company, $this->owner);
    $this->company->delete();

    expect(fn () => app(PurgeCompany::class)->handle($this->company->fresh() ?? Company::withTrashed()->find($this->company->id)))
        ->toThrow(ValidationException::class, 'Regulatory records must be archived before this organization can be purged.');

    expect(Company::withTrashed()->find($this->company->id))->not->toBeNull()
        ->and(ZatcaRegulatoryPhaseRecord::query()->where('company_id', $this->company->id)->count())->toBe(1)
        ->and(ZatcaRegulatoryEvidenceFile::query()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('refuses to purge an organization holding ZATCA submission history', function () {
    $company = Company::factory()->create();
    DB::table('zatca_chains')->insert([
        'company_id' => $company->id, 'device_key' => 'EGS-X', 'last_icv' => 0,
        'last_invoice_hash' => base64_encode(hash('sha256', '0', true)), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $company->delete();

    expect(fn () => app(PurgeCompany::class)->handle(Company::withTrashed()->find($company->id)))
        ->toThrow(ValidationException::class);
    expect(Company::withTrashed()->find($company->id))->not->toBeNull();
});

it('keeps every ZATCA table out of backups and clears chain links on restore', function () {
    $excluded = array_column(BackupTableRegistry::excludedTables(), 'table');

    expect($excluded)->toContain('zatca_chains', 'zatca_chain_entries', 'zatca_artifacts', 'zatca_submission_logs',
        'zatca_regulatory_phase_records', 'zatca_regulatory_evidence_files');

    $transformer = new RowTransformer(new IdMapper, [], 1, 7);
    foreach (['invoices', 'credit_memos'] as $table) {
        expect($transformer->transform($table, ['id' => 5, 'company_id' => 99, 'zatca_chain_id' => 3])['row']['zatca_chain_id'])->toBeNull();
    }
});

it('lets the platform owner submit a correction that a tenant manager must verify', function () {
    regVerified($this->company, $this->owner);
    $operator = User::factory()->create(['platform_owner' => true]);
    $path = tempnam(sys_get_temp_dir(), 'ev').'.pdf';
    file_put_contents($path, "%PDF-1.4\n% platform\n%%EOF\n");

    $this->artisan('zatca:regulatory-phase', [
        'action' => 'submit',
        'company' => $this->company->id,
        '--operator' => $operator->email,
        '--phase' => 'phase_2',
        '--enforcement-date' => '2025-06-01',
        '--wave' => 'Wave 20 (platform)',
        '--source' => 'official_zatca_notification',
        '--reason' => 'Support case 812: the customer sent the official notice by email.',
        '--evidence' => [$path],
    ])->assertSuccessful();

    $record = ZatcaRegulatoryProfile::for($this->company)->pending();
    expect($record->submitted_via)->toBe('platform')
        ->and($record->submitted_by)->toBe($operator->id)
        ->and(regAuditCount($this->company, AuditAction::ZatcaRegulatoryPhasePlatformCorrection))->toBe(1)
        ->and(ZatcaRegulatoryAccess::can($operator, $this->company, ZatcaRegulatoryPermission::Manage))->toBeFalse();

    expect(fn () => regWorkflow()->verify($record, $operator))->toThrow(AuthorizationException::class);

    regWorkflow()->verify($record, $this->owner);
    expect($record->fresh()->status)->toBe(ZatcaRegulatoryRecordStatus::Verified);

    @unlink($path);
});

it('refuses a platform correction from anyone but the platform owner', function () {
    $siteAdmin = User::factory()->siteAdmin()->create();

    $this->artisan('zatca:regulatory-phase', [
        'action' => 'submit',
        'company' => $this->company->id,
        '--operator' => $siteAdmin->email,
        '--phase' => 'phase_1',
        '--source' => 'official_document',
        '--reason' => 'Trying to change the phase from support.',
    ])->assertFailed();

    expect(ZatcaRegulatoryPhaseRecord::query()->count())->toBe(0);
});
