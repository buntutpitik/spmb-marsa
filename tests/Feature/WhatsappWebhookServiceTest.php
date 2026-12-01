<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsappWebhookServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.meta.phone_number_id' => '987654321']);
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

    private function makeStatus(string $status = 'sent', string $id = 'wamid.test', string $timestamp = '1795680000'): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'timestamp' => $timestamp,
        ];
    }

    public function test_extracts_all_supported_delivery_statuses(): void
    {
        $service = app(WhatsappWebhookService::class);
        $events = $service->extractEvents($this->payload([
            $this->makeStatus('sent'),
            $this->makeStatus('delivered'),
            $this->makeStatus('read'),
            $this->makeStatus('failed'),
        ]));

        $this->assertCount(4, $events);
        $this->assertSame(['SENT', 'DELIVERED', 'READ', 'FAILED'], array_column($events, 'delivery_status'));
    }

    public function test_normalizes_event_identity_and_timestamp(): void
    {
        $event = app(WhatsappWebhookService::class)->extractEvents($this->payload([$this->makeStatus()]))[0];

        $this->assertSame('wamid.test', $event['provider_message_id']);
        $this->assertSame('987654321', $event['phone_number_id']);
        $this->assertSame('status', $event['event_type']);
        $this->assertSame(1795680000, $event['event_at']->getTimestamp());
        $this->assertSame(0, $event['event_at']->getOffset());
    }

    public function test_ignores_unsupported_statuses(): void
    {
        $events = app(WhatsappWebhookService::class)->extractEvents($this->payload([
            $this->makeStatus('unknown'),
            $this->makeStatus('deleted'),
        ]));

        $this->assertSame([], $events);
    }

    public function test_ignores_invalid_message_ids_and_timestamps(): void
    {
        $events = app(WhatsappWebhookService::class)->extractEvents($this->payload([
            $this->makeStatus('sent', ''),
            $this->makeStatus('sent', str_repeat('x', 151)),
            $this->makeStatus('sent', 'wamid.test', 'invalid'),
            $this->makeStatus('sent', 'wamid.test', '0'),
            $this->makeStatus('sent', 'wamid.test', '2147483648'),
        ]));

        $this->assertSame([], $events);
    }

    public function test_extracts_failure_code_without_sensitive_error_details(): void
    {
        $status = $this->makeStatus('failed');
        $status['recipient_id'] = '6281234567890';
        $status['errors'] = [['code' => 131026, 'message' => 'Sensitive details']];
        $event = app(WhatsappWebhookService::class)->extractEvents($this->payload([$status]))[0];

        $this->assertSame('131026', $event['error_code']);
        $this->assertNull($event['error_message']);
        $this->assertArrayNotHasKey('recipient_id', $event['payload']);
        $this->assertArrayNotHasKey('errors', $event['payload']);
    }

    public function test_event_hash_is_deterministic(): void
    {
        $service = app(WhatsappWebhookService::class);
        $event = $service->extractEvents($this->payload([$this->makeStatus()]))[0];
        $hash = $service->buildEventHash($event);

        $this->assertSame(64, strlen($hash));
        $this->assertSame($hash, $service->buildEventHash(array_reverse($event, true)));
    }

    public function test_event_hash_changes_when_identity_changes(): void
    {
        $service = app(WhatsappWebhookService::class);
        $events = $service->extractEvents($this->payload([
            $this->makeStatus(),
            $this->makeStatus('delivered'),
            $this->makeStatus('sent', 'wamid.other'),
            $this->makeStatus('sent', 'wamid.test', '1795680001'),
        ]));

        $hashes = array_map(fn (array $event): string => $service->buildEventHash($event), $events);
        $this->assertCount(4, array_unique($hashes));

        $event = $events[0];
        $event['phone_number_id'] = '111111111';
        $this->assertNotSame($hashes[0], $service->buildEventHash($event));

        $event = $events[0];
        $event['error_code'] = '131026';
        $this->assertNotSame($hashes[0], $service->buildEventHash($event));
    }

    public function test_persists_unmatched_event(): void
    {
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));

        $this->assertSame(['received' => 1, 'processed' => 0, 'duplicate' => 0, 'unmatched' => 1], $result);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $event = WhatsappWebhookEvent::query()->firstOrFail();
        $this->assertSame('wamid.test', $event->provider_message_id);
        $this->assertSame('987654321', $event->phone_number_id);
        $this->assertSame('SENT', $event->delivery_status);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
    }

    public function test_persisted_event_preserves_unix_timestamp(): void
    {
        app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));
        $event = WhatsappWebhookEvent::query()->firstOrFail();

        $this->assertSame(1795680000, $event->event_at->getTimestamp());
    }

    public function test_persists_only_filtered_payload(): void
    {
        $status = $this->makeStatus('failed');
        $status['recipient_id'] = '6281234567890';
        $status['errors'] = [['code' => 131026, 'message' => 'Sensitive details']];
        app(WhatsappWebhookService::class)->processPayload($this->payload([$status]));
        $event = WhatsappWebhookEvent::query()->firstOrFail();

        $this->assertSame('131026', $event->error_code);
        $this->assertNull($event->error_message);
        $this->assertSame([
            'id' => 'wamid.test',
            'status' => 'failed',
            'timestamp' => '1795680000',
            'phone_number_id' => '987654321',
            'error_code' => '131026',
        ], $event->payload);
    }

    public function test_duplicate_unmatched_event_does_not_create_another_record(): void
    {
        $service = app(WhatsappWebhookService::class);
        $payload = $this->payload([$this->makeStatus()]);
        $service->processPayload($payload);
        $original = WhatsappWebhookEvent::query()->firstOrFail();
        $result = $service->processPayload($payload);

        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertSame($original->id, WhatsappWebhookEvent::query()->firstOrFail()->id);
        $this->assertSame(['received' => 1, 'processed' => 0, 'duplicate' => 0, 'unmatched' => 1], $result);
    }

    public function test_distinct_events_for_same_message_are_persisted_separately(): void
    {
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([
            $this->makeStatus('sent'),
            $this->makeStatus('delivered'),
            $this->makeStatus('read'),
        ]));

        $this->assertDatabaseCount('whatsapp_webhook_events', 3);
        $this->assertSame(3, $result['received']);
        $this->assertSame(3, $result['unmatched']);
        $this->assertSame(3, WhatsappWebhookEvent::query()->distinct()->count('event_hash'));
    }

    private function makeWhatsappLog(array $attributes = []): WhatsappLog
    {
        return WhatsappLog::query()->create(array_merge([
            'phone' => '6281234567890',
            'message' => 'Webhook test',
            'provider' => 'META_CLOUD',
            'status' => 'SUCCESS',
            'provider_message_id' => 'wamid.test',
            'delivery_status' => 'ACCEPTED',
        ], $attributes));
    }

    public function test_matches_event_to_meta_log(): void
    {
        $log = $this->makeWhatsappLog();
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));
        $event = WhatsappWebhookEvent::query()->firstOrFail();

        $this->assertSame(['received' => 1, 'processed' => 1, 'duplicate' => 0, 'unmatched' => 0], $result);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('SENT', $log->fresh()->delivery_status);
        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertSame(1795680000, $log->fresh()->delivery_sent_at->getTimestamp());
    }

    public function test_does_not_match_different_message_id(): void
    {
        $log = $this->makeWhatsappLog(['provider_message_id' => 'wamid.other']);
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));

        $this->assertSame(1, $result['unmatched']);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->whatsapp_log_id);
    }

    public function test_does_not_match_non_meta_provider(): void
    {
        $log = $this->makeWhatsappLog(['provider' => 'FAKE']);
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));

        $this->assertSame(1, $result['unmatched']);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->whatsapp_log_id);
    }

    public function test_message_id_matching_is_case_sensitive(): void
    {
        $log = $this->makeWhatsappLog(['provider_message_id' => 'wamid.TEST']);
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));

        $this->assertSame(1, $result['unmatched']);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->whatsapp_log_id);
    }

    public function test_does_not_match_ambiguous_message_id(): void
    {
        $first = $this->makeWhatsappLog();
        $second = $this->makeWhatsappLog();
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));

        $this->assertSame(1, $result['unmatched']);
        $this->assertSame('ACCEPTED', $first->fresh()->delivery_status);
        $this->assertSame('ACCEPTED', $second->fresh()->delivery_status);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->whatsapp_log_id);
    }

    public function test_processed_event_is_idempotent(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $payload = $this->payload([$this->makeStatus()]);
        $service->processPayload($payload);
        $original = WhatsappWebhookEvent::query()->firstOrFail();
        $result = $service->processPayload($payload);

        $this->assertSame(['received' => 1, 'processed' => 0, 'duplicate' => 1, 'unmatched' => 0], $result);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertSame($original->id, WhatsappWebhookEvent::query()->firstOrFail()->id);
        $this->assertSame('SENT', $log->fresh()->delivery_status);
    }

    public function test_complete_delivery_lifecycle(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('sent', 'wamid.test', '1795680000')]));
        $this->assertSame('SENT', $log->fresh()->delivery_status);
        $service->processPayload($this->payload([$this->makeStatus('delivered', 'wamid.test', '1795680060')]));
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        $service->processPayload($this->payload([$this->makeStatus('read', 'wamid.test', '1795680120')]));
        $log->refresh();

        $this->assertSame('READ', $log->delivery_status);
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame(1795680000, $log->delivery_sent_at->getTimestamp());
        $this->assertSame(1795680060, $log->delivered_at->getTimestamp());
        $this->assertSame(1795680120, $log->read_at->getTimestamp());
        $this->assertSame(1795680120, $log->delivery_updated_at->getTimestamp());
        $this->assertDatabaseCount('whatsapp_webhook_events', 3);
    }

    public function test_accepted_can_transition_directly_to_read(): void
    {
        $log = $this->makeWhatsappLog();
        app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus('read')]));
        $log->refresh();

        $this->assertSame('READ', $log->delivery_status);
        $this->assertNull($log->delivery_sent_at);
        $this->assertNull($log->delivered_at);
        $this->assertSame(1795680000, $log->read_at->getTimestamp());
    }

    public function test_accepted_can_transition_to_failed(): void
    {
        $log = $this->makeWhatsappLog();
        $status = $this->makeStatus('failed');
        $status['errors'] = [['code' => 131026]];
        app(WhatsappWebhookService::class)->processPayload($this->payload([$status]));
        $log->refresh();

        $this->assertSame('FAILED', $log->delivery_status);
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('131026', $log->delivery_error_code);
        $this->assertSame(1795680000, $log->delivery_failed_at->getTimestamp());
        $this->assertNull($log->failed_at);
    }

    public function test_sent_can_transition_to_failed(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('sent')]));
        $status = $this->makeStatus('failed', 'wamid.test', '1795680060');
        $status['errors'] = [['code' => 131047]];
        $service->processPayload($this->payload([$status]));
        $log->refresh();

        $this->assertSame('FAILED', $log->delivery_status);
        $this->assertSame('131047', $log->delivery_error_code);
        $this->assertSame(1795680000, $log->delivery_sent_at->getTimestamp());
        $this->assertSame(1795680060, $log->delivery_failed_at->getTimestamp());
        $this->assertSame('SUCCESS', $log->status);
    }

    public function test_failed_can_recover_to_delivered(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $status = $this->makeStatus('failed');
        $status['errors'] = [['code' => 131026]];
        $service->processPayload($this->payload([$status]));
        $service->processPayload($this->payload([$this->makeStatus('delivered', 'wamid.test', '1795680060')]));
        $log->refresh();

        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertNull($log->delivery_error_code);
        $this->assertNull($log->delivery_error_message);
        $this->assertSame(1795680000, $log->delivery_failed_at->getTimestamp());
        $this->assertSame(1795680060, $log->delivered_at->getTimestamp());
        $this->assertDatabaseHas('whatsapp_webhook_events', ['whatsapp_log_id' => $log->id, 'delivery_status' => 'FAILED', 'error_code' => '131026']);
    }

    public function test_failed_can_recover_directly_to_read(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $status = $this->makeStatus('failed');
        $status['errors'] = [['code' => 131026]];
        $service->processPayload($this->payload([$status]));
        $service->processPayload($this->payload([$this->makeStatus('read', 'wamid.test', '1795680060')]));
        $log->refresh();

        $this->assertSame('READ', $log->delivery_status);
        $this->assertNull($log->delivery_error_code);
        $this->assertSame(1795680000, $log->delivery_failed_at->getTimestamp());
        $this->assertSame(1795680060, $log->read_at->getTimestamp());
        $this->assertSame('SUCCESS', $log->status);
    }

    public function test_late_sent_does_not_regress_read(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('read', 'wamid.test', '1795680120')]));
        $service->processPayload($this->payload([$this->makeStatus('sent')]));
        $log->refresh();

        $this->assertSame('READ', $log->delivery_status);
        $this->assertSame(1795680000, $log->delivery_sent_at->getTimestamp());
        $this->assertSame(1795680120, $log->read_at->getTimestamp());
        $this->assertSame(1795680120, $log->delivery_updated_at->getTimestamp());
    }

    public function test_late_sent_does_not_regress_delivered(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('delivered', 'wamid.test', '1795680060')]));
        $service->processPayload($this->payload([$this->makeStatus('sent')]));
        $log->refresh();

        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertSame(1795680000, $log->delivery_sent_at->getTimestamp());
        $this->assertSame(1795680060, $log->delivery_updated_at->getTimestamp());
    }

    public function test_late_failure_does_not_regress_delivered(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('delivered', 'wamid.test', '1795680060')]));
        $status = $this->makeStatus('failed');
        $status['errors'] = [['code' => 131026]];
        $service->processPayload($this->payload([$status]));
        $log->refresh();

        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertNull($log->delivery_error_code);
        $this->assertSame(1795680000, $log->delivery_failed_at->getTimestamp());
        $this->assertSame(1795680060, $log->delivery_updated_at->getTimestamp());
    }

    public function test_failure_does_not_regress_read_even_with_newer_timestamp(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('read')]));
        $status = $this->makeStatus('failed', 'wamid.test', '1795680120');
        $status['errors'] = [['code' => 131026]];
        $service->processPayload($this->payload([$status]));
        $log->refresh();

        $this->assertSame('READ', $log->delivery_status);
        $this->assertNull($log->delivery_error_code);
        $this->assertSame(1795680000, $log->read_at->getTimestamp());
        $this->assertSame(1795680120, $log->delivery_failed_at->getTimestamp());
        $this->assertSame(1795680120, $log->delivery_updated_at->getTimestamp());
    }

    public function test_repeated_status_preserves_earliest_timestamp(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus('sent', 'wamid.test', '1795680060')]));
        $service->processPayload($this->payload([$this->makeStatus('sent')]));
        $service->processPayload($this->payload([$this->makeStatus('sent', 'wamid.test', '1795680120')]));
        $log->refresh();

        $this->assertSame('SENT', $log->delivery_status);
        $this->assertSame(1795680000, $log->delivery_sent_at->getTimestamp());
        $this->assertSame(1795680120, $log->delivery_updated_at->getTimestamp());
        $this->assertDatabaseCount('whatsapp_webhook_events', 3);
    }

    public function test_latest_failure_code_survives_out_of_order_events(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $newer = $this->makeStatus('failed', 'wamid.test', '1795680120');
        $newer['errors'] = [['code' => 131047]];
        $older = $this->makeStatus('failed');
        $older['errors'] = [['code' => 131026]];
        $service->processPayload($this->payload([$newer]));
        $service->processPayload($this->payload([$older]));
        $log->refresh();

        $this->assertSame('FAILED', $log->delivery_status);
        $this->assertSame('131047', $log->delivery_error_code);
        $this->assertSame(1795680000, $log->delivery_failed_at->getTimestamp());
        $this->assertSame(1795680120, $log->delivery_updated_at->getTimestamp());
    }

    public function test_failure_code_tie_is_deterministic(): void
    {
        $service = app(WhatsappWebhookService::class);
        foreach (['wamid.first', 'wamid.second'] as $index => $messageId) {
            $log = $this->makeWhatsappLog(['provider_message_id' => $messageId]);
            $first = $this->makeStatus('failed', $messageId);
            $first['errors'] = [['code' => 131026]];
            $second = $this->makeStatus('failed', $messageId);
            $second['errors'] = [['code' => 131047]];
            $statuses = [$first, $second];
            $events = $service->extractEvents($this->payload($statuses));
            $expected = strcmp($service->buildEventHash($events[0]), $service->buildEventHash($events[1])) > 0 ? '131026' : '131047';
            $service->processPayload($this->payload($index === 0 ? $statuses : array_reverse($statuses)));
            $this->assertSame('FAILED', $log->fresh()->delivery_status);
            $this->assertSame($expected, $log->fresh()->delivery_error_code);
        }
    }

    public function test_reconciles_event_received_before_message_id(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => '987654321']);
        $log = $this->makeWhatsappLog(['provider_message_id' => null]);
        $service = app(WhatsappWebhookService::class);
        $initial = $service->processPayload($this->payload([$this->makeStatus('delivered')]));
        $this->assertSame(1, $initial['unmatched']);
        $log->update(['provider_message_id' => 'wamid.test']);
        $result = $service->reconcilePendingEvents('wamid.test');
        $event = WhatsappWebhookEvent::query()->firstOrFail();

        $this->assertSame(['received' => 1, 'processed' => 1, 'duplicate' => 0, 'unmatched' => 0], $result);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        $this->assertSame(1795680000, $log->fresh()->delivered_at->getTimestamp());
    }

    public function test_reconciles_multiple_pending_events(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => '987654321']);
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([
            $this->makeStatus('read', 'wamid.test', '1795680120'),
            $this->makeStatus('sent'),
            $this->makeStatus('delivered', 'wamid.test', '1795680060'),
        ]));
        $log = $this->makeWhatsappLog();
        $result = $service->reconcilePendingEvents('wamid.test');
        $log->refresh();

        $this->assertSame(3, $result['processed']);
        $this->assertSame(3, WhatsappWebhookEvent::query()->where('whatsapp_log_id', $log->id)->whereNotNull('processed_at')->count());
        $this->assertSame('READ', $log->delivery_status);
        $this->assertSame(1795680000, $log->delivery_sent_at->getTimestamp());
        $this->assertSame(1795680060, $log->delivered_at->getTimestamp());
        $this->assertSame(1795680120, $log->read_at->getTimestamp());
    }

    public function test_reconciliation_is_idempotent(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => '987654321']);
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus()]));
        $log = $this->makeWhatsappLog();
        $service->reconcilePendingEvents('wamid.test');
        $original = WhatsappWebhookEvent::query()->firstOrFail();
        $result = $service->reconcilePendingEvents('wamid.test');

        $this->assertSame(['received' => 0, 'processed' => 0, 'duplicate' => 0, 'unmatched' => 0], $result);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertEquals($original->processed_at, $original->fresh()->processed_at);
        $this->assertSame('SENT', $log->fresh()->delivery_status);
    }

    public function test_reconciliation_excludes_other_phone_number_ids(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => '111111111']);
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus()]));
        $log = $this->makeWhatsappLog();
        $result = $service->reconcilePendingEvents('wamid.test');

        $this->assertSame(0, $result['received']);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->processed_at);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
    }

    public function test_reconciliation_preserves_event_when_log_is_missing(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => '987654321']);
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus()]));
        $result = $service->reconcilePendingEvents('wamid.test');

        $this->assertSame(['received' => 1, 'processed' => 0, 'duplicate' => 0, 'unmatched' => 1], $result);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->processed_at);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->whatsapp_log_id);
    }

    public function test_reconciliation_requires_configured_phone_number_id(): void
    {
        config(['services.whatsapp.meta.phone_number_id' => null]);
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus()]));
        $log = $this->makeWhatsappLog();
        $result = $service->reconcilePendingEvents('wamid.test');

        $this->assertSame(0, $result['received']);
        $this->assertNull(WhatsappWebhookEvent::query()->firstOrFail()->processed_at);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
    }

    public function test_automatic_reconciliation_limits_batch_and_recovers_remainder(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([]);
        $service = app(WhatsappWebhookService::class);
        $statuses = [];
        for ($i = 0; $i < 105; $i++) {
            $statuses[] = $this->makeStatus('delivered', 'wamid.test', (string) (1795680000 + $i));
        }
        $initial = $service->processPayload($this->payload($statuses));
        $this->assertSame(105, $initial['unmatched']);
        $log = $this->makeWhatsappLog();
        $result = $service->reconcilePendingEvents('wamid.test');
        $this->assertSame(['received' => 100, 'processed' => 100, 'duplicate' => 0, 'unmatched' => 0], $result);
        $this->assertSame(100, WhatsappWebhookEvent::query()->where('whatsapp_log_id', $log->id)->whereNotNull('processed_at')->count());
        $this->assertSame(5, WhatsappWebhookEvent::query()->whereNull('processed_at')->whereNull('whatsapp_log_id')->count());
        $this->assertSame(1795680100, WhatsappWebhookEvent::query()->whereNull('processed_at')->orderBy('event_at')->firstOrFail()->event_at->getTimestamp());
        $this->artisan('whatsapp:reconcile-pending --limit=100')->assertExitCode(0);
        $this->assertSame(105, WhatsappWebhookEvent::query()->where('whatsapp_log_id', $log->id)->whereNotNull('processed_at')->count());
        $this->assertSame(0, WhatsappWebhookEvent::query()->whereNull('processed_at')->count());
        $this->assertSame(5, WhatsappWebhookEvent::query()->where('recovery_attempt_count', 1)->count());
        $this->assertDatabaseCount('whatsapp_webhook_events', 105);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_automatic_reconciliation_matches_exact_ids_before_batch_limit(): void
    {
        $service = app(WhatsappWebhookService::class);
        $statuses = [];
        for ($i = 0; $i < 100; $i++) {
            $statuses[] = $this->makeStatus('sent', 'WAMID.TEST', (string) (1795680000 + $i));
        }
        $statuses[] = $this->makeStatus('delivered', 'wamid.test', '1795680200');
        $this->assertSame(101, $service->processPayload($this->payload($statuses))['unmatched']);
        $log = $this->makeWhatsappLog();
        $result = $service->reconcilePendingEvents('wamid.test');
        $this->assertSame(['received' => 1, 'processed' => 1, 'duplicate' => 0, 'unmatched' => 0], $result);
        $this->assertSame(100, WhatsappWebhookEvent::query()->whereNull('processed_at')->whereNull('whatsapp_log_id')->count());
        $this->assertSame(1, WhatsappWebhookEvent::query()->where('whatsapp_log_id', $log->id)->whereNotNull('processed_at')->count());
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
    }

    public function test_completed_automatic_and_manual_batches_remain_idempotent(): void
    {
        $service = app(WhatsappWebhookService::class);
        $statuses = [];
        for ($i = 0; $i < 101; $i++) {
            $statuses[] = $this->makeStatus('read', 'wamid.test', (string) (1795680000 + $i));
        }
        $service->processPayload($this->payload($statuses));
        $log = $this->makeWhatsappLog();
        $this->assertSame(100, $service->reconcilePendingEvents('wamid.test')['processed']);
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $before = WhatsappWebhookEvent::query()->orderBy('id')->get()->toArray();
        $logBefore = $log->fresh()->toArray();
        $this->assertSame(['received' => 0, 'processed' => 0, 'duplicate' => 0, 'unmatched' => 0], $service->reconcilePendingEvents('wamid.test'));
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertSame($before, WhatsappWebhookEvent::query()->orderBy('id')->get()->toArray());
        $this->assertSame($logBefore, $log->fresh()->toArray());
        $this->assertDatabaseCount('whatsapp_webhook_events', 101);
    }

    public function test_automatic_reconciliation_rejects_oversized_phone_id(): void
    {
        $service = app(WhatsappWebhookService::class);
        $service->processPayload($this->payload([$this->makeStatus()]));
        $log = $this->makeWhatsappLog();
        config(['services.whatsapp.meta.phone_number_id' => str_repeat('1', 51)]);
        $this->assertSame(['received' => 0, 'processed' => 0, 'duplicate' => 0, 'unmatched' => 0], $service->reconcilePendingEvents('wamid.test'));
        $this->assertNull(WhatsappWebhookEvent::query()->sole()->processed_at);
        $this->assertNull(WhatsappWebhookEvent::query()->sole()->whatsapp_log_id);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
    }


    private function simulateEventUpdateFailure(callable $callback): void
    {
        $original = WhatsappWebhookEvent::getEventDispatcher();
        $isolated = clone $original;
        WhatsappWebhookEvent::setEventDispatcher($isolated);
        try {
            WhatsappWebhookEvent::updating(function (): void {
                throw new \RuntimeException('Simulated webhook processing failure');
            });
            $callback();
        } finally {
            WhatsappWebhookEvent::setEventDispatcher($original);
        }
    }

    public function test_processing_failure_rolls_back_log_update(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $payload = $this->payload([$this->makeStatus()]);
        $caught = false;
        try {
            $this->simulateEventUpdateFailure(fn () => $service->processPayload($payload));
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated webhook processing failure', $exception->getMessage());
            $caught = true;
        }
        $this->assertTrue($caught);
        $log->refresh();
        $event = WhatsappWebhookEvent::query()->firstOrFail();

        $this->assertSame('ACCEPTED', $log->delivery_status);
        $this->assertSame('SUCCESS', $log->status);
        $this->assertNull($log->delivery_sent_at);
        $this->assertNull($log->delivery_updated_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
    }

    public function test_pending_event_can_be_reprocessed_after_transaction_failure(): void
    {
        $log = $this->makeWhatsappLog();
        $service = app(WhatsappWebhookService::class);
        $payload = $this->payload([$this->makeStatus()]);
        $caught = false;
        try {
            $this->simulateEventUpdateFailure(fn () => $service->processPayload($payload));
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated webhook processing failure', $exception->getMessage());
            $caught = true;
        }
        $this->assertTrue($caught);
        $original = WhatsappWebhookEvent::query()->firstOrFail();
        $this->assertNull($original->processed_at);
        $result = $service->processPayload($payload);
        $event = $original->fresh();

        $this->assertSame(['received' => 1, 'processed' => 1, 'duplicate' => 0, 'unmatched' => 0], $result);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('SENT', $log->fresh()->delivery_status);
        $this->assertSame(1795680000, $log->fresh()->delivery_sent_at->getTimestamp());
    }

    public function test_historical_fake_id_is_not_matched(): void
    {
        $log = $this->makeWhatsappLog(['provider_message_id' => 'fake-message-id']);
        $before = $log->fresh()->getAttributes();
        $service = app(WhatsappWebhookService::class);
        $result = $service->processPayload($this->payload([$this->makeStatus('sent', 'fake-message-id')]));
        $this->assertSame(1, $result['unmatched']);
        $this->assertSame(0, $service->reconcilePendingEvents('fake-message-id')['received']);
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertSame('unmatched', $service->processStoredEvent($event->id));
        $this->assertNull($event->fresh()->processed_at);
        $this->assertNull($event->fresh()->whatsapp_log_id);
        $this->assertSame($before, $log->fresh()->getAttributes());
    }

    public static function nonSuccessStatuses(): array
    {
        return [['PENDING'], ['FAILED']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonSuccessStatuses')]
    public function test_non_success_log_is_not_matched(string $status): void
    {
        $log = $this->makeWhatsappLog(['status' => $status, 'delivery_status' => null]);
        $before = $log->fresh()->getAttributes();
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));
        $this->assertSame(1, $result['unmatched']);
        $this->assertSame($before, $log->fresh()->getAttributes());
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
    }

    public function test_mixed_status_duplicate_is_ambiguous(): void
    {
        $first = $this->makeWhatsappLog();
        $second = $this->makeWhatsappLog(['status' => 'PENDING', 'delivery_status' => null]);
        $a = $first->fresh()->getAttributes();
        $b = $second->fresh()->getAttributes();
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus()]));
        $this->assertSame(1, $result['unmatched']);
        $this->assertSame($a, $first->fresh()->getAttributes());
        $this->assertSame($b, $second->fresh()->getAttributes());
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
    }

    public function test_direct_matching_requires_configured_phone_identity(): void
    {
        $log = $this->makeWhatsappLog();
        $before = $log->fresh()->getAttributes();
        $service = app(WhatsappWebhookService::class);
        foreach ([null, '111111111', '987654321 '] as $phoneId) {
            config(['services.whatsapp.meta.phone_number_id' => $phoneId]);
            $result = $service->processPayload($this->payload([$this->makeStatus()]));
            $this->assertSame(1, $result['unmatched']);
            $this->assertSame($before, $log->fresh()->getAttributes());
        }
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
    }

    public function test_message_id_with_edge_whitespace_is_rejected(): void
    {
        $service = app(WhatsappWebhookService::class);
        foreach ([' wamid.test', 'wamid.test '] as $id) {
            $payload = $this->payload([$this->makeStatus('sent', $id)]);
            $this->assertFalse($service->validatePayload($payload));
            $this->assertSame([], $service->extractEvents($payload));
            $this->assertSame(0, $service->processPayload($payload)['received']);
        }
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
    }

    public function test_valid_meta_id_with_fake_prefix_is_not_excluded(): void
    {
        $log = $this->makeWhatsappLog(['provider_message_id' => 'fake-prefix-valid-meta-id']);
        $result = app(WhatsappWebhookService::class)->processPayload($this->payload([$this->makeStatus('sent', 'fake-prefix-valid-meta-id')]));
        $this->assertSame(1, $result['processed']);
        $this->assertSame('SENT', $log->fresh()->delivery_status);
        $this->assertSame($log->id, WhatsappWebhookEvent::query()->sole()->whatsapp_log_id);
    }
}
