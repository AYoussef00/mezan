<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visits', function (Blueprint $table) {
            $table->id();
            $table->timestamp('visited_at');
            $table->string('path', 191);
            $table->string('page_slug', 64);
            $table->string('locale', 8)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->boolean('is_local')->default(false);
            $table->char('visitor_hash', 64);
            $table->timestamps();

            $table->index('visited_at');
            $table->index(['page_slug', 'visited_at']);
            $table->index(['country_code', 'visited_at']);
            $table->index('visitor_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_visits');
    }
};
