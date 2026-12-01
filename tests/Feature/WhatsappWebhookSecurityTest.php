<?php

namespace Tests\Feature;

use Tests\TestCase;

class WhatsappWebhookSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.enabled' => false,
            'services.whatsapp.webhook.enabled' => true,
            'services.whatsapp.webhook.verify_token' => 'test-verify-token',
            'services.whatsapp.webhook.app_secret' => 'test-app-secret',
            'services.whatsapp.meta.business_account_id' => '123456789',
            'services.whatsapp.meta.phone_number_id' => '987654321',
        ]);
    }

    private function verificationUrl(array $overrides = []): string
    {
        return '/webhooks/whatsapp?'.http_build_query(array_merge([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'test-verify-token',
            'hub_challenge' => '1234567890',
        ], $overrides));
    }

    public function test_verification_is_rejected_when_webhook_is_disabled(): void
    {
        config(['services.whatsapp.webhook.enabled' => false]);
        $this->get($this->verificationUrl())->assertStatus(503);
    }

    public function test_verification_is_rejected_when_configured_token_is_missing(): void
    {
        config(['services.whatsapp.webhook.verify_token' => null]);
        $this->get($this->verificationUrl())->assertStatus(503);
    }

    public function test_verification_is_rejected_when_configured_token_is_blank(): void
    {
        config(['services.whatsapp.webhook.verify_token' => '   ']);
        $this->get($this->verificationUrl())->assertStatus(503);
    }

    public function test_verification_is_rejected_when_request_token_is_missing(): void
    {
        $this->get($this->verificationUrl(['hub_verify_token' => null]))->assertStatus(403);
    }

    public function test_verification_is_rejected_when_token_is_wrong(): void
    {
        $this->get($this->verificationUrl(['hub_verify_token' => 'wrong-token']))->assertStatus(403);
    }

    public function test_verification_is_rejected_when_mode_is_invalid(): void
    {
        $this->get($this->verificationUrl(['hub_mode' => 'unsubscribe']))->assertStatus(403);
    }

    public function test_verification_is_rejected_when_challenge_is_missing(): void
    {
        $this->get($this->verificationUrl(['hub_challenge' => null]))->assertStatus(400);
    }

    public function test_verification_is_rejected_when_challenge_is_empty(): void
    {
        $this->get($this->verificationUrl(['hub_challenge' => '']))->assertStatus(400);
    }

    public function test_verification_is_rejected_when_token_is_an_array(): void
    {
        $this->get($this->verificationUrl(['hub_verify_token' => ['test-verify-token']]))->assertStatus(403);
    }

    public function test_verification_is_rejected_when_challenge_is_an_array(): void
    {
        $this->get($this->verificationUrl(['hub_challenge' => ['1234567890']]))->assertStatus(400);
    }

    public function test_valid_verification_returns_exact_plain_text_challenge(): void
    {
        $this->get($this->verificationUrl())
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertContent('1234567890');
    }

    public function test_verification_accepts_original_meta_query_parameter_names(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=9876543210')
            ->assertOk()
            ->assertContent('9876543210');
    }

    public function test_verification_works_when_outbound_sending_is_disabled(): void
    {
        $this->assertFalse(config('services.whatsapp.enabled'));
        $this->get($this->verificationUrl())->assertOk()->assertContent('1234567890');
    }

    private function validPayload(): array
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
                        'statuses' => [[
                            'id' => 'wamid.security-test',
                            'status' => 'delivered',
                            'timestamp' => '1795680000',
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function signedPost(string $body, ?string $signature = null): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $body, 'test-app-secret'),
        ], $body);
    }

    public function test_post_is_rejected_when_webhook_is_disabled(): void
    {
        config(['services.whatsapp.webhook.enabled' => false]);
        $this->signedPost(json_encode($this->validPayload()))->assertStatus(503)->assertContent('Webhook unavailable.');
    }

    public function test_post_is_rejected_when_app_secret_is_missing(): void
    {
        config(['services.whatsapp.webhook.app_secret' => null]);
        $this->signedPost(json_encode($this->validPayload()))->assertStatus(503);
    }

    public function test_post_is_rejected_when_app_secret_is_blank(): void
    {
        config(['services.whatsapp.webhook.app_secret' => '   ']);
        $this->signedPost(json_encode($this->validPayload()))->assertStatus(503);
    }

    public function test_post_is_rejected_when_signature_is_missing(): void
    {
        $this->postJson('/webhooks/whatsapp', $this->validPayload())->assertStatus(403);
    }

    public function test_post_is_rejected_when_signature_format_is_invalid(): void
    {
        $this->signedPost(json_encode($this->validPayload()), 'sha256=invalid')->assertStatus(403);
    }

    public function test_post_is_rejected_when_signature_is_wrong(): void
    {
        $this->signedPost(json_encode($this->validPayload()), 'sha256='.str_repeat('0', 64))->assertStatus(403);
    }

    public function test_post_is_rejected_when_raw_body_is_modified(): void
    {
        $body = json_encode($this->validPayload());
        $signature = 'sha256='.hash_hmac('sha256', $body, 'test-app-secret');
        $this->signedPost($body.' ', $signature)->assertStatus(403);
    }

    public function test_post_rejects_signed_invalid_json(): void
    {
        $this->signedPost('{')->assertStatus(400)->assertContent('Invalid JSON payload.');
    }

    public function test_post_rejects_invalid_object(): void
    {
        $payload = $this->validPayload();
        $payload['object'] = 'invalid_object';
        $this->signedPost(json_encode($payload))->assertStatus(400);
    }

    public function test_post_rejects_missing_entries(): void
    {
        $payload = $this->validPayload();
        unset($payload['entry']);
        $this->signedPost(json_encode($payload))->assertStatus(400);
    }

    public function test_post_rejects_empty_entries(): void
    {
        $payload = $this->validPayload();
        $payload['entry'] = [];
        $this->signedPost(json_encode($payload))->assertStatus(400);
    }

    public function test_post_rejects_wrong_waba_id(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['id'] = '111111111';
        $this->signedPost(json_encode($payload))->assertStatus(403);
    }

    public function test_post_rejects_wrong_phone_number_id(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '111111111';
        $this->signedPost(json_encode($payload))->assertStatus(403);
    }

    public function test_post_rejects_missing_configured_waba_id(): void
    {
        config(['services.whatsapp.meta.business_account_id' => null]);
        $this->signedPost(json_encode($this->validPayload()))->assertStatus(503);
    }

    public function test_post_rejects_missing_configured_phone_id(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => null]);
        $this->signedPost(json_encode($this->validPayload()))->assertStatus(503);
    }

    public function test_post_rejects_wrong_waba_id_in_second_entry(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][] = $payload['entry'][0];
        $payload['entry'][1]['id'] = '111111111';
        $this->signedPost(json_encode($payload))->assertStatus(403);
    }

    public function test_post_rejects_wrong_phone_id_in_second_change(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][] = $payload['entry'][0]['changes'][0];
        $payload['entry'][0]['changes'][1]['value']['metadata']['phone_number_id'] = '111111111';
        $this->signedPost(json_encode($payload))->assertStatus(403);
    }

    public function test_post_rejects_missing_metadata(): void
    {
        $payload = $this->validPayload();
        unset($payload['entry'][0]['changes'][0]['value']['metadata']);
        $this->signedPost(json_encode($payload))->assertStatus(400);
    }

    public function test_valid_signed_post_reaches_processing_boundary(): void
    {
        $payload = $this->validPayload();

        $mock = $this->mock(\App\Services\WhatsappWebhookService::class);

        $mock->shouldReceive('validatePayload')
            ->once()
            ->with($payload)
            ->andReturn(true);

        $mock->shouldReceive('processPayload')
            ->once()
            ->with($payload)
            ->andReturn([
                'received' => 1,
                'processed' => 1,
                'duplicate' => 0,
                'unmatched' => 0,
            ]);

        $this->signedPost(json_encode($payload))
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');
    }

    private function assertMalformedPayloadRejected(array $payload): void
    {
        $mock = $this->partialMock(\App\Services\WhatsappWebhookService::class);
        $mock->shouldReceive('processPayload')->never();
        $this->signedPost(json_encode($payload))->assertStatus(400);
    }

    public function test_post_rejects_entry_json_object(): void
    {
        $payload = $this->validPayload();
        $payload['entry'] = (object) $payload['entry'];
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_changes_json_object(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'] = (object) $payload['entry'][0]['changes'];
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_statuses_json_object(): void
    {
        $payload = $this->validPayload();
        $value = &$payload['entry'][0]['changes'][0]['value'];
        $value['statuses'] = (object) $value['statuses'];
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_null_statuses(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0]['value']['statuses'] = null;
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_status_json_array(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[]];
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_missing_status_name(): void
    {
        $payload = $this->validPayload();
        unset($payload['entry'][0]['changes'][0]['value']['statuses'][0]['status']);
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_missing_delivery_message_id(): void
    {
        $payload = $this->validPayload();
        unset($payload['entry'][0]['changes'][0]['value']['statuses'][0]['id']);
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_invalid_delivery_timestamp(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['timestamp'] = 'invalid';
        $this->assertMalformedPayloadRejected($payload);
    }

    public function test_post_rejects_entire_batch_when_one_delivery_event_is_invalid(): void
    {
        $payload = $this->validPayload();
        $statuses = &$payload['entry'][0]['changes'][0]['value']['statuses'];
        $invalid = $statuses[0];
        unset($invalid['id']);
        $statuses[] = $invalid;
        $this->assertMalformedPayloadRejected($payload);
    }

    private function assertIgnoredPayloadAccepted(array $payload): void
    {
        $service = app(\App\Services\WhatsappWebhookService::class);
        $this->assertSame([], $service->extractEvents($payload));
        $this->signedPost(json_encode($payload))
            ->assertStatus(200)
            ->assertContent('EVENT_RECEIVED');
    }

    public function test_post_accepts_payload_without_statuses(): void
    {
        $payload = $this->validPayload();
        unset($payload['entry'][0]['changes'][0]['value']['statuses']);
        $this->assertIgnoredPayloadAccepted($payload);
    }

    public function test_post_accepts_empty_statuses_list(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [];
        $this->assertIgnoredPayloadAccepted($payload);
    }

    public function test_post_accepts_unsupported_delivery_status(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['status'] = 'future_status';
        $this->assertIgnoredPayloadAccepted($payload);
    }

    public function test_post_accepts_incoming_message_without_delivery_status(): void
    {
        $payload = $this->validPayload();
        $value = &$payload['entry'][0]['changes'][0]['value'];
        unset($value['statuses']);
        $value['messages'] = [['id' => 'wamid.incoming', 'from' => '6281234567890', 'timestamp' => '1795680000', 'type' => 'text', 'text' => ['body' => 'Test message']]];
        $this->assertIgnoredPayloadAccepted($payload);
    }

    public function test_post_accepts_non_messages_field(): void
    {
        $payload = $this->validPayload();
        $payload['entry'][0]['changes'][0] = ['field' => 'message_template_status_update', 'value' => ['event' => 'APPROVED']];
        $this->assertIgnoredPayloadAccepted($payload);
    }

    public function test_post_processing_failure_returns_safe_response(): void
    {
        config(['app.debug' => true]);
        $payload = $this->validPayload();
        $sensitiveMessage = 'Sensitive SQL and credential test marker';

        $mock = $this->partialMock(\App\Services\WhatsappWebhookService::class);
        $mock->shouldReceive('processPayload')
            ->once()
            ->with($payload)
            ->andThrow(new \RuntimeException($sensitiveMessage));

        \Illuminate\Support\Facades\Log::shouldReceive('error')
            ->once()
            ->with('WhatsApp webhook processing failed.', [
                'exception_type' => \RuntimeException::class,
            ]);

        $response = $this->signedPost(json_encode($payload));
        $response->assertStatus(500)
            ->assertContent('Webhook processing failed.');
        $this->assertFalse(str_contains($response->getContent(), $sensitiveMessage));
    }
}
