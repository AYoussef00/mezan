<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_members', function (Blueprint $table) {
            // Site-admin sidebar allowlist. Null = no extra restriction beyond role.
            // When set, only these Section values appear (and are reachable) for
            // this membership — even for Owner/Admin presets.
            $table->json('allowed_sections')->nullable()->after('sections');
        });
    }

    public function down(): void
    {
        Schema::table('company_members', function (Blueprint $table) {
            $table->dropColumn('allowed_sections');
        });
    }
};
