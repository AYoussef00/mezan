<?php

namespace Database\Seeders;

use App\Actions\Companies\CreateCompany;
use App\Enums\Country;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use Illuminate\Database\Seeder;

/**
 * Platform admin.
 *
 *   Email:    admin@gmail.com
 *   Password: password123098
 *
 *   php artisan db:seed --class=AdminUserSeeder
 *
 * Re-running resets that password and keeps site_admin on.
 */
class AdminUserSeeder extends Seeder
{
    public const EMAIL = 'admin@gmail.com';

    public const PASSWORD = 'password123098';

    public function run(): void
    {
        $user = User::query()->firstOrNew(['email' => self::EMAIL]);
        $user->fill([
            'name' => 'Admin',
            'password' => self::PASSWORD,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);
        $user->forceFill([
            'site_admin' => true,
            'platform_owner' => true,
        ])->save();

        app(LegalDocuments::class)->record($user, ['terms', 'privacy']);

        if ($user->companies()->doesntExist()) {
            app(CreateCompany::class)->handle(
                user: $user,
                name: $user->name."'s Company",
                isPersonal: true,
                country: Country::SaudiArabia,
            );
        }

        $this->command?->info('Site admin ready: '.self::EMAIL.' / '.self::PASSWORD);
    }
}
