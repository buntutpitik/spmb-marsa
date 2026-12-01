<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappMigrationLifecycleTest extends TestCase
{
    use SafeDatabaseMigrations;

    private function migrations(): array
    {
        return [
            require database_path('migrations/2026_11_26_130335_add_delivery_status_to_whatsapp_logs_table.php'),
            require database_path('migrations/2026_11_26_130444_create_whatsapp_webhook_events_table.php'),
            require database_path('migrations/2026_11_26_151238_add_recovery_metadata_to_whatsapp_webhook_events_table.php'),
            require database_path('migrations/2026_11_26_155108_add_outbound_guard_to_whatsapp_logs_table.php'),
        ];
    }

    public function test_whatsapp_migrations_can_rollback_and_reapply_in_order(): void
    {
        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertDatabaseCount('whatsapp_logs', 0);
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);

        $migrations = $this->migrations();
        $logsBefore = (array) DB::selectOne('SHOW CREATE TABLE whatsapp_logs');
        $eventsBefore = (array) DB::selectOne('SHOW CREATE TABLE whatsapp_webhook_events');
        $historyBefore = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        $migrations[3]->down();
        foreach (['outbound_state', 'outbound_started_at', 'outbound_retryable'] as $column) {
            $this->assertFalse(Schema::hasColumn('whatsapp_logs', $column));
        }
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'delivery_status'));

        $migrations[2]->down();
        $this->assertFalse(Schema::hasColumn('whatsapp_webhook_events', 'recovery_attempt_count'));
        $this->assertFalse(Schema::hasColumn('whatsapp_webhook_events', 'recovery_last_attempt_at'));
        $this->assertTrue(Schema::hasTable('whatsapp_webhook_events'));

        $migrations[1]->down();
        $this->assertFalse(Schema::hasTable('whatsapp_webhook_events'));

        $migrations[0]->down();
        $this->assertFalse(Schema::hasColumn('whatsapp_logs', 'delivery_status'));
        $this->assertFalse(Schema::hasColumn('whatsapp_logs', 'delivery_updated_at'));
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'reenrollment_payment_id'));
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'legacy_message_key'));
        $this->assertContains('wa_logs_payment_message_unique', array_column(Schema::getIndexes('whatsapp_logs'), 'name'));

        $migrations[0]->up();
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'delivery_status'));
        $migrations[1]->up();
        $this->assertTrue(Schema::hasTable('whatsapp_webhook_events'));
        $migrations[2]->up();
        $this->assertTrue(Schema::hasColumn('whatsapp_webhook_events', 'recovery_attempt_count'));
        $migrations[3]->up();
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'outbound_state'));

        $this->assertSame($logsBefore, (array) DB::selectOne('SHOW CREATE TABLE whatsapp_logs'));
        $this->assertSame($eventsBefore, (array) DB::selectOne('SHOW CREATE TABLE whatsapp_webhook_events'));
        $this->assertSame($historyBefore, DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertDatabaseCount('whatsapp_logs', 0);
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    private function tableDefinitions(): array
    {
        $definitions = [];
        $tables = DB::select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ? ORDER BY TABLE_NAME', ['BASE TABLE'], false);
        foreach ($tables as $table) {
            $name = $table->name;
            $quoted = DB::connection()->getQueryGrammar()->wrapTable($name);
            $definitions[$name] = (array) DB::selectOne('SHOW CREATE TABLE ' . $quoted);
        }
        ksort($definitions);
        return $definitions;
    }

    public function test_full_migration_reset_and_reapply(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame('3308', (string) config('database.connections.mysql.port'));
        $this->assertSame('ppdb_v2_test', config('database.connections.mysql.database'));
        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertDatabaseCount('whatsapp_logs', 0);
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);

        $definitionsBefore = $this->tableDefinitions();
        $historyBefore = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
        $this->assertNotEmpty($historyBefore);

        $this->artisan('migrate:reset', ['--force' => true])->assertExitCode(0);
        $this->assertDatabaseCount('migrations', 0);
        $this->assertFalse(Schema::hasTable('whatsapp_logs'));
        $this->assertFalse(Schema::hasTable('whatsapp_webhook_events'));
        $this->assertFalse(Schema::hasTable('registrations'));
        $this->assertFalse(Schema::hasTable('reenrollment_payments'));

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->assertSame($historyBefore, DB::table('migrations')->orderBy('migration')->pluck('migration')->all());
        $definitionsAfter = $this->tableDefinitions();
        foreach ([$definitionsBefore, $definitionsAfter] as $definitions) {
            $this->assertArrayHasKey('migrations', $definitions);
        }
        unset($definitionsBefore['migrations'], $definitionsAfter['migrations']);
        $this->assertSame($definitionsBefore, $definitionsAfter);
        $this->assertDatabaseCount('whatsapp_logs', 0);
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    public function test_whatsapp_physical_schema_contract(): void
    {
        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $runtime = DB::selectOne('SELECT @@session.foreign_key_checks AS fk_checks, @@session.sql_mode AS sql_mode', [], false);
        $this->assertSame(1, (int) $runtime->fk_checks);
        $this->assertContains('STRICT_TRANS_TABLES', explode(',', $runtime->sql_mode));

        $tables = DB::select('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?)', ['whatsapp_logs', 'whatsapp_webhook_events', 'reenrollment_payments'], false);
        $this->assertCount(3, $tables);
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $table->ENGINE);
            $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
        }

        $expected = [
            'whatsapp_logs' => [
                'PRIMARY' => [0, ['id']],
                'wa_logs_legacy_message_unique' => [0, ['registration_id', 'legacy_message_key']],
                'wa_logs_payment_message_unique' => [0, ['reenrollment_payment_id', 'message_type']],
                'wa_logs_provider_message_id_index' => [1, ['provider_message_id']],
                'whatsapp_logs_registration_created_index' => [1, ['registration_id', 'created_at']],
                'whatsapp_logs_status_created_index' => [1, ['status', 'created_at']],
                'whatsapp_logs_phone_created_index' => [1, ['phone', 'created_at']],
                'whatsapp_logs_provider_status_index' => [1, ['provider', 'status']],
            ],
            'whatsapp_webhook_events' => [
                'PRIMARY' => [0, ['id']],
                'whatsapp_webhook_events_event_hash_unique' => [0, ['event_hash']],
                'wa_events_message_id_index' => [1, ['provider_message_id']],
                'wa_events_log_time_index' => [1, ['whatsapp_log_id', 'event_at']],
                'wa_events_processing_index' => [1, ['processed_at', 'created_at']],
                'wa_events_recovery_index' => [1, ['processed_at', 'recovery_last_attempt_at']],
            ],
        ];
        foreach ($expected as $table => $indexes) {
            $rows = collect(DB::select('SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table], false))->groupBy('INDEX_NAME');
            foreach ($indexes as $name => [$nonUnique, $columns]) {
                $this->assertTrue($rows->has($name), $name);
                $parts = $rows->get($name);
                $this->assertSame($columns, $parts->pluck('COLUMN_NAME')->all());
                foreach ($parts as $part) {
                    $this->assertSame($nonUnique, (int) $part->NON_UNIQUE);
                    $this->assertSame('BTREE', $part->INDEX_TYPE);
                    $this->assertNull($part->SUB_PART);
                }
            }
        }

        $foreignKeys = collect(DB::select('SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)', ['whatsapp_logs', 'whatsapp_webhook_events'], false))->keyBy('CONSTRAINT_NAME');
        $expectedKeys = [
            'whatsapp_logs_reenrollment_payment_id_foreign' => ['reenrollment_payments', 'RESTRICT'],
            'whatsapp_logs_registration_id_foreign' => ['registrations', 'SET NULL'],
            'whatsapp_webhook_events_whatsapp_log_id_foreign' => ['whatsapp_logs', 'SET NULL'],
        ];
        foreach ($expectedKeys as $name => [$parent, $deleteRule]) {
            $this->assertTrue($foreignKeys->has($name), $name);
            $key = $foreignKeys->get($name);
            $this->assertSame($parent, $key->REFERENCED_TABLE_NAME);
            $this->assertSame('RESTRICT', $key->UPDATE_RULE);
            $this->assertSame($deleteRule, $key->DELETE_RULE);
        }
    }
}
