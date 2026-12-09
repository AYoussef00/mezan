<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // Opt-in: HR is a bounded module; defaults off so existing tenants
            // are unchanged until they enable it deliberately.
            $table->boolean('features_hr')->default(false)->after('features_employees');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('features_hr');
        });
    }
};
