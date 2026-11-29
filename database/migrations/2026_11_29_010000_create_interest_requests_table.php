<?php

use App\Support\InterestRequestsTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        InterestRequestsTable::ensureExists();
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_requests');
    }
};
