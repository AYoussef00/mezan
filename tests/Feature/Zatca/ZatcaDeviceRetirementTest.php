<?php

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\User;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaChain;
use App\Models\ZatcaChainEntry;
use App\Services\Zatca\ZatcaChainLedger;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaOnboarding;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Retiring a protected device: an Owner, fresh authentication, the VAT
| number and a reason; never while anything signed by it is unresolved; and
| never racing a document into being signed or sent with it.
*/

const RT_PASSWORD = 'Correct-Horse-Battery-91';

const RT_REASON = 'The EGS server was decommissioned and replaced.';

function rtCompany(string $vat = '300000000000003', string $egs = 'EGS-1'): Company
{
    return chainTestCompany($vat, $egs, ZatcaEnvironment::Production, ['production_request_id' => '9001']);
}

function rtMember(Company $company, CompanyRole $role = CompanyRole::Owner, ?User $user = null): User
{
    $user ??= User::factory()->create(['password' => Hash::make(RT_PASSWORD)]);
    $company->members()->attach($user, ['role' => $role->value]);

    return $user;
}

function rtRaw(Company $company): string
{
    return (string) DB::table('companies')->where('id', $company->id)->value('settings');
}

function rtAudits(Company $company, AuditAction $action): int
{
    return AccountingAuditLog::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('action', $action->value)->count();
}

function rtEnableTwoFactor(User $user): string
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();

    return $secret;
}

/**
 * A second, locally generated test key pair for a replacement device.
 *
 * @return array{private_key: string, certificate: string}
 */
function rtOtherKeys(): array
{
    $config = ['config' => zatcaTestOpensslConfig(), 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = openssl_pkey_new($config);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'MEZAN-NEW-EGS'], $key, $config), null, $key, 30, $config);
    openssl_pkey_export($key, $privatePem, null, $config);
    openssl_x509_export($cert, $certPem);

    return ['private_key' => $privatePem, 'certificate' => $certPem];
}

/**
 * @return array<int, string>
 */
function rtQueries(Closure $run): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $run();
    } finally {
        DB::disableQueryLog();
    }

    return array_values(array_map(fn ($entry) => (string) $entry['query'], DB::getQueryLog()));
}

/**
 * @param  array<int, string>  $queries
 */
function rtFirstLock(array $queries, string $table, int $before = PHP_INT_MAX): int|false
{
    $found = false;
    foreach ($queries as $index => $sql) {
        if ($index >= $before) {
            break;
        }
        if (str_contains($sql, 'from `'.$table.'`') && str_ends_with(trim($sql), 'for update')) {
            $found = $index;
        }
    }

    return $found;
}

beforeEach(function () {
    Storage::fake(config('zatca.xml_disk'));
    config(['zatca.enabled' => true]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// 1. Locking and outstanding documents

it('locks the company before the chain when retiring, the same order signing uses', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);

    $simulation = chainTestCompany('300000000000013', 'EGS-SIM');
    $signing = rtQueries(fn () => zatca()->processPostedInvoice(chainTestInvoice($simulation, 'LOCK-SIGN')));
    $signChain = rtFirstLock($signing, 'zatca_chains');
    expect($signChain)->not->toBeFalse()
        ->and(rtFirstLock($signing, 'companies', $signChain))->not->toBeFalse();

    $company = rtCompany();
    $owner = rtMember($company);
    app()->instance('current_company', $company);
    app(ZatcaChainLedger::class)->active($company, ZatcaCompanySettings::for($company));
    $retiring = rtQueries(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null));
    $retireChain = rtFirstLock($retiring, 'zatca_chains');
    expect($retireChain)->not->toBeFalse()
        ->and(rtFirstLock($retiring, 'companies', $retireChain))->not->toBeFalse();
});

it('refuses retirement while a document signed by the device needs manual intervention', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $chain = app(ZatcaChainLedger::class)->active($company, ZatcaCompanySettings::for($company));
    $raw = rtRaw($company);

    $stuck = chainTestInvoice($company, 'RT-RMI');
    $stuck->forceFill(['zatca_status' => ZatcaSubmissionStatus::RequiresManualIntervention, 'zatca_chain_id' => $chain->id, 'zatca_icv' => 1])->save();

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null))
        ->toThrow(RuntimeException::class, 'need attention');
    expect(rtRaw($company))->toBe($raw);

    // A document that never entered the chain does not block: it can be
    // resubmitted on the next device.
    $stuck->forceFill(['zatca_chain_id' => null, 'zatca_icv' => null])->save();
    app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null);

    expect(ZatcaCompanySettings::for($company->fresh())->hasProtectedIdentity())->toBeFalse();
});

