<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->text('verify_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->string('verify_token', 128)->nullable()->change();
        });
    }
};
