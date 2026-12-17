<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('whatsapp_events');
        Schema::dropIfExists('whatsapp_conversations');
        Schema::dropIfExists('whatsapp_channels');
    }

    public function down(): void
    {
        // WhatsApp agent support was removed; do not recreate.
    }
};
