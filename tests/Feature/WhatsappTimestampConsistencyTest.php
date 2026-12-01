<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappTimestampConsistencyTest extends TestCase
{
    use SafeDatabaseMigrations;

    public function test_whatsapp_timestamp_database_roundtrip(): void
    {
        config(['services.whatsapp.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([]);
        $this->assertSame('ppdb_v2_test', DB::selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertSame(config('app.timezone'), date_default_timezone_get());

        $base = 1795680000;
        $time = CarbonImmutable::createFromTimestamp($base, config('app.timezone'));
        $this->assertSame($base, $time->getTimestamp());
        $this->assertSame('2026-11-26 08:00:00', $time->utc()->format('Y-m-d H:i:s'));

        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Timestamp consistency fixture',
            'provider' => 'META_CLOUD',
            'status' => 'SUCCESS',
            'provider_message_id' => 'wamid.timestamp-consistency-test',
            'attempt_count' => 1,
        ]);

        $eventId = DB::table('whatsapp_webhook_events')->insertGetId([
            'whatsapp_log_id' => $log->id,
            'event_hash' => hash('sha256', 'timestamp-consistency-test'),
            'provider_message_id' => 'wamid.timestamp-consistency-test',
            'phone_number_id' => '123456789',
            'event_type' => 'status',
            'delivery_status' => 'READ',
            'created_at' => $time,
            'updated_at' => $time,
        ]);
        $event = WhatsappWebhookEvent::findOrFail($eventId);

        $cases = [
            [$log, ['sent_at', 'failed_at', 'delivery_sent_at', 'delivered_at', 'read_at', 'delivery_failed_at', 'delivery_updated_at', 'outbound_started_at']],
            [$event, ['event_at', 'processed_at', 'recovery_last_attempt_at']],
        ];
        $offset = 0;
        foreach ($cases as [$model, $columns]) {
            foreach ($columns as $column) {
                $expected = $time->addSeconds($offset++);
                $model->forceFill([$column => $expected]);
                $this->assertTrue($model->save());
                $fresh = $model->fresh();
                $this->assertInstanceOf(\DateTimeInterface::class, $fresh->{$column}, $column);
                $this->assertSame($expected->getTimestamp(), $fresh->{$column}->getTimestamp(), $column);
                $this->assertSame($expected->format('Y-m-d H:i:s'), $fresh->getRawOriginal($column), $column);
                $row = DB::table($model->getTable())->where('id', $model->getKey())->selectRaw('UNIX_TIMESTAMP('.$column.') AS ts')->first();
                $this->assertSame($expected->getTimestamp(), (int) $row->ts, $column);
            }
        }

        $this->assertSame(11, $offset);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        Http::assertNothingSent();
    }
}
