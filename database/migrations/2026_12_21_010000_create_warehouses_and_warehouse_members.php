<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name');
            $table->enum('kind', ['physical', 'transit', 'quarantine'])->default('physical');
            $table->boolean('is_active')->default(true);
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->text('address')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'id']);
            $table->index(['company_id', 'kind', 'is_active']);
        });

        Schema::create('warehouse_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('warehouse_id');
            $table->foreignId('user_id');
            foreach (['view', 'issue', 'receive', 'approve', 'count', 'cost', 'manage'] as $ability) {
                $table->boolean('can_'.$ability)->default(false);
            }
            $table->timestamps();

            // Both ends must belong to the same company. Leaving a company revokes its grants.
            $table->unique(['company_id', 'user_id', 'warehouse_id']);
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])
                ->on('company_members')->cascadeOnDelete();
            $table->foreign(['company_id', 'warehouse_id'])->references(['company_id', 'id'])
                ->on('warehouses')->cascadeOnDelete();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('default_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
        });

        DB::table('companies')->select('id')->chunkById(250, function ($companies) {
            $now = now();
            foreach ($companies as $company) {
                $defaults = ['company_id' => $company->id, 'created_at' => $now, 'updated_at' => $now];
                $main = DB::table('warehouses')->insertGetId($defaults + [
                    'code' => 'MAIN', 'name' => 'Main warehouse', 'kind' => 'physical',
                ]);
                DB::table('warehouses')->insert($defaults + [
                    'code' => 'TRANSIT', 'name' => 'In transit', 'kind' => 'transit',
                ]);
                DB::table('companies')->where('id', $company->id)->update(['default_warehouse_id' => $main]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_warehouse_id');
        });
        Schema::dropIfExists('warehouse_members');
        Schema::dropIfExists('warehouses');
    }
};
