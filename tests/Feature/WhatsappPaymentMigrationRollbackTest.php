<?php

namespace Tests\Feature;

use App\Models\AdmissionPath;
use App\Models\Major;
use App\Models\PpdbPeriod;
use App\Models\ReenrollmentPayment;
use App\Models\Registration;
use App\Models\School;
use App\Services\WhatsappNotificationService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappPaymentMigrationRollbackTest extends TestCase
{
    use SafeDatabaseMigrations;

    private function paymentMigration(): object
    {
        return require database_path('migrations/2026_11_19_100758_add_reenrollment_payment_id_to_whatsapp_logs_table.php');
    }

    private function indexNames(): array
    {
        return array_column(Schema::getIndexes('whatsapp_logs'), 'name');
    }

    private function foreignKeyNames(): array
    {
        return array_column(Schema::getForeignKeys('whatsapp_logs'), 'name');
    }

    public function test_payment_migration_can_rollback_and_reapply_without_payment_logs(): void
    {
        $migration = $this->paymentMigration();
        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertFalse(DB::table('whatsapp_logs')->whereNotNull('reenrollment_payment_id')->exists());

        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'reenrollment_payment_id'));
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'legacy_message_key'));
        $this->assertContains('wa_logs_payment_message_unique', $this->indexNames());
        $this->assertContains('wa_logs_legacy_message_unique', $this->indexNames());
        $this->assertContains('whatsapp_logs_reenrollment_payment_id_foreign', $this->foreignKeyNames());

        $migration->down();

        $this->assertFalse(Schema::hasColumn('whatsapp_logs', 'reenrollment_payment_id'));
        $this->assertFalse(Schema::hasColumn('whatsapp_logs', 'legacy_message_key'));
        $this->assertNotContains('wa_logs_payment_message_unique', $this->indexNames());
        $this->assertNotContains('wa_logs_legacy_message_unique', $this->indexNames());
        $this->assertNotContains('whatsapp_logs_reenrollment_payment_id_foreign', $this->foreignKeyNames());
        $this->assertContains('wa_logs_registration_message_unique', $this->indexNames());

        $migration->up();

        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'reenrollment_payment_id'));
        $this->assertTrue(Schema::hasColumn('whatsapp_logs', 'legacy_message_key'));
        $this->assertContains('wa_logs_payment_message_unique', $this->indexNames());
        $this->assertContains('wa_logs_legacy_message_unique', $this->indexNames());
        $this->assertContains('whatsapp_logs_reenrollment_payment_id_foreign', $this->foreignKeyNames());
        $this->assertNotContains('wa_logs_registration_message_unique', $this->indexNames());
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    private function makeRegistration(string $status = 'REGISTERED'): Registration
    {
        $school = School::create(['name' => 'WA E2E TEST']);
        $period = PpdbPeriod::create([
            'school_id' => $school->id,
            'name' => '2027/2028',
            'year_start' => 2027,
            'year_end' => 2028,
            'status' => 'OPEN',
            'is_active' => true,
            'number_year' => 2027,
        ]);
        $path = AdmissionPath::create([
            'period_id' => $period->id,
            'name' => 'UMUM',
            'code' => 'WA-E2E',
            'is_active' => true,
        ]);
        $major = Major::create([
            'school_id' => $school->id,
            'code' => 'WAE',
            'name' => 'WA E2E MAJOR',
            'is_active' => true,
        ]);

        return Registration::create([
            'period_id' => $period->id,
            'admission_path_id' => $path->id,
            'major_id' => $major->id,
            'registration_number' => 'WA-E2E-001',
            'nik' => '3311111111999003',
            'full_name' => 'WA E2E STUDENT',
            'origin_school' => 'SMP TEST',
            'whatsapp' => '081211118888',
            'data_source' => 'ADMIN',
            'status' => $status,
            'registered_at' => now(),
            'accepted_at' => in_array($status, ['ACCEPTED', 'REENROLLED'], true) ? now() : null,
            'reenrolled_at' => $status === 'REENROLLED' ? now() : null,
        ]);
    }

    public function test_payment_migration_rejects_rollback_with_existing_payment_log(): void
    {
        config([
            'whatsapp.provider' => 'fake',
            'services.whatsapp.enabled' => true,
            'whatsapp.templates.reenrollment_payment_received' => [
                'name' => 'reenrollment_payment_received',
                'language' => 'id',
            ],
        ]);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake([]);

        $registration = $this->makeRegistration('REENROLLED');
        $payment = ReenrollmentPayment::create([
            'registration_id' => $registration->id,
            'amount' => 100000,
        ]);
        $log = app(WhatsappNotificationService::class)->queuePayment(
            $payment, 'reenrollment_payment_received', ['Test payment']
        );
        $this->assertSame($payment->id, $log->reenrollment_payment_id);
        $this->assertSame($registration->id, $log->registration_id);
        $this->assertSame('REENROLLMENT_PAYMENT_RECEIVED', $log->message_type);
        $this->assertDatabaseCount('whatsapp_logs', 1);

        $registrationBefore = $registration->fresh()->getAttributes();
        $paymentBefore = $payment->fresh()->getAttributes();
        $logBefore = $log->fresh()->getAttributes();
        $columnsBefore = Schema::getColumns('whatsapp_logs');
        $indexesBefore = Schema::getIndexes('whatsapp_logs');
        $foreignKeysBefore = Schema::getForeignKeys('whatsapp_logs');
        $schemaBefore = (array) DB::selectOne('SHOW CREATE TABLE whatsapp_logs');

        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());

        $exception = null;
        try {
            $this->paymentMigration()->down();
        } catch (\RuntimeException $caught) {
            $exception = $caught;
        }

        $this->assertNotNull($exception, 'Rollback must reject existing payment logs.');
        $this->assertSame(\RuntimeException::class, get_class($exception));
        $this->assertNotSame('', trim($exception->getMessage()));
        $this->assertSame($registrationBefore, $registration->fresh()->getAttributes());
        $this->assertSame($paymentBefore, $payment->fresh()->getAttributes());
        $this->assertSame($logBefore, $log->fresh()->getAttributes());
        $this->assertSame($columnsBefore, Schema::getColumns('whatsapp_logs'));
        $this->assertSame($indexesBefore, Schema::getIndexes('whatsapp_logs'));
        $this->assertSame($foreignKeysBefore, Schema::getForeignKeys('whatsapp_logs'));
        $this->assertSame($schemaBefore, (array) DB::selectOne('SHOW CREATE TABLE whatsapp_logs'));
        $this->assertDatabaseCount('whatsapp_logs', 1);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        Http::assertNothingSent();
    }

    private function assertInsertRejected(array $attributes, int $expectedCode): void
    {
        $exception = null;
        try {
            DB::table('whatsapp_logs')->insert($attributes);
        } catch (\Illuminate\Database\QueryException $caught) {
            $exception = $caught;
        }
        $this->assertNotNull($exception, 'Database must reject invalid insert.');
        $this->assertSame('23000', (string) $exception->errorInfo[0]);
        $this->assertSame($expectedCode, (int) $exception->errorInfo[1]);
    }

    public function test_reapplied_payment_migration_enforces_database_constraints(): void
    {
        config(['services.whatsapp.enabled' => false]);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake([]);
        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $migration = $this->paymentMigration();
        $migration->down();
        $migration->up();

        $registration = $this->makeRegistration('REENROLLED');
        $firstPayment = ReenrollmentPayment::create([
            'registration_id' => $registration->id,
            'amount' => 100000,
        ]);
        $secondPayment = ReenrollmentPayment::create([
            'registration_id' => $registration->id,
            'amount' => 50000,
        ]);

        $legacy = [
            'registration_id' => $registration->id,
            'reenrollment_payment_id' => null,
            'phone' => '081211118888',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Migration constraint test',
            'provider' => 'FAKE',
            'status' => 'PENDING',
            'attempt_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $legacyId = DB::table('whatsapp_logs')->insertGetId($legacy);
        $this->assertGreaterThan(0, $legacyId);
        $this->assertInsertRejected($legacy, 1062);
        $this->assertDatabaseCount('whatsapp_logs', 1);

        $first = array_replace($legacy, [
            'reenrollment_payment_id' => $firstPayment->id,
            'message_type' => 'REENROLLMENT_PAYMENT_RECEIVED',
        ]);
        $firstId = DB::table('whatsapp_logs')->insertGetId($first);
        $this->assertGreaterThan(0, $firstId);
        $this->assertInsertRejected($first, 1062);
        $this->assertDatabaseCount('whatsapp_logs', 2);

        $second = array_replace($first, [
            'reenrollment_payment_id' => $secondPayment->id,
        ]);
        $secondId = DB::table('whatsapp_logs')->insertGetId($second);
        $this->assertNotSame($firstId, $secondId);
        $this->assertDatabaseCount('whatsapp_logs', 3);

        $missingPaymentId = ReenrollmentPayment::query()->max('id') + 1;
        $this->assertFalse(ReenrollmentPayment::query()->whereKey($missingPaymentId)->exists());
        $invalid = array_replace($first, [
            'reenrollment_payment_id' => $missingPaymentId,
        ]);
        $before = DB::table('whatsapp_logs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertInsertRejected($invalid, 1452);
        $this->assertSame($before, DB::table('whatsapp_logs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertDatabaseCount('whatsapp_logs', 3);
        $this->assertDatabaseCount('reenrollment_payments', 2);
        $this->assertSame('REENROLLED', $registration->fresh()->status);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_whatsapp_upgrade_preserves_historical_data(): void
    {
        config(['services.whatsapp.enabled' => false]);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake([]);
        $this->assertSame('ppdb_v2_test', DB::connection()->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertDatabaseCount('whatsapp_logs', 0);
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);

        $migrations = [
            require database_path('migrations/2026_11_26_130335_add_delivery_status_to_whatsapp_logs_table.php'),
            require database_path('migrations/2026_11_26_130444_create_whatsapp_webhook_events_table.php'),
            require database_path('migrations/2026_11_26_151238_add_recovery_metadata_to_whatsapp_webhook_events_table.php'),
            require database_path('migrations/2026_11_26_155108_add_outbound_guard_to_whatsapp_logs_table.php'),
        ];
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $this->assertFalse(Schema::hasTable('whatsapp_webhook_events'));
        $this->assertFalse(Schema::hasColumn('whatsapp_logs', 'delivery_status'));
        $this->assertFalse(Schema::hasColumn('whatsapp_logs', 'outbound_state'));

        $registration = $this->makeRegistration('REENROLLED');
        $payment = ReenrollmentPayment::create([
            'registration_id' => $registration->id,
            'amount' => 100000,
        ]);
        $legacy = [
            'registration_id' => $registration->id,
            'reenrollment_payment_id' => null,
            'phone' => '081211118888',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Historical registration message',
            'provider' => 'FAKE',
            'provider_message_id' => 'fake-message-id',
            'status' => 'SUCCESS',
            'attempt_count' => 1,
            'sent_at' => now()->subDays(10),
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(10),
        ];
        $successId = DB::table('whatsapp_logs')->insertGetId($legacy);
        $failedId = DB::table('whatsapp_logs')->insertGetId(array_replace($legacy, [
            'message_type' => 'REGISTRATION_ACCEPTED',
            'provider_message_id' => null,
            'status' => 'FAILED',
            'attempt_count' => 3,
            'sent_at' => null,
            'failed_at' => now()->subDays(9),
            'error_message' => 'Historical failure',
        ]));
        $paymentId = DB::table('whatsapp_logs')->insertGetId(array_replace($legacy, [
            'reenrollment_payment_id' => $payment->id,
            'message_type' => 'REENROLLMENT_PAYMENT_RECEIVED',
            'message' => 'Historical payment message',
        ]));

        $this->assertDatabaseCount('whatsapp_logs', 3);
        $before = DB::table('whatsapp_logs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $registrationBefore = $registration->fresh()->getAttributes();
        $paymentBefore = $payment->fresh()->getAttributes();

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $after = DB::table('whatsapp_logs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertCount(3, $after);
        $newColumns = [
            'delivery_status', 'delivery_sent_at', 'delivered_at', 'read_at',
            'delivery_failed_at', 'delivery_error_code', 'delivery_error_message',
            'delivery_updated_at', 'outbound_state', 'outbound_started_at', 'outbound_retryable',
        ];
        foreach ($after as $i => $row) {
            foreach ($newColumns as $column) {
                $this->assertArrayHasKey($column, $row);
                $this->assertNull($row[$column]);
                unset($row[$column]);
            }
            $this->assertSame($before[$i], $row);
        }
        $this->assertSame($registrationBefore, $registration->fresh()->getAttributes());
        $this->assertSame($paymentBefore, $payment->fresh()->getAttributes());
        $this->assertDatabaseHas('whatsapp_logs', ['id' => $successId, 'legacy_message_key' => 'REGISTRATION_SUCCESS']);
        $this->assertDatabaseHas('whatsapp_logs', ['id' => $failedId, 'legacy_message_key' => 'REGISTRATION_ACCEPTED']);
        $this->assertDatabaseHas('whatsapp_logs', ['id' => $paymentId, 'reenrollment_payment_id' => $payment->id, 'legacy_message_key' => null]);

        // Historical behavior verification.
        config(['whatsapp.provider' => 'meta', 'services.whatsapp.enabled' => true, 'services.whatsapp.meta.access_token' => 'migration-test-token', 'services.whatsapp.meta.phone_number_id' => '123456789']);
        app()->forgetInstance(\App\Services\WhatsappService::class);
        $service = app(\App\Services\WhatsappService::class);
        $historicalIds = [$successId, $failedId, $paymentId];
        foreach ($historicalIds as $id) {
            $log = \App\Models\WhatsappLog::query()->findOrFail($id);
            $attributes = $log->getAttributes();
            $this->assertFalse($service->canSend($log));
            $this->assertFalse($service->canRetry($log));
            $job = new \App\Jobs\SendWhatsappTemplateJob($id, 'registration_success');
            $job->handle($service);
            $this->assertSame($attributes, $log->fresh()->getAttributes());
        }
        $this->assertSame($after, DB::table('whatsapp_logs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
