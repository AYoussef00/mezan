<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Refuse in production — this seeds a known-credential site admin.
        if (app()->environment('production')) {
            throw new \RuntimeException(
                'DatabaseSeeder must not run in production — it seeds a known-credential site admin.'
            );
        }

        $this->call(AdminUserSeeder::class);
    }
}
