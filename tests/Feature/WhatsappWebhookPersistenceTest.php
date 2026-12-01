<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsappWebhookPersistenceTest extends TestCase
{
    use RefreshDatabase;

    private function createLog(): WhatsappLog
    {
        return WhatsappLog::create([
            'phone' => '6281234567890',
            'message' => 'Webhook persistence test',
            'provider_message_id' => 'wamid.persistence-test',
        ]);
    }

    private function eventData(array $overrides = []): array
    {
        return array_merge([
            'event_hash' => hash('sha256', 'persistence-test'),
            'provider_message_id' => 'wamid.persistence-test',
            'phone_number_id' => '123456789',
            'event_type' => 'status',
            'delivery_status' => 'DELIVERED',
            'event_at' => now(),
            'payload' => ['status' => 'delivered'],
        ], $overrides);
    }

    public function test_delivery_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('whatsapp_logs', [
            'delivery_status',
            'delivery_sent_at',
            'delivered_at',
            'read_at',
            'delivery_failed_at',
            'delivery_error_code',
            'delivery_error_message',
            'delivery_updated_at',
        ]));
        $this->assertTrue(Schema::hasTable('whatsapp_webhook_events'));
    }

    public function test_delivery_status_can_be_persisted(): void
    {
        $log = $this->createLog();
        $this->assertNull($log->delivery_status);
        $log->update([
            'delivery_status' => 'DELIVERED',
            'delivered_at' => now(),
            'delivery_updated_at' => now(),
        ]);
        $log->refresh();
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertInstanceOf(\DateTimeInterface::class, $log->delivered_at);
        $this->assertInstanceOf(\DateTimeInterface::class, $log->delivery_updated_at);
        $this->assertSame('PENDING', $log->status);
    }

    public function test_unmatched_event_can_be_persisted(): void
    {
        $event = WhatsappWebhookEvent::create($this->eventData());
        $event->refresh();
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->whatsappLog);
        $this->assertNull($event->processed_at);
        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'provider_message_id' => 'wamid.persistence-test',
            'whatsapp_log_id' => null,
        ]);
    }

    public function test_event_relationships_work(): void
    {
        $log = $this->createLog();
        $event = $log->webhookEvents()->create($this->eventData());
        $this->assertTrue($event->whatsappLog->is($log));
        $this->assertCount(1, $log->webhookEvents);
        $this->assertTrue($log->webhookEvents->first()->is($event));
    }

    public function test_event_casts_work(): void
    {
        $event = WhatsappWebhookEvent::create($this->eventData([
            'processed_at' => now(),
        ]))->refresh();
        $this->assertInstanceOf(\DateTimeInterface::class, $event->event_at);
        $this->assertInstanceOf(\DateTimeInterface::class, $event->processed_at);
        $this->assertSame(['status' => 'delivered'], $event->payload);
    }

    public function test_duplicate_event_hash_is_rejected(): void
    {
        WhatsappWebhookEvent::create($this->eventData());
        $this->expectException(QueryException::class);
        WhatsappWebhookEvent::create($this->eventData());
    }

    public function test_unknown_log_id_is_rejected(): void
    {
        $this->expectException(QueryException::class);
        WhatsappWebhookEvent::create($this->eventData([
            'whatsapp_log_id' => 999999999,
        ]));
    }

    public function test_deleting_log_preserves_webhook_event(): void
    {
        $log = $this->createLog();
        $event = $log->webhookEvents()->create($this->eventData());
        $log->delete();
        $event->refresh();
        $this->assertNull($event->whatsapp_log_id);
        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'id' => $event->id,
            'whatsapp_log_id' => null,
        ]);
    }

    public function test_recovery_columns_and_index_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('whatsapp_webhook_events', [
            'recovery_attempt_count',
            'recovery_last_attempt_at',
        ]));
        $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', 'wa_events_recovery_index'));
        $this->assertTrue(Schema::hasIndex('whatsapp_webhook_events', [
            'processed_at',
            'recovery_last_attempt_at',
        ]));
    }

    public function test_recovery_metadata_defaults(): void
    {
        $event = WhatsappWebhookEvent::create($this->eventData())->refresh();

        $this->assertSame(0, $event->recovery_attempt_count);
        $this->assertNull($event->recovery_last_attempt_at);
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
    }

    public function test_recovery_metadata_can_be_persisted(): void
    {
        $event = WhatsappWebhookEvent::create($this->eventData());
        $attemptedAt = now()->startOfSecond();

        $event->update([
            'recovery_attempt_count' => 3,
            'recovery_last_attempt_at' => $attemptedAt,
        ]);
        $event->refresh();

        $this->assertSame(3, $event->recovery_attempt_count);
        $this->assertInstanceOf(\DateTimeInterface::class, $event->recovery_last_attempt_at);
        $this->assertSame($attemptedAt->getTimestamp(), $event->recovery_last_attempt_at->getTimestamp());
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertSame('DELIVERED', $event->delivery_status);
        $this->assertSame(['status' => 'delivered'], $event->payload);
    }
}
