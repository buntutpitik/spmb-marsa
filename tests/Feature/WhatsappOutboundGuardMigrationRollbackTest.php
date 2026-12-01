<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsappOutboundGuardMigrationRollbackTest extends TestCase
{
    public function test_outbound_guard_migration_can_be_rolled_back_and_reapplied(): void
    {
        $originalConnection = DB::getDefaultConnection();
        config(['database.connections.outbound_guard_rollback' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        DB::purge('outbound_guard_rollback');
        DB::setDefaultConnection('outbound_guard_rollback');

        try {
            Schema::create('whatsapp_logs', function (Blueprint $table) {
                $table->id();
                $table->string('phone');
                $table->text('message');
                $table->string('provider');
                $table->string('status');
                $table->string('delivery_status')->nullable();
                $table->string('provider_message_id', 150)->nullable();
                $table->unsignedInteger('attempt_count')->default(0);
                $table->timestamps();
            });

            $historical = [
                'phone' => '081234567890',
                'message' => 'Historical WhatsApp log',
                'provider' => 'META_CLOUD',
                'status' => 'SUCCESS',
                'delivery_status' => 'DELIVERED',
                'provider_message_id' => 'wamid.guard.rollback',
                'attempt_count' => 1,
            ];

            $id = DB::table('whatsapp_logs')->insertGetId($historical);
            $historical['id'] = $id;

            $migration = require database_path('migrations/2026_11_26_155108_add_outbound_guard_to_whatsapp_logs_table.php');
            $columns = ['outbound_state', 'outbound_started_at', 'outbound_retryable'];

            $migration->up();
            $this->assertTrue(Schema::hasColumns('whatsapp_logs', $columns));
            $this->assertDatabaseHas('whatsapp_logs', $historical);

            $row = DB::table('whatsapp_logs')->where('id', $id)->first();
            foreach ($columns as $column) {
                $this->assertNull($row->{$column});
            }

            DB::table('whatsapp_logs')->where('id', $id)->update([
                'outbound_state' => 'CONFIRMED',
                'outbound_started_at' => now(),
                'outbound_retryable' => false,
            ]);
            $this->assertDatabaseHas('whatsapp_logs', [
                'id' => $id,
                'outbound_state' => 'CONFIRMED',
                'outbound_retryable' => false,
            ]);

            $migration->down();
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn('whatsapp_logs', $column));
            }
            $this->assertTrue(Schema::hasColumns('whatsapp_logs', array_keys($historical)));
            $this->assertDatabaseHas('whatsapp_logs', $historical);
            $this->assertDatabaseCount('whatsapp_logs', 1);

            $migration->up();
            $this->assertTrue(Schema::hasColumns('whatsapp_logs', $columns));
            $this->assertDatabaseHas('whatsapp_logs', $historical);
            $this->assertDatabaseCount('whatsapp_logs', 1);

            $row = DB::table('whatsapp_logs')->where('id', $id)->first();
            foreach ($columns as $column) {
                $this->assertNull($row->{$column});
            }
        } finally {
            DB::setDefaultConnection($originalConnection);
            DB::purge('outbound_guard_rollback');
        }
    }
}
