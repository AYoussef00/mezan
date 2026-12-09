<?php

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoCompanySeeder;
use Illuminate\Support\Facades\App;

/**
 * AdminUserSeeder creates an `admin@gmail.com` platform site admin and is
 * allowed in production so a fresh server can be bootstrapped with
 * `php artisan db:seed`. DemoCompanySeeder still refuses production.
 */
it('seeds the site admin when DatabaseSeeder runs in production', function () {
    App::detectEnvironment(fn () => 'production');

    (new DatabaseSeeder)->run();

    $admin = User::query()->where('email', AdminUserSeeder::EMAIL)->first();

    expect($admin)->not->toBeNull()
        ->and($admin->site_admin)->toBeTrue();
});

it('seeds the site admin when AdminUserSeeder runs in production', function () {
    App::detectEnvironment(fn () => 'production');

    (new AdminUserSeeder)->run();

    expect(User::query()->where('email', AdminUserSeeder::EMAIL)->value('site_admin'))->toBeTrue();
});

it('refuses to run DemoCompanySeeder in production', function () {
    App::detectEnvironment(fn () => 'production');

    expect(fn () => (new DemoCompanySeeder)->run())
        ->toThrow(RuntimeException::class, 'must not run in production');
});

it('seeds the demo site admin outside production', function () {
    // Sanity: the guard only blocks production, dev/QA seeding still works.
    expect(App::environment('production'))->toBeFalse();

    (new DatabaseSeeder)->run();

    $admin = User::query()->where('email', AdminUserSeeder::EMAIL)->first();
    expect($admin)->not->toBeNull()
        ->and($admin->site_admin)->toBeTrue();
});
