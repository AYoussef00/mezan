<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use Illuminate\Database\Seeder;

/**
 * Seeds the platform site admin used for local/bootstrap access.
 *
 *   php artisan db:seed --class=AdminUserSeeder
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'admin@gmail.com'],
            [
                'name' => 'Admin',
                'password' => 'V@ntom2121992',
                'email_verified_at' => now(),
            ],
        );

        // Keep credentials and site-admin flag correct on re-seed
        // (firstOrCreate only fills attributes on create).
        $user->forceFill([
            'name' => 'Admin',
            'password' => 'V@ntom2121992',
            'email_verified_at' => $user->email_verified_at ?? now(),
            'site_admin' => true,
        ])->save();

        $legal = app(LegalDocuments::class);
        $legal->record($user, $legal->requiring()->pluck('key')->all());
    }
}
