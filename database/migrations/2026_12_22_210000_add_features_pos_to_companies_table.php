<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('features_pos')->default(false)->after('features_fundraising');
        });

        DB::table('companies')
            ->whereIn('industry', ['restaurant', 'retail'])
            ->update(['features_pos' => true]);

        if (Schema::hasTable('pos_registers')) {
            $companyIdsWithRegisters = DB::table('pos_registers')->distinct()->pluck('company_id');
            if ($companyIdsWithRegisters->isNotEmpty()) {
                DB::table('companies')
                    ->whereIn('id', $companyIdsWithRegisters)
                    ->update(['features_pos' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('features_pos');
        });
    }
};
