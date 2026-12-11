<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('billing_district')->nullable()->after('billing_city');
            $table->string('billing_street_name')->nullable()->after('billing_district');
            $table->string('billing_additional_street')->nullable()->after('billing_street_name');
            $table->string('billing_building_number', 20)->nullable()->after('billing_additional_street');
            $table->string('billing_additional_number', 20)->nullable()->after('billing_building_number');

            $table->string('ccr_number', 50)->nullable()->after('tax_number');
            $table->unsignedSmallInteger('credit_days')->nullable()->after('credit_limit_cents');
            $table->bigInteger('security_amount_cents')->nullable()->after('credit_days');
            $table->decimal('discount_limit_percent', 5, 2)->nullable()->after('security_amount_cents');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn([
                'billing_district',
                'billing_street_name',
                'billing_additional_street',
                'billing_building_number',
                'billing_additional_number',
                'ccr_number',
                'credit_days',
                'security_amount_cents',
                'discount_limit_percent',
            ]);
        });
    }
};
