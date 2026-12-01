<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappTemplateJob;
use App\Models\WhatsappLog;
use App\Services\WhatsappService;
use Tests\Concerns\SafeDatabaseMigrations;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class WhatsappServiceMetaProviderTest extends TestCase
{
    use SafeDatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('whatsapp.provider', 'meta');
        config()->set('services.whatsapp.enabled', true);
        config()->set('services.whatsapp.meta.access_token', 'test-token');
        config()->set('services.whatsapp.meta.phone_number_id', '123456789');
        config()->set('services.whatsapp.meta.api_version', 'v26.0');
        config()->set('services.whatsapp.meta.timeout', 15);
        config()->set('services.whatsapp.webhook.enabled', false);

        Http::preventStrayRequests();
    }

    private function makeWhatsappLog(): WhatsappLog
    {
        return WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Notifikasi pendaftaran berhasil.',
            'provider' => 'META_CLOUD',
        ]);
    }

    private function fakeMetaResponse(array $body): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response($body, 200),
        ]);
    }

    public function test_missing_message_id_is_saved_as_ambiguous_success(): void
    {
        $body = ['messages' => [[]]];
        $this->fakeMetaResponse($body);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);

        $result = $service->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertNull($updated->provider_message_id);
        $this->assertNull($updated->delivery_status);
        $this->assertNull($updated->sent_at);
        $this->assertNull($updated->failed_at);
        $this->assertSame(1, $updated->attempt_count);
        $this->assertSame('META_AMBIGUOUS_RESPONSE: Message ID tidak valid. Perlu verifikasi manual.', $updated->error_message);
        $this->assertSame($body, json_decode($updated->response, true));
        $this->assertFalse($result['retryable']);
        $this->assertFalse($service->canRetry($updated));
        Http::assertSentCount(1);
    }

    public function test_invalid_message_id_is_saved_as_ambiguous_success(): void
    {
        $this->fakeMetaResponse(['messages' => [['id' => 12345]]]);
        $log = $this->makeWhatsappLog();

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertNull($updated->provider_message_id);
        $this->assertNull($updated->delivery_status);
        $this->assertTrue(str_starts_with($updated->error_message, 'META_AMBIGUOUS_RESPONSE:'));
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_ambiguous_success_cannot_be_resent_by_service(): void
    {
        $this->fakeMetaResponse(['messages' => [[]]]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $service->sendTemplate($log, 'registration_success');

        try {
            $service->sendTemplate($log, 'registration_success');
            $this->fail('Ambiguous success must not be resent.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Pesan WhatsApp yang sudah SUCCESS tidak boleh dikirim ulang.', $exception->getMessage());
        }

        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertSame(1, $log->fresh()->attempt_count);
        Http::assertSentCount(1);
    }

    public function test_repeated_queue_job_does_not_resend_ambiguous_success(): void
    {
        $this->fakeMetaResponse(['messages' => [[]]]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');

        $job->handle($service);
        $job->handle($service);

        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertSame(1, $log->fresh()->attempt_count);
        $this->assertNull($log->fresh()->delivery_status);
        Http::assertSentCount(1);
    }

    public function test_failed_callback_preserves_ambiguous_success(): void
    {
        $this->fakeMetaResponse(['messages' => [[]]]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');

        $job->handle($service);
        $diagnostic = $log->fresh()->error_message;
        $job->failed(new RuntimeException('Simulated queue failure'));
        $updated = $log->fresh();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame($diagnostic, $updated->error_message);
        $this->assertNull($updated->failed_at);
        $this->assertNull($updated->delivery_status);
        $this->assertSame(1, $updated->attempt_count);
        Http::assertSentCount(1);
    }

    public function test_valid_meta_response_initializes_accepted_delivery(): void
    {
        $body = ['messages' => [['id' => 'wamid.accepted']]];
        $this->fakeMetaResponse($body);
        $log = $this->makeWhatsappLog();

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('META_CLOUD', $updated->provider);
        $this->assertSame('wamid.accepted', $updated->provider_message_id);
        $this->assertSame('ACCEPTED', $updated->delivery_status);
        $this->assertNotNull($updated->sent_at);
        $this->assertNull($updated->failed_at);
        $this->assertNull($updated->error_message);
        $this->assertNull($updated->delivery_sent_at);
        $this->assertNull($updated->delivered_at);
        $this->assertNull($updated->read_at);
        $this->assertNull($updated->delivery_updated_at);
        $this->assertSame(1, $updated->attempt_count);
        $this->assertSame($body, json_decode($updated->response, true));
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_meta_success_records_actual_provider_identity(): void
    {
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.provider']]]);
        $log = $this->makeWhatsappLog();
        $log->update(['provider' => 'FAKE']);

        app(WhatsappService::class)->sendTemplate($log, 'registration_success');

        $this->assertSame('META_CLOUD', $log->fresh()->provider);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        Http::assertSentCount(1);
    }

    public static function existingDeliveryStatuses(): array
    {
        return [
            'sent' => ['SENT'],
            'delivered' => ['DELIVERED'],
            'read' => ['READ'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('existingDeliveryStatuses')]
    public function test_mark_success_preserves_existing_delivery_status(string $deliveryStatus): void
    {
        $log = $this->makeWhatsappLog();
        $log->update([
            'provider_message_id' => 'wamid.existing',
            'delivery_status' => $deliveryStatus,
            'delivery_updated_at' => now()->subMinute(),
        ]);
        $originalTime = $log->fresh()->delivery_updated_at;

        $updated = app(WhatsappService::class)->markSuccess($log, 'wamid.existing');

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame($deliveryStatus, $updated->delivery_status);
        $this->assertSame('wamid.existing', $updated->provider_message_id);
        $this->assertTrue($originalTime->equalTo($updated->delivery_updated_at));
    }

    public function test_mark_success_does_not_overwrite_successful_log(): void
    {
        $log = $this->makeWhatsappLog();
        $log->update([
            'status' => 'SUCCESS',
            'provider_message_id' => 'wamid.original',
            'delivery_status' => 'READ',
            'sent_at' => now()->subHour(),
            'response' => 'original response',
        ]);
        $originalTime = $log->fresh()->sent_at;

        $updated = app(WhatsappService::class)->markSuccess($log, 'wamid.replacement', ['changed' => true]);

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('wamid.original', $updated->provider_message_id);
        $this->assertSame('READ', $updated->delivery_status);
        $this->assertSame('original response', $updated->response);
        $this->assertTrue($originalTime->equalTo($updated->sent_at));
    }

    private function storeEarlyWebhook(string $messageId, string $deliveryStatus, int $timestamp = 1795680000): void
    {
        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789'],
                        'statuses' => [[
                            'id' => $messageId,
                            'status' => $deliveryStatus,
                            'timestamp' => (string) $timestamp,
                        ]],
                    ],
                ]],
            ]],
        ];

        $result = app(\App\Services\WhatsappWebhookService::class)->processPayload($payload);
        $this->assertSame(1, $result['unmatched']);
    }

    public function test_meta_success_automatically_reconciles_early_webhook(): void
    {
        $log = $this->makeWhatsappLog();
        $this->storeEarlyWebhook('wamid.early', 'delivered');
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.early']]]);

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();
        $event = \App\Models\WhatsappWebhookEvent::query()->sole();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('DELIVERED', $updated->delivery_status);
        $this->assertSame('DELIVERED', $result['log']->delivery_status);
        $this->assertNotNull($updated->delivered_at);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_meta_success_reconciles_multiple_early_webhooks(): void
    {
        $log = $this->makeWhatsappLog();
        $this->storeEarlyWebhook('wamid.multiple', 'read', 1795680020);
        $this->storeEarlyWebhook('wamid.multiple', 'sent', 1795680000);
        $this->storeEarlyWebhook('wamid.multiple', 'delivered', 1795680010);
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.multiple']]]);

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('READ', $updated->delivery_status);
        $this->assertNotNull($updated->delivery_sent_at);
        $this->assertNotNull($updated->delivered_at);
        $this->assertNotNull($updated->read_at);
        $this->assertSame(3, \App\Models\WhatsappWebhookEvent::query()->where('whatsapp_log_id', $log->id)->whereNotNull('processed_at')->count());
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_meta_success_does_not_reconcile_unrelated_webhook(): void
    {
        $log = $this->makeWhatsappLog();
        $this->storeEarlyWebhook('wamid.unrelated', 'delivered');
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.actual']]]);

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();
        $event = \App\Models\WhatsappWebhookEvent::query()->sole();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('ACCEPTED', $updated->delivery_status);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_reconciliation_failure_preserves_success(): void
    {
        $log = $this->makeWhatsappLog();
        $this->storeEarlyWebhook('wamid.reconcile-failure', 'delivered');
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.reconcile-failure']]]);

        $this->mock(\App\Services\WhatsappWebhookService::class)
            ->shouldReceive('reconcilePendingEvents')
            ->once()
            ->with('wamid.reconcile-failure')
            ->andThrow(new RuntimeException('Sensitive simulated exception'));

        \Illuminate\Support\Facades\Log::shouldReceive('error')
            ->once()
            ->with('WhatsApp pending event reconciliation failed.', [
                'whatsapp_log_id' => $log->id,
                'exception_type' => RuntimeException::class,
            ]);

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();
        $event = \App\Models\WhatsappWebhookEvent::query()->sole();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('ACCEPTED', $updated->delivery_status);
        $this->assertSame('wamid.reconcile-failure', $updated->provider_message_id);
        $this->assertNull($updated->error_message);
        $this->assertNull($updated->failed_at);
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_reconciliation_logging_failure_does_not_trigger_resend(): void
    {
        $log = $this->makeWhatsappLog();
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.logging-failure']]]);

        $this->mock(\App\Services\WhatsappWebhookService::class)
            ->shouldReceive('reconcilePendingEvents')
            ->once()
            ->with('wamid.logging-failure')
            ->andThrow(new RuntimeException('Simulated reconciliation failure'));

        \Illuminate\Support\Facades\Log::shouldReceive('error')
            ->once()
            ->andThrow(new RuntimeException('Simulated logging failure'));

        $result = app(WhatsappService::class)->sendTemplate($log, 'registration_success');
        $updated = $log->fresh();

        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('ACCEPTED', $updated->delivery_status);
        $this->assertNull($updated->error_message);
        $this->assertFalse($result['retryable']);
        Http::assertSentCount(1);
    }

    public function test_repeated_job_does_not_resend_after_reconciliation_failure(): void
    {
        $log = $this->makeWhatsappLog();
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.job-reconcile-failure']]]);

        $this->mock(\App\Services\WhatsappWebhookService::class)
            ->shouldReceive('reconcilePendingEvents')
            ->once()
            ->with('wamid.job-reconcile-failure')
            ->andThrow(new RuntimeException('Simulated reconciliation failure'));

        \Illuminate\Support\Facades\Log::shouldReceive('error')->once();

        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');
        $job->handle($service);
        $job->handle($service);

        $updated = $log->fresh();
        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('ACCEPTED', $updated->delivery_status);
        $this->assertSame(1, $updated->attempt_count);
        $this->assertNull($updated->failed_at);
        Http::assertSentCount(1);
    }

    public function test_reconciliation_waits_for_outer_transaction_commit(): void
    {
        $log = $this->makeWhatsappLog();
        $this->storeEarlyWebhook('wamid.outer-commit', 'delivered');
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.outer-commit']]]);
        $level = \Illuminate\Support\Facades\DB::transactionLevel();

        \Illuminate\Support\Facades\DB::beginTransaction();

        try {
            try {
                app(WhatsappService::class)->sendTemplate($log, 'registration_success');
                $this->fail('Active transaction must reject outbound send.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound send requires an independent transaction.', $exception->getMessage());
            }

            $this->assertSame('PENDING', $log->fresh()->status);
            $this->assertNull($log->fresh()->delivery_status);
            $this->assertNull($log->fresh()->outbound_state);
            $this->assertSame(0, $log->fresh()->attempt_count);
            Http::assertSentCount(0);
            $this->assertNull(\App\Models\WhatsappWebhookEvent::query()->sole()->processed_at);


            \Illuminate\Support\Facades\DB::commit();
            Http::assertSentCount(0);
            $this->assertSame('PENDING', $log->fresh()->status);
            app(WhatsappService::class)->sendTemplate($log, 'registration_success');

            $this->assertSame('SUCCESS', $log->fresh()->status);
            $this->assertSame('CONFIRMED', $log->fresh()->outbound_state);
            $this->assertSame(1, $log->fresh()->attempt_count);
            $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
            $event = \App\Models\WhatsappWebhookEvent::query()->sole();
            $this->assertSame($log->id, $event->whatsapp_log_id);
            $this->assertNotNull($event->processed_at);
            Http::assertSentCount(1);
        } finally {
            while (\Illuminate\Support\Facades\DB::transactionLevel() > $level) {
                \Illuminate\Support\Facades\DB::rollBack();
            }
        }
    }

    public function test_outer_transaction_rollback_discards_reconciliation_callback(): void
    {
        $log = $this->makeWhatsappLog();
        $this->storeEarlyWebhook('wamid.outer-rollback', 'delivered');
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.outer-rollback']]]);
        $level = \Illuminate\Support\Facades\DB::transactionLevel();

        $this->mock(\App\Services\WhatsappWebhookService::class)
            ->shouldReceive('reconcilePendingEvents')
            ->never();

        \Illuminate\Support\Facades\DB::beginTransaction();

        try {
            try {
                app(WhatsappService::class)->sendTemplate($log, 'registration_success');
                $this->fail('Active transaction must reject outbound send.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound send requires an independent transaction.', $exception->getMessage());
            }
            $this->assertSame('PENDING', $log->fresh()->status);
            $this->assertNull($log->fresh()->delivery_status);
            $this->assertNull($log->fresh()->outbound_state);
            $this->assertSame(0, $log->fresh()->attempt_count);
            Http::assertSentCount(0);
            \Illuminate\Support\Facades\DB::rollBack();

            $updated = $log->fresh();
            $event = \App\Models\WhatsappWebhookEvent::query()->sole();

            $this->assertSame('PENDING', $updated->status);
            $this->assertNull($updated->provider_message_id);
            $this->assertNull($updated->delivery_status);
            $this->assertSame(0, $updated->attempt_count);
            $this->assertNull($updated->outbound_state);
            $this->assertNull($event->processed_at);
            $this->assertNull($event->whatsapp_log_id);
            Http::assertSentCount(0);
        } finally {
            while (\Illuminate\Support\Facades\DB::transactionLevel() > $level) {
                \Illuminate\Support\Facades\DB::rollBack();
            }
        }
    }

    public function test_mark_failed_preserves_successful_log_with_stale_model(): void
    {
        $log = \App\Models\WhatsappLog::create([
            'phone' => '081234567890',
            'message' => 'SUCCESS protection test',
        ]);

        $stale = $log->fresh();
        $service = new \App\Services\WhatsappService(app(\App\Services\MetaWhatsappProvider::class));

        $this->assertSame('PENDING', $stale->status);

        $successful = $service->markSuccess($log, 'wamid.SUCCESS_PROTECTION', ['original' => true]);
        $before = $successful->refresh()->getAttributes();

        $this->assertSame('SUCCESS', $successful->status);
        $this->assertSame('ACCEPTED', $successful->delivery_status);
        $this->assertSame('PENDING', $stale->status);

        $result = $service->markFailed($stale, 'Late failure must not overwrite success.', ['failure' => true]);

        $this->assertSame('SUCCESS', $result->status);
        $this->assertSame($before, $result->getAttributes());
        $this->assertSame($before, $log->fresh()->getAttributes());
        $this->assertSame('wamid.SUCCESS_PROTECTION', $result->provider_message_id);
        $this->assertNull($result->error_message);
        $this->assertNull($result->failed_at);
        $this->assertNotNull($result->sent_at);
    }

    public function test_queue_retry_stops_at_three_attempts(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 130429, 'message' => 'Rate limit exceeded']], 429)]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $thrown = false;
            try {
                $job->handle($service);
            } catch (RuntimeException) {
                $thrown = true;
            }
            $this->assertSame($attempt < 3, $thrown);
            $updated = $log->fresh();
            $this->assertSame($attempt, $updated->attempt_count);
            $this->assertSame('FAILED', $updated->status);
            $this->assertSame('RETRYABLE_FAILURE', $updated->outbound_state);
            $this->assertSame($attempt < 3, $service->canRetry($updated));
            Http::assertSentCount($attempt);
        }
        $before = $log->fresh()->getAttributes();
        $job->handle($service);
        $job->failed(new RuntimeException('Late failure'));
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(3);
    }

    public static function terminalHttpFailures(): array
    {
        return [
            'HTTP 400' => [400, 'PERMANENT_FAILURE'],
            'HTTP 500' => [500, 'UNCERTAIN'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('terminalHttpFailures')]
    public function test_terminal_http_failures_are_not_retried(int $httpStatus, string $state): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Simulated failure']], $httpStatus)]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');
        $job->handle($service);
        $before = $log->fresh()->getAttributes();
        $job->handle($service);
        $this->assertSame($state, $log->fresh()->outbound_state);
        $this->assertSame('FAILED', $log->fresh()->status);
        $this->assertSame(1, $log->fresh()->attempt_count);
        $this->assertFalse($service->canRetry($log));
        $this->assertFalse($service->canSend($log));
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(1);
    }

    public function test_retryable_failure_recovers_to_confirmed_success(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['code' => 130429, 'message' => 'Rate limit reached']], 429)
            ->push(['messages' => [['id' => 'wamid.retry-recovered']]], 200)]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');
        $retryTriggered = false;

        try {
            $job->handle($service);
        } catch (RuntimeException $exception) {
            $retryTriggered = true;
        }

        $this->assertTrue($retryTriggered);
        $failed = $log->fresh();
        $this->assertSame('FAILED', $failed->status);
        $this->assertSame('RETRYABLE_FAILURE', $failed->outbound_state);
        $this->assertSame('META_CLOUD', $failed->provider);
        $this->assertSame(1, $failed->attempt_count);
        $this->assertTrue($failed->outbound_retryable);
        $this->assertNotNull($failed->outbound_started_at);
        $this->assertNotNull($failed->failed_at);
        $this->assertNotNull($failed->error_message);
        $this->assertNull($failed->provider_message_id);
        $this->assertNull($failed->delivery_status);
        $this->assertNull($failed->sent_at);
        $this->assertTrue($service->canSend($failed));
        $this->assertTrue($service->canRetry($failed));
        Http::assertSentCount(1);

        $job->handle($service);
        $confirmed = $log->fresh();
        $this->assertSame('SUCCESS', $confirmed->status);
        $this->assertSame('CONFIRMED', $confirmed->outbound_state);
        $this->assertSame('META_CLOUD', $confirmed->provider);
        $this->assertSame(2, $confirmed->attempt_count);
        $this->assertFalse($confirmed->outbound_retryable);
        $this->assertSame('wamid.retry-recovered', $confirmed->provider_message_id);
        $this->assertSame('ACCEPTED', $confirmed->delivery_status);
        $this->assertNotNull($confirmed->sent_at);
        $this->assertNull($confirmed->failed_at);
        $this->assertNull($confirmed->error_message);
        $this->assertFalse($service->canSend($confirmed));
        $this->assertFalse($service->canRetry($confirmed));
        $this->assertSame(0, $confirmed->getConnection()->transactionLevel());
        Http::assertSentCount(2);

        $before = $confirmed->getAttributes();
        $job->failed(new RuntimeException('Late failure after successful retry'));
        $this->assertSame($before, $log->fresh()->getAttributes());
        $job->handle($service);
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(2);
    }


    public function test_post_sql_finalization_failure_rolls_back_and_prevents_resend(): void
    {
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.post-sql-failure']]]);
        $log = $this->makeWhatsappLog();
        $log->update(['provider' => 'FAKE']);
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');
        $dispatcher = WhatsappLog::getEventDispatcher();
        WhatsappLog::setEventDispatcher(clone $dispatcher);
        $failureTriggered = false;

        try {
            WhatsappLog::updated(function (WhatsappLog $updated) use ($log, &$failureTriggered): void {
                if ($updated->id !== $log->id || $updated->outbound_state !== 'CONFIRMED') {
                    return;
                }
                $failureTriggered = true;
                $this->assertGreaterThan(0, $updated->getConnection()->transactionLevel());
                $persisted = $updated->fresh();
                $this->assertSame('CONFIRMED', $persisted->outbound_state);
                $this->assertSame('SUCCESS', $persisted->status);
                $this->assertSame('wamid.post-sql-failure', $persisted->provider_message_id);
                throw new RuntimeException('Simulated post-SQL finalization failure.');
            });

            try {
                $job->handle($service);
                $this->fail('Post-SQL finalization failure must propagate.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Simulated post-SQL finalization failure.', $exception->getMessage());
            }
        } finally {
            WhatsappLog::setEventDispatcher($dispatcher);
        }

        $this->assertTrue($failureTriggered);
        $updated = $log->fresh();
        $this->assertSame(0, $updated->getConnection()->transactionLevel());
        $this->assertFalse($updated->getConnection()->getPdo()->inTransaction());
        $this->assertSame('META_CLOUD', $updated->provider);
        $this->assertSame('IN_FLIGHT', $updated->outbound_state);
        $this->assertSame('PENDING', $updated->status);
        $this->assertSame(1, $updated->attempt_count);
        $this->assertNotNull($updated->outbound_started_at);
        $this->assertFalse($updated->outbound_retryable);
        $this->assertNull($updated->provider_message_id);
        $this->assertNull($updated->delivery_status);
        $this->assertNull($updated->sent_at);
        $this->assertNull($updated->failed_at);
        $this->assertFalse($service->canSend($updated));
        $this->assertFalse($service->canRetry($updated));
        Http::assertSentCount(1);

        $before = $updated->getAttributes();
        $job->failed(new RuntimeException('Late failure callback'));
        $this->assertSame($before, $log->fresh()->getAttributes());
        $job->handle($service);
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(1);

        config()->set('whatsapp.provider', 'fake');
        $fake = new WhatsappService(app(\App\Services\WhatsApp\FakeWhatsAppProvider::class));
        $this->assertFalse($fake->canSend($log));
        $job->handle($fake);
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(1);
    }


    public function test_finalization_failure_prevents_resend(): void
    {
        $this->fakeMetaResponse(['messages' => [['id' => 'wamid.persistence-failure']]]);
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappService::class);
        $job = new SendWhatsappTemplateJob($log->id, 'registration_success');
        $this->mock(\App\Services\WhatsappOutboundFinalizationService::class)->shouldReceive('finalize')->once()->andThrow(new \LogicException('Simulated finalization failure'));
        try {
            $job->handle($service);
            $this->fail('Finalization failure must propagate.');
        } catch (\LogicException $exception) {
            $this->assertSame('Simulated finalization failure', $exception->getMessage());
        }
        $updated = $log->fresh();
        $this->assertSame('IN_FLIGHT', $updated->outbound_state);
        $this->assertSame('PENDING', $updated->status);
        $this->assertSame(1, $updated->attempt_count);
        $this->assertFalse($service->canSend($updated));
        $before = $updated->getAttributes();
        $job->failed(new RuntimeException('Late failure'));
        $job->handle($service);
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(1);
        config()->set('whatsapp.provider', 'fake');
        $fake = new WhatsappService(app(\App\Services\WhatsApp\FakeWhatsAppProvider::class));
        $this->assertFalse($fake->canSend($log));
        $job->handle($fake);
        $this->assertSame($before, $log->fresh()->getAttributes());
        Http::assertSentCount(1);
    }
}
