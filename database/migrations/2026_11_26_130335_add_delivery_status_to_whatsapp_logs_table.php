<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->string('delivery_status', 20)->nullable();
            $table->timestamp('delivery_sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('delivery_failed_at')->nullable();
            $table->string('delivery_error_code', 30)->nullable();
            $table->text('delivery_error_message')->nullable();
            $table->timestamp('delivery_updated_at')->nullable();

            $table->index('provider_message_id', 'wa_logs_provider_message_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->dropIndex('wa_logs_provider_message_id_index');

            $table->dropColumn([
                'delivery_status',
                'delivery_sent_at',
                'delivered_at',
                'read_at',
                'delivery_failed_at',
                'delivery_error_code',
                'delivery_error_message',
                'delivery_updated_at',
            ]);
        });
    }
};
