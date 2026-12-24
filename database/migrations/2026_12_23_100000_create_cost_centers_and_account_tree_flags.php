<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->boolean('is_group')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('is_group')->default(false)->after('parent_id');
            $table->boolean('requires_cost_center')->default(false)->after('is_group');
            $table->foreignId('default_cost_center_id')->nullable()->after('requires_cost_center')
                ->constrained('cost_centers')->nullOnDelete();
            $table->boolean('is_frozen')->default(false)->after('is_active');
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->after('location_id')
                ->constrained('cost_centers')->nullOnDelete();
        });

        // Every account that already has sub-accounts becomes a group account:
        // posting to it was already refused, so nothing about the ledger changes.
        DB::table('accounts')
            ->whereNotNull('parent_id')
            ->distinct()
            ->pluck('parent_id')
            ->chunk(500)
            ->each(fn ($ids) => DB::table('accounts')->whereIn('id', $ids->all())->update(['is_group' => true]));
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_center_id');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_cost_center_id');
            $table->dropColumn(['is_group', 'requires_cost_center', 'is_frozen']);
        });

        Schema::dropIfExists('cost_centers');
    }
};
