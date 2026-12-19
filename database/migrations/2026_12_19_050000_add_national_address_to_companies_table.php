<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('address_building_number', 20)->nullable()->after('address_line2');
            $table->string('address_street_name')->nullable()->after('address_building_number');
            $table->string('address_district')->nullable()->after('address_street_name');
            $table->string('address_additional_number', 20)->nullable()->after('address_district');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn([
                'address_building_number',
                'address_street_name',
                'address_district',
                'address_additional_number',
            ]);
        });
    }
};
