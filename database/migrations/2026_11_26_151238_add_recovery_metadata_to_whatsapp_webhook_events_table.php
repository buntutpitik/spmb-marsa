<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_webhook_events', function (Blueprint $table) {
            $table->unsignedInteger('recovery_attempt_count')->default(0);
            $table->timestamp('recovery_last_attempt_at')->nullable();

            $table->index(['processed_at', 'recovery_last_attempt_at'], 'wa_events_recovery_index');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_webhook_events', function (Blueprint $table) {
            $table->dropIndex('wa_events_recovery_index');
            $table->dropColumn(['recovery_attempt_count', 'recovery_last_attempt_at']);
        });
    }
};
