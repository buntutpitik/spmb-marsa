<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_log_id')->nullable()->constrained('whatsapp_logs')->nullOnDelete();
            $table->string('event_hash', 64)->unique();
            $table->string('provider_message_id', 150);
            $table->string('phone_number_id', 50);
            $table->string('event_type', 50);
            $table->string('delivery_status', 20)->nullable();
            $table->timestamp('event_at')->nullable();
            $table->string('error_code', 30)->nullable();
            $table->text('error_message')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index('provider_message_id', 'wa_events_message_id_index');
            $table->index(['whatsapp_log_id', 'event_at'], 'wa_events_log_time_index');
            $table->index(['processed_at', 'created_at'], 'wa_events_processing_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_webhook_events');
    }
};
