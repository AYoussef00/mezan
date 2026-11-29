<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Leads from the public marketing interest form. Platform-level (not
        // company-scoped): Site Admins triage them from /admin/requests.
        Schema::create('interest_requests', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('company_name');
            $table->string('phone', 32);
            $table->string('email');
            $table->string('activity');
            $table->string('team_size');
            $table->json('needs');
            // new | reviewed | closed
            $table->string('status')->default('new');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_requests');
    }
};
