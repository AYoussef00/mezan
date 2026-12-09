<?php

use App\Actions\Users\ImpersonateUser;
use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Models\SecurityLog;
use App\Models\User;
use App\Support\Auth\Impersonation;

beforeEach(function () {
    $this->admin = User::factory()->siteAdmin()->create(['email' => 'admin@example.com']);
    $this->company = $this->admin->currentCompany;
    $this->member = User::factory()->create(['email' => 'member@example.com']);
    $this->company->members()->attach($this->member, ['role' => CompanyRole::Accountant->value]);
});

it('starts and stops impersonation for a site admin', function () {
    $this->actingAs($this->admin);

    app(ImpersonateUser::class)->start($this->admin, $this->member, $this->company);

    expect(auth()->id())->toBe($this->member->id)
        ->and(Impersonation::actorId())->toBe($this->admin->id);

    expect(SecurityLog::query()->where('event', SecurityEvent::UserImpersonationStarted->value)->exists())->toBeTrue();

    app(ImpersonateUser::class)->stop();

    expect(auth()->id())->toBe($this->admin->id)
        ->and(Impersonation::isActive())->toBeFalse();

    expect(SecurityLog::query()->where('event', SecurityEvent::UserImpersonationStopped->value)->exists())->toBeTrue();
});

it('blocks non-admins from starting impersonation', function () {
    $this->actingAs($this->member);

    expect(fn () => app(ImpersonateUser::class)->start($this->member, $this->admin, $this->company))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('blocks impersonating another site admin', function () {
    $otherAdmin = User::factory()->siteAdmin()->create();
    $this->actingAs($this->admin);

    expect(fn () => app(ImpersonateUser::class)->start($this->admin, $otherAdmin))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});
