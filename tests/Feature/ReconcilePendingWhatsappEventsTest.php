<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReconcilePendingWhatsappEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.enabled', false);
        config()->set('services.whatsapp.meta.phone_number_id', '123456789');
        Http::preventStrayRequests();
        Http::fake([]);
    }

    private function makeLog(string $messageId, array $attributes = []): WhatsappLog
    {
        return WhatsappLog::create(array_merge([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Recovery test message.',
            'provider' => 'META_CLOUD',
            'status' => 'SUCCESS',
            'provider_message_id' => $messageId,
            'delivery_status' => 'ACCEPTED',
        ], $attributes));
    }

    private function makePendingEvent(string $messageId, string $phoneNumberId = '123456789', int $timestamp = 1795680000): WhatsappWebhookEvent
    {
        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => $phoneNumberId],
                        'statuses' => [[
                            'id' => $messageId,
                            'status' => 'delivered',
                            'timestamp' => (string) $timestamp,
                        ]],
                    ],
                ]],
            ]],
        ];

        $result = app(WhatsappWebhookService::class)->processPayload($payload);
        $this->assertSame(1, $result['unmatched']);

        return WhatsappWebhookEvent::query()
            ->where('provider_message_id', $messageId)
            ->where('phone_number_id', $phoneNumberId)
            ->sole();
    }

    public function test_command_recovers_exact_case_variant_of_historical_fake_id(): void
    {
        $event = $this->makePendingEvent('FAKE-MESSAGE-ID');
        $log = $this->makeLog('FAKE-MESSAGE-ID');
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertSame($log->id, $event->fresh()->whatsapp_log_id);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(1, $event->fresh()->recovery_attempt_count);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        $this->assertSame('SUCCESS', $log->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_case_mismatch_does_not_consume_recovery_batch_limit(): void
    {
        $mismatch = $this->makePendingEvent('wamid.CaseSensitive', '123456789', 1795680000);
        $wrongLog = $this->makeLog('wamid.casesensitive');
        $valid = $this->makePendingEvent('wamid.valid', '123456789', 1795680001);
        $validLog = $this->makeLog('wamid.valid');
        $this->artisan('whatsapp:reconcile-pending --limit=1')->assertExitCode(0);
        $this->assertNull($mismatch->fresh()->processed_at);
        $this->assertNull($mismatch->fresh()->whatsapp_log_id);
        $this->assertSame(0, $mismatch->fresh()->recovery_attempt_count);
        $this->assertSame('ACCEPTED', $wrongLog->fresh()->delivery_status);
        $this->assertNotNull($valid->fresh()->processed_at);
        $this->assertSame($validLog->id, $valid->fresh()->whatsapp_log_id);
        $this->assertSame(1, $valid->fresh()->recovery_attempt_count);
        $this->assertSame('DELIVERED', $validLog->fresh()->delivery_status);
        Http::assertNothingSent();
    }


    public function test_command_recovers_matching_pending_event(): void
    {
        $event = $this->makePendingEvent('wamid.recovery');
        $log = $this->makeLog('wamid.recovery');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        $this->assertNotNull($log->fresh()->delivered_at);
        $this->assertSame($log->id, $event->fresh()->whatsapp_log_id);
        $this->assertNotNull($event->fresh()->processed_at);
        Http::assertNothingSent();
    }

    public function test_command_preserves_event_without_matching_log(): void
    {
        $event = $this->makePendingEvent('wamid.unmatched');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        Http::assertNothingSent();
    }

    public function test_command_is_idempotent(): void
    {
        $event = $this->makePendingEvent('wamid.idempotent');
        $log = $this->makeLog('wamid.idempotent');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $processedAt = $event->fresh()->processed_at;
        $deliveredAt = $log->fresh()->delivered_at;

        $this->assertNotNull($processedAt);
        $this->assertNotNull($deliveredAt);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertSame(1, WhatsappWebhookEvent::query()->count());
        $this->assertTrue($processedAt->equalTo($event->fresh()->processed_at));
        $this->assertTrue($deliveredAt->equalTo($log->fresh()->delivered_at));
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_command_excludes_other_phone_number_ids(): void
    {
        $event = $this->makePendingEvent('wamid.other-phone', '987654321');
        $log = $this->makeLog('wamid.other-phone');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        Http::assertNothingSent();
    }

    public function test_command_excludes_non_meta_provider(): void
    {
        $event = $this->makePendingEvent('wamid.fake-provider');
        $log = $this->makeLog('wamid.fake-provider', ['provider' => 'FAKE']);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        Http::assertNothingSent();
    }

    public function test_command_excludes_log_without_success_status(): void
    {
        $event = $this->makePendingEvent('wamid.pending-log');
        $log = $this->makeLog('wamid.pending-log', [
            'status' => 'PENDING',
            'delivery_status' => null,
        ]);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertSame('PENDING', $log->fresh()->status);
        $this->assertNull($log->fresh()->delivery_status);
        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        Http::assertNothingSent();
    }

    public function test_command_respects_batch_limit(): void
    {
        $first = $this->makePendingEvent('wamid.batch-first', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.batch-second', '123456789', 1795680001);
        $third = $this->makePendingEvent('wamid.batch-third', '123456789', 1795680002);
        $this->makeLog('wamid.batch-first');
        $this->makeLog('wamid.batch-second');
        $this->makeLog('wamid.batch-third');

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 2])->assertExitCode(0);

        $this->assertNotNull($first->fresh()->processed_at);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertNull($third->fresh()->processed_at);
        $this->assertSame(2, WhatsappWebhookEvent::query()->whereNotNull('processed_at')->count());
        Http::assertNothingSent();
    }

    public function test_command_recovers_remaining_events_in_next_batch(): void
    {
        $first = $this->makePendingEvent('wamid.next-first', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.next-second', '123456789', 1795680001);
        $this->makeLog('wamid.next-first');
        $this->makeLog('wamid.next-second');

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);
        $this->assertNotNull($first->fresh()->processed_at);
        $this->assertNull($second->fresh()->processed_at);

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame(2, WhatsappWebhookEvent::query()->whereNotNull('processed_at')->count());
        Http::assertNothingSent();
    }

    public function test_command_rejects_zero_limit(): void
    {
        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 0])
            ->expectsOutput('Limit must be between 1 and 1000.')
            ->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_command_rejects_limit_above_maximum(): void
    {
        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1001])
            ->expectsOutput('Limit must be between 1 and 1000.')
            ->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_command_rejects_non_numeric_limit(): void
    {
        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 'invalid'])
            ->expectsOutput('Limit must be between 1 and 1000.')
            ->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_command_requires_configured_phone_number_id(): void
    {
        $event = $this->makePendingEvent('wamid.missing-config');
        $log = $this->makeLog('wamid.missing-config');
        config()->set('services.whatsapp.meta.phone_number_id', null);

        $this->artisan('whatsapp:reconcile-pending')
            ->expectsOutput('WhatsApp phone number ID is not configured.')
            ->assertExitCode(1);

        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_command_preserves_case_sensitive_matching(): void
    {
        $event = $this->makePendingEvent('wamid.CaseSensitive');
        $log = $this->makeLog('wamid.casesensitive');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_command_preserves_ambiguous_message_id(): void
    {
        $event = $this->makePendingEvent('wamid.ambiguous-recovery');
        $first = $this->makeLog('wamid.ambiguous-recovery');
        $second = $this->makeLog('wamid.ambiguous-recovery');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $first->fresh()->delivery_status);
        $this->assertSame('ACCEPTED', $second->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_command_continues_after_event_processing_failure(): void
    {
        $first = $this->makePendingEvent('wamid.failure-first', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.failure-second', '123456789', 1795680001);
        $firstLog = $this->makeLog('wamid.failure-first');
        $secondLog = $this->makeLog('wamid.failure-second');
        $realService = app(WhatsappWebhookService::class);

        $mock = $this->mock(WhatsappWebhookService::class);
        $mock->shouldReceive('processStoredEvent')->once()->with($first->id)
            ->andThrow(new \RuntimeException('Sensitive simulated failure'));
        $mock->shouldReceive('processStoredEvent')->once()->with($second->id)
            ->andReturnUsing(fn ($id) => $realService->processStoredEvent($id));

        \Illuminate\Support\Facades\Log::shouldReceive('error')->once()
            ->with('WhatsApp pending event recovery failed.', [
                'webhook_event_id' => $first->id,
                'exception_type' => \RuntimeException::class,
            ]);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(1);

        $this->assertNull($first->fresh()->processed_at);
        $this->assertNull($first->fresh()->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $firstLog->fresh()->delivery_status);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame($secondLog->id, $second->fresh()->whatsapp_log_id);
        $this->assertSame('DELIVERED', $secondLog->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_command_continues_after_logging_failure(): void
    {
        $first = $this->makePendingEvent('wamid.logging-first', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.logging-second', '123456789', 1795680001);
        $this->makeLog('wamid.logging-first');
        $secondLog = $this->makeLog('wamid.logging-second');
        $realService = app(WhatsappWebhookService::class);

        $mock = $this->mock(WhatsappWebhookService::class);
        $mock->shouldReceive('processStoredEvent')->once()->with($first->id)
            ->andThrow(new \RuntimeException('Simulated processing failure'));
        $mock->shouldReceive('processStoredEvent')->once()->with($second->id)
            ->andReturnUsing(fn ($id) => $realService->processStoredEvent($id));

        \Illuminate\Support\Facades\Log::shouldReceive('error')->once()
            ->andThrow(new \RuntimeException('Simulated logging failure'));

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(1);

        $this->assertNull($first->fresh()->processed_at);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame($secondLog->id, $second->fresh()->whatsapp_log_id);
        $this->assertSame('DELIVERED', $secondLog->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_successful_recovery_records_attempt_metadata(): void
    {
        $event = $this->makePendingEvent('wamid.metadata-success');
        $log = $this->makeLog('wamid.metadata-success');
        $this->freezeTime();

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $event->refresh();
        $this->assertSame(1, $event->recovery_attempt_count);
        $this->assertNotNull($event->recovery_last_attempt_at);
        $this->assertSame(now()->getTimestamp(), $event->recovery_last_attempt_at->getTimestamp());
        $this->assertNotNull($event->processed_at);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_failed_recovery_preserves_attempt_metadata(): void
    {
        $event = $this->makePendingEvent('wamid.metadata-failure');
        $log = $this->makeLog('wamid.metadata-failure');
        $this->freezeTime();

        $mock = $this->mock(WhatsappWebhookService::class);
        $mock->shouldReceive('processStoredEvent')->once()->with($event->id)
            ->andThrow(new \RuntimeException('Simulated recovery failure'));

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(1);

        $event->refresh();
        $this->assertSame(1, $event->recovery_attempt_count);
        $this->assertNotNull($event->recovery_last_attempt_at);
        $this->assertSame(now()->getTimestamp(), $event->recovery_last_attempt_at->getTimestamp());
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_ambiguous_recovery_records_attempt_metadata(): void
    {
        $event = $this->makePendingEvent('wamid.metadata-ambiguous');
        $first = $this->makeLog('wamid.metadata-ambiguous');
        $second = $this->makeLog('wamid.metadata-ambiguous');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $event->refresh();
        $this->assertSame(1, $event->recovery_attempt_count);
        $this->assertNotNull($event->recovery_last_attempt_at);
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $first->fresh()->delivery_status);
        $this->assertSame('ACCEPTED', $second->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_unmatched_event_without_candidate_keeps_default_metadata(): void
    {
        $event = $this->makePendingEvent('wamid.metadata-no-candidate');

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $event->refresh();
        $this->assertSame(0, $event->recovery_attempt_count);
        $this->assertNull($event->recovery_last_attempt_at);
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        Http::assertNothingSent();
    }

    public function test_processed_event_does_not_increment_recovery_metadata_again(): void
    {
        $event = $this->makePendingEvent('wamid.metadata-idempotent');
        $this->makeLog('wamid.metadata-idempotent');
        $this->freezeTime();

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $event->refresh();
        $this->assertSame(1, $event->recovery_attempt_count);
        $attemptedAt = $event->recovery_last_attempt_at->getTimestamp();

        $this->travel(1)->minutes();
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $event->refresh();
        $this->assertSame(1, $event->recovery_attempt_count);
        $this->assertSame($attemptedAt, $event->recovery_last_attempt_at->getTimestamp());
        $this->assertNotNull($event->processed_at);
        Http::assertNothingSent();
    }

    public function test_ambiguous_event_does_not_starve_next_batch(): void
    {
        $first = $this->makePendingEvent('wamid.rotation-ambiguous', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.rotation-valid', '123456789', 1795680001);
        $this->makeLog('wamid.rotation-ambiguous');
        $this->makeLog('wamid.rotation-ambiguous');
        $log = $this->makeLog('wamid.rotation-valid');
        $this->freezeTime();

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);
        $this->assertSame(1, $first->fresh()->recovery_attempt_count);
        $this->assertNull($first->fresh()->processed_at);
        $this->assertSame(0, $second->fresh()->recovery_attempt_count);

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);
        $this->assertSame(1, $first->fresh()->recovery_attempt_count);
        $this->assertSame(1, $second->fresh()->recovery_attempt_count);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_repeated_failure_does_not_starve_other_events(): void
    {
        $first = $this->makePendingEvent('wamid.rotation-failed', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.rotation-second', '123456789', 1795680001);
        $third = $this->makePendingEvent('wamid.rotation-third', '123456789', 1795680002);
        $firstLog = $this->makeLog('wamid.rotation-failed');
        $secondLog = $this->makeLog('wamid.rotation-second');
        $thirdLog = $this->makeLog('wamid.rotation-third');
        $realService = app(WhatsappWebhookService::class);
        $this->freezeTime();

        $mock = $this->mock(WhatsappWebhookService::class);
        $mock->shouldReceive('processStoredEvent')->twice()->with($first->id)
            ->andThrow(new \RuntimeException('Persistent simulated failure'));
        $mock->shouldReceive('processStoredEvent')->once()->with($second->id)
            ->andReturnUsing(fn ($id) => $realService->processStoredEvent($id));
        $mock->shouldReceive('processStoredEvent')->once()->with($third->id)
            ->andReturnUsing(fn ($id) => $realService->processStoredEvent($id));

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(1);
        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);
        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);
        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(1);

        $this->assertSame(2, $first->fresh()->recovery_attempt_count);
        $this->assertNull($first->fresh()->processed_at);
        $this->assertSame('ACCEPTED', $firstLog->fresh()->delivery_status);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertNotNull($third->fresh()->processed_at);
        $this->assertSame('DELIVERED', $secondLog->fresh()->delivery_status);
        $this->assertSame('DELIVERED', $thirdLog->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_equal_attempt_timestamps_prioritize_lower_attempt_count(): void
    {
        $first = $this->makePendingEvent('wamid.rotation-tie-first', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.rotation-tie-second', '123456789', 1795680001);
        $this->makeLog('wamid.rotation-tie-first');
        $log = $this->makeLog('wamid.rotation-tie-second');
        $this->freezeTime();

        $first->update(['recovery_attempt_count' => 5, 'recovery_last_attempt_at' => now()]);
        $second->update(['recovery_attempt_count' => 2, 'recovery_last_attempt_at' => now()]);

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);

        $this->assertSame(5, $first->fresh()->recovery_attempt_count);
        $this->assertNull($first->fresh()->processed_at);
        $this->assertSame(3, $second->fresh()->recovery_attempt_count);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_failed_event_can_be_recovered_in_later_attempt(): void
    {
        $event = $this->makePendingEvent('wamid.rotation-retry');
        $log = $this->makeLog('wamid.rotation-retry');
        $realService = app(WhatsappWebhookService::class);
        $this->freezeTime();

        $mock = $this->mock(WhatsappWebhookService::class);
        $mock->shouldReceive('processStoredEvent')->once()->with($event->id)->ordered()
            ->andThrow(new \RuntimeException('Transient simulated failure'));
        $mock->shouldReceive('processStoredEvent')->once()->with($event->id)->ordered()
            ->andReturnUsing(fn ($id) => $realService->processStoredEvent($id));

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(1);
        $event->refresh();
        $this->assertSame(1, $event->recovery_attempt_count);
        $this->assertNull($event->processed_at);
        $firstAttempt = $event->recovery_last_attempt_at->getTimestamp();

        $this->travel(1)->minutes();
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $event->refresh();
        $this->assertSame(2, $event->recovery_attempt_count);
        $this->assertGreaterThan($firstAttempt, $event->recovery_last_attempt_at->getTimestamp());
        $this->assertNotNull($event->processed_at);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_never_attempted_event_has_priority(): void
    {
        $first = $this->makePendingEvent('wamid.priority-attempted', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.priority-new', '123456789', 1795680001);
        $firstLog = $this->makeLog('wamid.priority-attempted');
        $secondLog = $this->makeLog('wamid.priority-new');
        $this->freezeTime();

        $first->update([
            'recovery_attempt_count' => 1,
            'recovery_last_attempt_at' => now()->subDay(),
        ]);

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);

        $this->assertSame(1, $first->fresh()->recovery_attempt_count);
        $this->assertNull($first->fresh()->processed_at);
        $this->assertSame('ACCEPTED', $firstLog->fresh()->delivery_status);
        $this->assertSame(1, $second->fresh()->recovery_attempt_count);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame('DELIVERED', $secondLog->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_oldest_attempt_timestamp_has_priority_over_attempt_count(): void
    {
        $first = $this->makePendingEvent('wamid.priority-recent', '123456789', 1795680000);
        $second = $this->makePendingEvent('wamid.priority-oldest', '123456789', 1795680001);
        $firstLog = $this->makeLog('wamid.priority-recent');
        $secondLog = $this->makeLog('wamid.priority-oldest');
        $this->freezeTime();

        $first->update([
            'recovery_attempt_count' => 1,
            'recovery_last_attempt_at' => now()->subMinute(),
        ]);
        $second->update([
            'recovery_attempt_count' => 10,
            'recovery_last_attempt_at' => now()->subHour(),
        ]);

        $this->artisan('whatsapp:reconcile-pending', ['--limit' => 1])->assertExitCode(0);

        $this->assertSame(1, $first->fresh()->recovery_attempt_count);
        $this->assertNull($first->fresh()->processed_at);
        $this->assertSame('ACCEPTED', $firstLog->fresh()->delivery_status);
        $this->assertSame(11, $second->fresh()->recovery_attempt_count);
        $this->assertNotNull($second->fresh()->processed_at);
        $this->assertSame('DELIVERED', $secondLog->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_command_excludes_historical_fake_id(): void
    {
        $event = $this->makePendingEvent('fake-message-id');
        $log = $this->makeLog('fake-message-id');
        $before = $log->fresh()->getAttributes();
        $eventBefore = $event->fresh()->getAttributes();
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertSame($before, $log->fresh()->getAttributes());
        $this->assertSame($eventBefore, $event->fresh()->getAttributes());
        $this->assertSame(0, $event->fresh()->recovery_attempt_count);
        Http::assertNothingSent();
    }

    public function test_command_preserves_mixed_status_duplicate(): void
    {
        $event = $this->makePendingEvent('wamid.mixed-status');
        $first = $this->makeLog('wamid.mixed-status');
        $second = $this->makeLog('wamid.mixed-status', ['status' => 'PENDING', 'delivery_status' => null]);
        $a = $first->fresh()->getAttributes();
        $b = $second->fresh()->getAttributes();
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertSame($a, $first->fresh()->getAttributes());
        $this->assertSame($b, $second->fresh()->getAttributes());
        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        $this->assertSame(1, $event->fresh()->recovery_attempt_count);
        Http::assertNothingSent();
    }
}
