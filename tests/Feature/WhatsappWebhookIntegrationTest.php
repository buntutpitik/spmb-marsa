<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsappWebhookIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.enabled' => false,
            'services.whatsapp.webhook.enabled' => true,
            'services.whatsapp.webhook.app_secret' => 'integration-test-secret',
            'services.whatsapp.meta.business_account_id' => '123456789',
            'services.whatsapp.meta.phone_number_id' => '987654321',
        ]);
    }

    private function payload(array $statuses): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '123456789',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => '987654321'],
                        'statuses' => $statuses,
                    ],
                ]],
            ]],
        ];
    }

    private function makeStatus(string $status = 'delivered', string $id = 'wamid.integration', string $timestamp = '1795680000'): array
    {
        return ['id' => $id, 'status' => $status, 'timestamp' => $timestamp];
    }

    private function signedPost(array $payload): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'integration-test-secret'),
        ], $body);
    }

    private function makeWhatsappLog(): WhatsappLog
    {
        return WhatsappLog::query()->create([
            'phone' => '6281234567890',
            'message' => 'Webhook integration test',
            'provider' => 'META_CLOUD',
            'status' => 'SUCCESS',
            'provider_message_id' => 'wamid.integration',
            'delivery_status' => 'ACCEPTED',
        ]);
    }

    public function test_signed_webhook_updates_delivery_status(): void
    {
        $log = $this->makeWhatsappLog();

        $this->signedPost($this->payload([$this->makeStatus()]))
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertNotNull($log->delivered_at);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);

        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
    }

    public function test_duplicate_signed_webhook_is_idempotent(): void
    {
        $log = $this->makeWhatsappLog();
        $payload = $this->payload([$this->makeStatus()]);

        $this->signedPost($payload)->assertStatus(200);
        $event = WhatsappWebhookEvent::query()->sole();
        $processedAt = $event->processed_at->getTimestamp();

        $this->signedPost($payload)->assertStatus(200);

        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertSame($processedAt, $event->fresh()->processed_at->getTimestamp());
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
    }

    public function test_unmatched_signed_webhook_is_stored_as_pending(): void
    {
        $payload = $this->payload([$this->makeStatus('sent', 'wamid.external')]);

        $this->signedPost($payload)
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');

        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertSame('wamid.external', $event->provider_message_id);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
    }

    public function test_out_of_order_signed_webhook_does_not_regress_status(): void
    {
        $log = $this->makeWhatsappLog();

        $this->signedPost($this->payload([$this->makeStatus('read', 'wamid.integration', '1795680200')]))->assertStatus(200);
        $this->signedPost($this->payload([$this->makeStatus('sent', 'wamid.integration', '1795680000')]))->assertStatus(200);

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('READ', $log->delivery_status);
        $this->assertNotNull($log->read_at);
        $this->assertNotNull($log->delivery_sent_at);
        $this->assertSame(1795680200, $log->delivery_updated_at->getTimestamp());
        $this->assertDatabaseCount('whatsapp_webhook_events', 2);
    }

    public function test_malformed_batch_does_not_write_database(): void
    {
        $log = $this->makeWhatsappLog();
        $valid = $this->makeStatus();
        $invalid = $this->makeStatus('read');
        unset($invalid['id']);

        $this->signedPost($this->payload([$valid, $invalid]))->assertStatus(400);

        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull($log->fresh()->delivered_at);
    }

    public function test_invalid_signature_does_not_write_database(): void
    {
        $log = $this->makeWhatsappLog();
        $body = json_encode($this->payload([$this->makeStatus()]), JSON_THROW_ON_ERROR);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'wrong-secret'),
        ], $body)->assertStatus(403);

        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull($log->fresh()->delivered_at);
    }

    public function test_unsupported_status_does_not_write_database(): void
    {
        $log = $this->makeWhatsappLog();

        $this->signedPost($this->payload([$this->makeStatus('future_status')]))
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');

        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
    }

    public function test_incoming_message_does_not_write_delivery_database(): void
    {
        $log = $this->makeWhatsappLog();
        $payload = $this->payload([]);
        $value = &$payload['entry'][0]['changes'][0]['value'];
        unset($value['statuses']);
        $value['messages'] = [['id' => 'wamid.incoming', 'from' => '6281234567890', 'timestamp' => '1795680000', 'type' => 'text', 'text' => ['body' => 'Test message']]];

        $this->signedPost($payload)
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');

        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
    }

    public function test_http_processing_failure_rolls_back_and_replay_succeeds(): void
    {
        $log = $this->makeWhatsappLog();
        $payload = $this->payload([$this->makeStatus()]);
        $originalDispatcher = WhatsappWebhookEvent::getEventDispatcher();
        $temporaryDispatcher = clone $originalDispatcher;
        WhatsappWebhookEvent::setEventDispatcher($temporaryDispatcher);

        try {
            WhatsappWebhookEvent::updating(function (): void {
                throw new \RuntimeException('Simulated HTTP webhook processing failure');
            });

            $this->signedPost($payload)
                ->assertStatus(500)
                ->assertContent('Webhook processing failed.');
        } finally {
            WhatsappWebhookEvent::setEventDispatcher($originalDispatcher);
        }

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('ACCEPTED', $log->delivery_status);
        $this->assertNull($log->delivered_at);
        $this->assertNull($log->delivery_updated_at);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);

        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);

        $this->signedPost($payload)
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');

        $log->refresh();
        $event->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertNotNull($log->delivered_at);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
    }
}
