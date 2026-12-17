<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historical migration kept so environments that already ran it stay consistent.
 * WhatsApp agent support was removed; tables are dropped by a later migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_channels')) {
            return;
        }

        Schema::create('whatsapp_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('phone_number_id')->nullable()->unique();
            $table->string('display_phone')->nullable();
            $table->text('access_token')->nullable();
            $table->text('app_secret')->nullable();
            $table->string('verify_token', 128)->nullable();
            $table->string('mode', 24)->default('read_only');
            $table->unsignedInteger('daily_limit')->default(100);
            $table->string('status', 24)->default('not_configured');
            $table->timestamp('last_verified_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('wa_id', 64);
            $table->json('history')->nullable();
            $table->string('last_provider_message_id', 128)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'wa_id']);
            $table->index(['expires_at', 'last_message_at']);
        });

        Schema::create('whatsapp_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('wa_id', 64)->nullable();
            $table->string('provider_message_id', 128)->nullable();
            $table->string('event_type', 32);
            $table->boolean('accepted')->default(false);
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'provider_message_id']);
            $table->index(['event_type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_events');
        Schema::dropIfExists('whatsapp_conversations');
        Schema::dropIfExists('whatsapp_channels');
    }
};
