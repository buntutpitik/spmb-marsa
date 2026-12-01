<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Services\WhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappServiceFakeProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_attempt_rejects_maximum_attempts(): void
    {
        $log = $this->createFakeIsolationLog();
        $stale = $log->fresh();
        $log->update(['attempt_count' => 3, 'status' => 'FAILED']);
        $before = $log->fresh()->getAttributes();
        try {
            app(WhatsappService::class)->beginAttempt($stale);
            $this->fail('Maximum attempts must be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame('WhatsApp log is not eligible for another legacy outbound attempt.', $exception->getMessage());
        }
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public function test_legacy_attempt_rejects_success_with_stale_model(): void
    {
        $log = $this->createFakeIsolationLog();
        $stale = $log->fresh();
        $this->assertSame('PENDING', $stale->status);
        $service = app(WhatsappService::class);
        $service->sendTemplate($log, 'registration_success');
        $before = $log->fresh()->getAttributes();
        $this->assertSame('SUCCESS', $before['status']);
        try {
            $service->beginAttempt($stale);
            $this->fail('Successful log must not be claimed using a stale model.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Pesan WhatsApp yang sudah SUCCESS tidak boleh dikirim ulang.', $exception->getMessage());
        }
        $this->assertSame($before, $log->fresh()->getAttributes());
        $this->assertSame(1, $log->fresh()->attempt_count);
        Http::assertNothingSent();
    }

    public function test_legacy_attempt_allows_eligible_retry(): void
    {
        $log = $this->createFakeIsolationLog();
        $log->update(['attempt_count' => 1, 'status' => 'FAILED', 'error_message' => 'Previous failure', 'failed_at' => now()]);
        $updated = app(WhatsappService::class)->beginAttempt($log);
        $this->assertSame(2, $updated->attempt_count);
        $this->assertSame('PENDING', $updated->status);
        $this->assertNull($updated->error_message);
        $this->assertNull($updated->failed_at);
        $this->assertSame(2, $log->fresh()->attempt_count);
        $this->assertNull($updated->outbound_state);
        Http::assertNothingSent();
    }


    public function test_whatsapp_service_sends_using_fake_provider(): void
    {
        config()->set('whatsapp.provider', 'fake');
        Http::preventStrayRequests();
        Http::fake([]);

        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Notifikasi pendaftaran berhasil.',
        ]);

        $service = app(WhatsappService::class);

        $result = $service->sendTemplate(
            $log,
            'registration_success',
            'id',
            [
                'Ahmad Fauzan',
                'MARSA-2027-RPL-0001',
            ]
        );

        $updatedLog = $result['log'];

        $this->assertSame('SUCCESS', $updatedLog->status);
        $this->assertSame(
            'fake-message-id',
            $updatedLog->provider_message_id
        );
        $this->assertSame(1, $updatedLog->attempt_count);
        $this->assertNotNull($updatedLog->sent_at);
        $this->assertNull($updatedLog->failed_at);
        $this->assertFalse($result['retryable']);

        $updatedLog->refresh();
        $this->assertSame('FAKE', $updatedLog->provider);
        $this->assertNull($updatedLog->delivery_status);
        $this->assertNull($updatedLog->delivery_sent_at);
        $this->assertNull($updatedLog->delivered_at);
        $this->assertNull($updatedLog->read_at);
        $this->assertNull($updatedLog->delivery_failed_at);
        $this->assertNull($updatedLog->delivery_error_code);
        $this->assertNull($updatedLog->delivery_error_message);
        $this->assertNull($updatedLog->delivery_updated_at);
        Http::assertNothingSent();
    }

    private function createFakeIsolationLog(): WhatsappLog
    {
        config()->set('whatsapp.provider', 'fake');
        config()->set('services.whatsapp.meta.phone_number_id', '123456789');
        Http::preventStrayRequests();
        Http::fake([]);

        return WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Fake provider isolation test.',
        ]);
    }

    private function fakeIsolationWebhookPayload(): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => '123456789'],
                        'statuses' => [[
                            'id' => 'fake-message-id',
                            'status' => 'delivered',
                            'timestamp' => '1795680000',
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    public function test_fake_success_does_not_invoke_reconciliation(): void
    {
        $log = $this->createFakeIsolationLog();
        $mock = $this->mock(\App\Services\WhatsappWebhookService::class);
        $mock->shouldReceive('reconcilePendingEvents')->never();

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');

        $this->assertSame('SUCCESS', $result['log']->status);
        $this->assertSame('FAKE', $log->fresh()->provider);
        $this->assertNull($log->fresh()->delivery_status);
        $this->assertFalse($result['retryable']);
        Http::assertNothingSent();
    }

    public function test_webhook_cannot_match_actual_fake_provider_log(): void
    {
        $log = $this->createFakeIsolationLog();
        app(WhatsappService::class)->sendTemplate($log, 'registration_success');

        $result = app(\App\Services\WhatsappWebhookService::class)
            ->processPayload($this->fakeIsolationWebhookPayload());

        $this->assertSame(1, $result['unmatched']);
        $event = \App\Models\WhatsappWebhookEvent::query()
            ->where('provider_message_id', 'fake-message-id')->sole();
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
        $this->assertSame('FAKE', $log->fresh()->provider);
        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertNull($log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_early_webhook_remains_pending_after_fake_success(): void
    {
        $log = $this->createFakeIsolationLog();
        $result = app(\App\Services\WhatsappWebhookService::class)
            ->processPayload($this->fakeIsolationWebhookPayload());
        $this->assertSame(1, $result['unmatched']);

        app(WhatsappService::class)->sendTemplate($log, 'registration_success');

        $event = \App\Models\WhatsappWebhookEvent::query()
            ->where('provider_message_id', 'fake-message-id')->sole();
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
        $this->assertSame('FAKE', $log->fresh()->provider);
        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertNull($log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_recovery_command_excludes_actual_fake_provider_log(): void
    {
        $log = $this->createFakeIsolationLog();
        app(WhatsappService::class)->sendTemplate($log, 'registration_success');

        $result = app(\App\Services\WhatsappWebhookService::class)
            ->processPayload($this->fakeIsolationWebhookPayload());
        $this->assertSame(1, $result['unmatched']);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $event = \App\Models\WhatsappWebhookEvent::query()
            ->where('provider_message_id', 'fake-message-id')->sole();
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertSame(0, $event->recovery_attempt_count);
        $this->assertNull($event->recovery_last_attempt_at);
        $this->assertSame('FAKE', $log->fresh()->provider);
        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertNull($log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_repeated_fake_queue_job_preserves_success_and_provider_identity(): void
    {
        $log = $this->createFakeIsolationLog();
        config()->set('services.whatsapp.enabled', true);
        $this->freezeTime();

        $job = new \App\Jobs\SendWhatsappTemplateJob($log->id, 'registration_success');
        $service = app(WhatsappService::class);
        $job->handle($service);

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('FAKE', $log->provider);
        $this->assertSame(1, $log->attempt_count);
        $this->assertNotNull($log->sent_at);
        $sentAt = $log->sent_at->getTimestamp();
        $response = $log->response;

        $this->travel(1)->minutes();
        $job->handle($service);

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('FAKE', $log->provider);
        $this->assertSame('fake-message-id', $log->provider_message_id);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame($sentAt, $log->sent_at->getTimestamp());
        $this->assertSame($response, $log->response);
        $this->assertNull($log->delivery_status);
        $this->assertNull($log->failed_at);
        $this->assertNull($log->error_message);
        Http::assertNothingSent();
    }
}
