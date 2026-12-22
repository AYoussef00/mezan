<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->decimal('factor', 14, 4);
            $table->boolean('is_base')->default(false);
            $table->timestamps();
            $table->unique(['item_id', 'name']);
            $table->unique(['company_id', 'item_id', 'id']);
        });

        Schema::create('item_barcodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('item_id')->index();
            $table->foreignId('item_unit_id');
            $table->string('code', 48);
            $table->string('type', 16);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
            $table->foreign(['company_id', 'item_id', 'item_unit_id'], 'item_barcodes_unit_fk')
                ->references(['company_id', 'item_id', 'id'])->on('item_units')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_barcodes');
        Schema::dropIfExists('item_units');
    }
};