it('refuses retirement while any document is on its way to ZATCA', function (ZatcaSubmissionStatus $status) {
    $company = rtCompany();
    $owner = rtMember($company);
    $raw = rtRaw($company);
    chainTestInvoice($company, 'RT-FLIGHT')->forceFill(['zatca_status' => $status])->save();

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null))
        ->toThrow(RuntimeException::class);
    expect(rtRaw($company))->toBe($raw);
})->with([
    ZatcaSubmissionStatus::Pending, ZatcaSubmissionStatus::Queued, ZatcaSubmissionStatus::Processing,
    ZatcaSubmissionStatus::Submitted, ZatcaSubmissionStatus::Failed, ZatcaSubmissionStatus::SubmissionUnknown,
]);

it('retires once: a second retirement, even from a stale company object, finds nothing to retire', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $stale = $company->fresh();

    app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null);

    expect(ZatcaCompanySettings::for($stale)->hasProtectedIdentity())->toBeTrue();
    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($stale, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null))
        ->toThrow(RuntimeException::class, 'no Production device');

    expect(ZatcaCompanySettings::for($company->fresh())->all()['retired_devices'])->toHaveCount(1)
        ->and(rtAudits($company, AuditAction::ZatcaProductionDeviceRetired))->toBe(1);
});

// 2. Races with signing and sending

it('never signs with a device retired while the document was being processed, and resubmits it on the next device', function () {
    Queue::fake();
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $company = rtCompany();
    $invoice = chainTestInvoice($company, 'RACE-SIGN');

    // A retirement commits right after this worker claimed the document,
    // while it still holds the identity it loaded at the start.
    $retired = false;
    DB::listen(function (QueryExecuted $query) use ($company, &$retired) {
        if ($retired || ! str_starts_with($query->sql, 'update `invoices`') || ! str_contains($query->sql, 'zatca_lease_until')) {
            return;
        }
        $retired = true;
        ZatcaCompanySettings::for(Company::findOrFail($company->id))->retireProtectedIdentity(['retired_at' => now()->toIso8601String(), 'reason' => 'concurrent']);
    });

    $blocked = zatca()->processPostedInvoice($invoice);

    expect($retired)->toBeTrue()
        ->and($blocked->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($blocked->zatca_error_class)->toBe(ZatcaErrorClass::DeviceChanged)
        ->and($blocked->zatca_response['reason'])->toBe('device_changed_before_signing')
        ->and($blocked->zatca_chain_id)->toBeNull()
        ->and($blocked->zatca_icv)->toBeNull()
        ->and($blocked->zatca_xml_path)->toBeNull()
        ->and($blocked->uuid)->not->toBeEmpty()
        ->and(ZatcaArtifact::query()->count())->toBe(0)
        ->and(ZatcaChainEntry::query()->count())->toBe(0);
    Http::assertNothingSent();

    // A new device is onboarded; the document is resubmitted and takes the
    // first slot of the new device's chain, keeping its identifiers.
    $uuid = $blocked->uuid;
    ZatcaCompanySettings::for($company->fresh())->merge(['environment' => 'simulation']);
    ZatcaCompanySettings::for($company->fresh())->recordIssuedCredentials([
        'egs_serial' => 'EGS-NEW',
        'csid' => base64_encode('new-csid'),
        'secret' => 'new-secret',
        'enabled' => true,
    ] + rtOtherKeys(), ZatcaEnvironment::Simulation);

    expect(Artisan::call('zatca:recover', ['--resubmit' => true, '--invoice' => $blocked->id]))->toBe(0);
    $sent = zatca()->processPostedInvoice($blocked->fresh());

    expect($sent->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($sent->uuid)->toBe($uuid)
        ->and($sent->zatca_icv)->toBe(1)
        ->and(ZatcaChain::query()->whereKey($sent->zatca_chain_id)->value('device_key'))->toBe('EGS-NEW');
    Http::assertSentCount(1);
});

it('never sends a signed document once the stored device identity has changed', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $company = chainTestCompany();
    $invoice = chainTestInvoice($company, 'RACE-SEND');

    // The identity changes after the document was chained and signed, before
    // it is sent. The settings API refuses that while the document is in
    // flight, so the change arrives below it, as raw data would.
    $changed = false;
    $refused = false;
    DB::listen(function (QueryExecuted $query) use ($company, &$changed, &$refused) {
        if ($changed || ! str_starts_with($query->sql, 'insert into `zatca_submission_logs`') || ! in_array('chain_appended', $query->bindings, true)) {
            return;
        }
        $changed = true;
        try {
            app(ZatcaOnboarding::class)->disconnect(Company::findOrFail($company->id));
        } catch (RuntimeException) {
            $refused = true;
        }
        $settings = json_decode((string) DB::table('companies')->where('id', $company->id)->value('settings'), true);
        $settings['zatca']['csid'] = base64_encode('replaced-csid');
        DB::table('companies')->where('id', $company->id)->update(['settings' => json_encode($settings)]);
    });

    $held = zatca()->processPostedInvoice($invoice);

    expect($changed)->toBeTrue()
        ->and($refused)->toBeTrue()
        ->and($held->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($held->zatca_error_class)->toBe(ZatcaErrorClass::DeviceChanged)
        ->and($held->zatca_chain_id)->not->toBeNull()
        ->and($held->zatca_icv)->toBe(1)
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->count())->toBe(1)
        ->and(ZatcaChainEntry::query()->count())->toBe(1);
    Http::assertNothingSent();
});

// 3. Step-up, server side

it('requires the current password, audits failures and never stores it', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $raw = rtRaw($company);
    $onboarding = app(ZatcaOnboarding::class);

    expect(fn () => $onboarding->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, 'wrong-password', null))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('retire_password'));
    expect(fn () => $onboarding->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, '', null))
        ->toThrow(ValidationException::class);
    expect(rtRaw($company))->toBe($raw)
        ->and(rtAudits($company, AuditAction::ZatcaProductionDeviceStepUpFailed))->toBe(2);

    $onboarding->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null);

    $log = AccountingAuditLog::query()->withoutGlobalScopes()->where('company_id', $company->id)
        ->where('action', AuditAction::ZatcaProductionDeviceRetired->value)->sole();
    $everything = AccountingAuditLog::query()->withoutGlobalScopes()->where('company_id', $company->id)->get()->toJson()
        .rtRaw($company);
    expect($log->payload['verified_by'])->toBe('password')
        ->and(str_contains($everything, RT_PASSWORD))->toBeFalse()
        ->and(str_contains($everything, 'wrong-password'))->toBeFalse()
        ->and(str_contains($everything, 'test-secret'))->toBeFalse()
        ->and(str_contains($everything, 'PRIVATE KEY'))->toBeFalse();
});

