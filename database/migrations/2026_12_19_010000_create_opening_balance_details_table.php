<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Separate from document tables: a draft cannot be independently posted,
        // settled, cleared or included in reports by a normal document workflow.
        Schema::create('opening_balance_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opening_balance_state_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->foreignId('contact_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->string('currency_code', 3)->nullable();
            $table->string('document_no', 40)->nullable();
            $table->date('item_date')->nullable();
            $table->string('payee_name')->nullable();
            $table->string('description')->nullable();
            $table->string('memo')->nullable();
            $table->timestamps();
            $table->unique(['opening_balance_state_id', 'kind', 'contact_id'], 'ob_detail_contact_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balance_details');
    }
};
