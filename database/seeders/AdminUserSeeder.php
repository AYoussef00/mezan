<?php

namespace Database\Seeders;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use Illuminate\Database\Seeder;

/**
 * Local/QA platform admin.
 *
 *   Email:    admin@gmail.com
 *   Password: password123098
 *
 *   php artisan db:seed --class=AdminUserSeeder
 *
 * Re-running resets that password and keeps site_admin on. Refuses production:
 * there the first registered user becomes the site admin instead.
 */
class AdminUserSeeder extends Seeder
{
    public const EMAIL = 'admin@gmail.com';

    public const PASSWORD = 'password123098';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException(
                'AdminUserSeeder must not run in production — it seeds a known-credential site admin.'
            );
        }

        $user = User::query()->firstOrNew(['email' => self::EMAIL]);
        $user->fill([
            'name' => 'Admin',
            'password' => self::PASSWORD,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);
        $user->forceFill(['site_admin' => true])->save();

        app(LegalDocuments::class)->record($user, ['terms', 'privacy']);

        if ($user->companies()->doesntExist()) {
            $company = Company::factory()->personal()->create([
                'name' => $user->name."'s Company",
            ]);

            $company->members()->attach($user, [
                'role' => CompanyRole::Owner->value,
            ]);

            $user->switchCompany($company);
        }

        $this->command?->info('Site admin ready: '.self::EMAIL.' / '.self::PASSWORD);
    }
}