it('checks the VAT number and reason before any password attempt is spent', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $raw = rtRaw($company);

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000004', RT_REASON, RT_PASSWORD, null))->toThrow(RuntimeException::class)
        ->and(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', 'too short', RT_PASSWORD, null))->toThrow(RuntimeException::class);

    expect(rtRaw($company))->toBe($raw)
        ->and(rtAudits($company, AuditAction::ZatcaProductionDeviceStepUpFailed))->toBe(0);
});

it('rate limits the step-up, even for the right password', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $raw = rtRaw($company);

    foreach (range(1, 5) as $attempt) {
        try {
            app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, 'wrong-'.$attempt, null);
        } catch (ValidationException) {
        }
    }

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['retire_password'][0])->toContain('Too many attempts'));
    expect(rtRaw($company))->toBe($raw);
});

it('fails closed when the rate limiter is unavailable', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $raw = rtRaw($company);
    RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache down'));

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, null))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('retire_password'));
    expect(rtRaw($company))->toBe($raw);
});

it('requires a valid two-factor code when two-factor authentication is on', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $secret = rtEnableTwoFactor($owner);
    $raw = rtRaw($company);
    $onboarding = app(ZatcaOnboarding::class);

    foreach ([null, '', '000000'] as $code) {
        expect(fn () => $onboarding->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, $code))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('retire_two_factor_code'));
    }
    expect(rtRaw($company))->toBe($raw);

    $onboarding->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, (new Google2FA)->getCurrentOtp($secret));

    $log = AccountingAuditLog::query()->withoutGlobalScopes()->where('company_id', $company->id)
        ->where('action', AuditAction::ZatcaProductionDeviceRetired->value)->sole();
    expect($log->payload['verified_by'])->toBe('password_and_two_factor')
        ->and(ZatcaCompanySettings::for($company->fresh())->all()['retired_devices'][0]['verified_by'])->toBe('password_and_two_factor');
});

it('refuses a two-factor code that was already used', function () {
    $first = rtCompany();
    $second = rtCompany('300000000000023', 'EGS-2');
    $owner = rtMember($first);
    rtMember($second, user: $owner);
    $secret = rtEnableTwoFactor($owner);
    $code = (new Google2FA)->getCurrentOtp($secret);
    $raw = rtRaw($second);

    app(ZatcaOnboarding::class)->retireProductionDevice($first, $owner, '300000000000003', RT_REASON, RT_PASSWORD, $code);

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($second, $owner->fresh(), '300000000000023', RT_REASON, RT_PASSWORD, $code))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('retire_two_factor_code'));
    expect(rtRaw($second))->toBe($raw);
});

