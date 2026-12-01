<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->string('outbound_state', 30)->nullable();
            $table->timestamp('outbound_started_at')->nullable();
            $table->boolean('outbound_retryable')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->dropColumn([
                'outbound_state',
                'outbound_started_at',
                'outbound_retryable',
            ]);
        });
    }
};
