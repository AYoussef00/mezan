<?php

use App\Enums\CompanyRole;
use App\Hr\Support\HrGateway;
use App\Models\Company;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['features_hr' => true]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    config(['hr.enabled' => true, 'hr.fail_soft' => true]);
});

it('returns the callback result through the gateway', function () {
    $result = app(HrGateway::class)->call(fn () => 'ok', 'fallback');

    expect($result)->toBe('ok');
});

it('swallows exceptions and returns the fallback when fail-soft is on', function () {
    $result = app(HrGateway::class)->call(function () {
        throw new RuntimeException('hr boom');
    }, 'safe');

    expect($result)->toBe('safe');
});

it('re-throws when fail-soft is disabled', function () {
    config(['hr.fail_soft' => false]);

    expect(fn () => app(HrGateway::class)->call(function () {
        throw new RuntimeException('hr boom');
    }, 'safe'))->toThrow(RuntimeException::class, 'hr boom');
});

it('does not enter HR when the module master switch is off', function () {
    config(['hr.enabled' => false]);

    $called = false;
    $result = app(HrGateway::class)->call(function () use (&$called) {
        $called = true;

        return 'hit';
    }, 'skipped');

    expect($called)->toBeFalse()
        ->and($result)->toBe('skipped')
        ->and($this->company->fresh()->usesHr())->toBeFalse();
});

it('404s HR pages when the company feature flag is off', function () {
    $this->company->update(['features_hr' => false]);

    $this->get(route('hr.index', $this->company))->assertNotFound();
});

it('renders the HR overview when enabled', function () {
    $this->get(route('hr.index', $this->company))
        ->assertOk()
        ->assertSee('Human Resources');
});

it('keeps core sales pages reachable with the HR provider registered', function () {
    expect(class_exists(HrGateway::class))->toBeTrue();

    $this->get(route('invoices.index', $this->company))->assertOk();
});