it('fails closed when the two-factor replay record cannot be read, logging no secret', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $secret = rtEnableTwoFactor($owner);
    $code = (new Google2FA)->getCurrentOtp($secret);
    $raw = rtRaw($company);
    Log::spy();
    Cache::partialMock()->shouldReceive('get')
        ->withArgs(fn ($key) => is_string($key) && str_starts_with($key, 'fortify.2fa_timestep.'))
        ->andThrow(new RuntimeException('cache down'));

    expect(fn () => app(ZatcaOnboarding::class)->retireProductionDevice($company, $owner, '300000000000003', RT_REASON, RT_PASSWORD, $code))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('retire_two_factor_code'));

    expect(rtRaw($company))->toBe($raw);
    Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) use ($secret, $code) {
        $logged = $message.json_encode($context);

        return ($context['exception'] ?? null) === RuntimeException::class
            && ! str_contains($logged, $secret) && ! str_contains($logged, $code) && ! str_contains($logged, RT_PASSWORD);
    });
});

// 4. The settings page

it('lets only an owner retire from the page', function () {
    $company = rtCompany();
    $admin = rtMember($company, CompanyRole::Admin);
    $raw = rtRaw($company);
    $this->actingAs($admin);
    app()->instance('current_company', $company);

    Livewire::test('pages::settings.zatca', ['company' => $company])
        ->set('retire_vat_confirmation', '300000000000003')
        ->set('retire_reason', RT_REASON)
        ->set('retire_password', RT_PASSWORD)
        ->call('retireProductionDevice')
        ->assertForbidden();

    expect(rtRaw($company))->toBe($raw)
        ->and(rtAudits($company, AuditAction::ZatcaProductionDeviceStepUpFailed))->toBe(0);
});

it('enforces VAT, reason, password and two-factor on the page and clears the secrets after every attempt', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    $secret = rtEnableTwoFactor($owner);
    $raw = rtRaw($company);
    $this->actingAs($owner);
    app()->instance('current_company', $company);

    $page = Livewire::test('pages::settings.zatca', ['company' => $company])
        ->assertSeeHtml('data-test="zatca-retire-device"')
        ->assertSeeHtml('retire_two_factor_code');

    $attempt = fn (string $vat, string $reason, string $password, string $code) => $page
        ->set('retire_vat_confirmation', $vat)->set('retire_reason', $reason)
        ->set('retire_password', $password)->set('retire_two_factor_code', $code)
        ->call('retireProductionDevice');

    $attempt('300000000000004', RT_REASON, RT_PASSWORD, '')->assertSet('lastError', fn ($e) => filled($e));
    $attempt('300000000000003', 'too short', RT_PASSWORD, '')->assertSet('lastError', fn ($e) => filled($e));
    $attempt('300000000000003', RT_REASON, 'wrong-password', '')->assertHasErrors(['retire_password']);
    $attempt('300000000000003', RT_REASON, RT_PASSWORD, '')->assertHasErrors(['retire_two_factor_code']);
    $attempt('300000000000003', RT_REASON, RT_PASSWORD, '000000')->assertHasErrors(['retire_two_factor_code'])
        ->assertSet('retire_password', '')->assertSet('retire_two_factor_code', '')->assertSet('retire_vat_confirmation', '');

    expect(rtRaw($company))->toBe($raw)
        ->and(rtAudits($company, AuditAction::ZatcaProductionDeviceRetired))->toBe(0);

    $attempt('300000000000003', RT_REASON, RT_PASSWORD, (new Google2FA)->getCurrentOtp($secret))
        ->assertHasNoErrors()
        ->assertSet('lastSuccess', fn ($s) => filled($s))
        ->assertSet('retire_password', '')
        ->assertSet('retire_two_factor_code', '');

    $log = AccountingAuditLog::query()->withoutGlobalScopes()->where('company_id', $company->id)
        ->where('action', AuditAction::ZatcaProductionDeviceRetired->value)->sole();
    expect($log->payload['user_id'])->toBe($owner->id)
        ->and($log->payload['reason'])->toBe(RT_REASON)
        ->and($log->payload['verified_by'])->toBe('password_and_two_factor')
        ->and(ZatcaCompanySettings::for($company->fresh())->hasProtectedIdentity())->toBeFalse();
});

it('shows an outstanding-document refusal on the page without retiring', function () {
    $company = rtCompany();
    $owner = rtMember($company);
    chainTestInvoice($company, 'RT-PAGE-FLIGHT');
    $raw = rtRaw($company);
    $this->actingAs($owner);
    app()->instance('current_company', $company);

    Livewire::test('pages::settings.zatca', ['company' => $company])
        ->set('retire_vat_confirmation', '300000000000003')
        ->set('retire_reason', RT_REASON)
        ->set('retire_password', RT_PASSWORD)
        ->call('retireProductionDevice')
        ->assertSet('lastError', fn ($e) => filled($e));

    expect(rtRaw($company))->toBe($raw);
});
