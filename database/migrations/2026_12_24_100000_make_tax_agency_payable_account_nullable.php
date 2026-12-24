<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A company may start with an empty chart, so a tax agency can exist before
     * its payable account does; the account is attached on its first posting.
     */
    public function up(): void
    {
        Schema::table('tax_agencies', function (Blueprint $table) {
            $table->foreignId('payable_account_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tax_agencies', function (Blueprint $table) {
            $table->foreignId('payable_account_id')->nullable(false)->change();
        });
    }
};
