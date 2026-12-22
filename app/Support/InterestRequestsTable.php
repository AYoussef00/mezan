<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schema for public marketing interest leads.
 *
 * Production deploys sometimes ship the form before `php artisan migrate`
 * has run. The store endpoint calls {@see ensureExists()} so the first
 * submission still succeeds instead of returning a generic 500.
 */
final class InterestRequestsTable
{
    public static function ensureExists(): void
    {
        if (Schema::hasTable('interest_requests')) {
            return;
        }

        self::create();
    }

    public static function create(): void
    {
        Schema::create('interest_requests', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('company_name');
            $table->string('phone', 32);
            $table->string('email');
            $table->string('activity');
            $table->string('team_size')->nullable();
            $table->json('needs')->nullable();
            $table->json('details')->nullable();
            $table->json('attribution')->nullable();
            $table->string('status')->default('new');
            $table->string('source', 60)->default('website');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('created_at');
            $table->index(['source', 'created_at']);
        });
    }
}
