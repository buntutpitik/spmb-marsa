<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsappWebhookMigrationRollbackTest extends TestCase
{
    public function test_webhook_migrations_can_be_rolled_back_and_reapplied(): void
    {
        $originalConnection = DB::getDefaultConnection();
        config(['database.connections.webhook_rollback' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        DB::setDefaultConnection('webhook_rollback');
        Schema::clearResolvedInstances();

        try {
            Schema::create('whatsapp_logs', function (Blueprint $table) {
                $table->id();
                $table->string('phone', 30);
                $table->string('status', 20)->default('PENDING');
                $table->string('provider_message_id', 150)->nullable();
                $table->timestamps();
            });

            $logId = DB::table('whatsapp_logs')->insertGetId([
                'phone' => '6281234567890',
                'status' => 'SUCCESS',
                'provider_message_id' => 'wamid.rollback-test',
            ]);

            $delivery = require database_path('migrations/2026_11_26_130335_add_delivery_status_to_whatsapp_logs_table.php');
            $events = require database_path('migrations/2026_11_26_130444_create_whatsapp_webhook_events_table.php');

            $columns = [
                'delivery_status',
                'delivery_sent_at',
                'delivered_at',
                'read_at',
                'delivery_failed_at',
                'delivery_error_code',
                'delivery_error_message',
                'delivery_updated_at',
            ];

            $delivery->up();
            $events->up();

            $this->assertTrue(Schema::hasColumns('whatsapp_logs', $columns));
            $this->assertTrue(Schema::hasTable('whatsapp_webhook_events'));
            $this->assertTrue(Schema::hasIndex('whatsapp_logs', 'wa_logs_provider_message_id_index'));

            $events->down();
            $delivery->down();

            $this->assertFalse(Schema::hasTable('whatsapp_webhook_events'));
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn('whatsapp_logs', $column));
            }
            $this->assertFalse(Schema::hasIndex('whatsapp_logs', 'wa_logs_provider_message_id_index'));
            $this->assertTrue(Schema::hasColumns('whatsapp_logs', [
                'id', 'phone', 'status', 'provider_message_id', 'created_at', 'updated_at',
            ]));

            $log = DB::table('whatsapp_logs')->find($logId);
            $this->assertNotNull($log);
            $this->assertSame('SUCCESS', $log->status);
            $this->assertSame('wamid.rollback-test', $log->provider_message_id);

            $delivery->up();
            $events->up();

            $this->assertTrue(Schema::hasColumns('whatsapp_logs', $columns));
            $this->assertTrue(Schema::hasTable('whatsapp_webhook_events'));
            $this->assertTrue(Schema::hasIndex('whatsapp_logs', 'wa_logs_provider_message_id_index'));
            $this->assertSame(1, DB::table('whatsapp_logs')->count());
        } finally {
            DB::setDefaultConnection($originalConnection);
            Schema::clearResolvedInstances();
            DB::purge('webhook_rollback');
        }
    }

    public function test_recovery_migration_can_be_rolled_back_and_reapplied(): void
    {
        $originalConnection = DB::getDefaultConnection();
        config(['database.connections.recovery_rollback' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        DB::setDefaultConnection('recovery_rollback');
        Schema::clearResolvedInstances();

        try {
            Schema::create('whatsapp_logs', function (Blueprint $table) {
                $table->id();
            });

            $events = require database_path('migrations/2026_11_26_130444_create_whatsapp_webhook_events_table.php');
            $recovery = require database_path('migrations/2026_11_26_151238_add_recovery_metadata_to_whatsapp_webhook_events_table.php');
            $events->up();

            $logId = DB::table('whatsapp_logs')->insertGetId(['id' => 1]);
            $eventHash = hash('sha256', 'recovery-rollback-test');
            $eventId = DB::table('whatsapp_webhook_events')->insertGetId([
                'whatsapp_log_id' => $logId,
                'event_hash' => $eventHash,
                'provider_message_id' => 'wamid.recovery-rollback',
                'phone_number_id' => '123456789',
                'event_type' => 'status',
                'delivery_status' => 'DELIVERED',
            ]);

            $recovery->up();

            $this->assertTrue(Schema::hasColumns('whatsapp_webhook_events', [
                'recovery_attempt_count', 'recovery_last_attempt_at',
            ]));
            $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_recovery_index'));
            $event = DB::table('whatsapp_webhook_events')->find($eventId);
            $this->assertSame(0, (int) $event->recovery_attempt_count);
            $this->assertNull($event->recovery_last_attempt_at);

            DB::table('whatsapp_webhook_events')->where('id', $eventId)->update([
                'recovery_attempt_count' => 5,
                'recovery_last_attempt_at' => now(),
            ]);

            $recovery->down();

            $this->assertFalse(Schema::hasColumn('whatsapp_webhook_events', 'recovery_attempt_count'));
            $this->assertFalse(Schema::hasColumn('whatsapp_webhook_events', 'recovery_last_attempt_at'));
            $this->assertFalse(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_recovery_index'));
            $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_message_id_index'));
            $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_log_time_index'));
            $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_processing_index'));

            $event = DB::table('whatsapp_webhook_events')->find($eventId);
            $this->assertNotNull($event);
            $this->assertSame($logId, (int) $event->whatsapp_log_id);
            $this->assertSame($eventHash, $event->event_hash);
            $this->assertSame('wamid.recovery-rollback', $event->provider_message_id);
            $this->assertSame('DELIVERED', $event->delivery_status);

            $recovery->up();

            $this->assertTrue(Schema::hasColumns('whatsapp_webhook_events', [
                'recovery_attempt_count', 'recovery_last_attempt_at',
            ]));
            $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_recovery_index'));
            $event = DB::table('whatsapp_webhook_events')->find($eventId);
            $this->assertSame(0, (int) $event->recovery_attempt_count);
            $this->assertNull($event->recovery_last_attempt_at);
            $this->assertSame($eventHash, $event->event_hash);
            $this->assertSame(1, DB::table('whatsapp_webhook_events')->count());
            $this->assertSame(1, DB::table('whatsapp_logs')->count());
        } finally {
            DB::setDefaultConnection($originalConnection);
            Schema::clearResolvedInstances();
            DB::purge('recovery_rollback');
        }
    }
}
