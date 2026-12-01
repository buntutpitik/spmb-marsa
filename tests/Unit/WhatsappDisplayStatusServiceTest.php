<?php

namespace Tests\Unit;

use App\Models\WhatsappLog;
use App\Services\WhatsappDisplayStatusService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsappDisplayStatusServiceTest extends TestCase
{
    public static function cases(): array
    {
        $success = ['status' => 'SUCCESS', 'provider_message_id' => 'wamid.test'];
        $guard = ['attempt_count' => 1, 'outbound_started_at' => '2026-12-01 11:59:00', 'outbound_retryable' => false];
        $confirmed = array_merge($success, $guard, ['outbound_state' => 'CONFIRMED']);
        $retry = array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'RETRYABLE_FAILURE', 'outbound_retryable' => true]);
        return [
            'waiting' => [[], 'WAITING'],
            'processing' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT']), 'PROCESSING'],
            'stale boundary' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'outbound_started_at' => '2026-12-01 11:55:00']), 'VERIFY'],
            'future claim' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'outbound_started_at' => '2026-12-01 12:01:00']), 'VERIFY'],
            'missing claim time' => [['outbound_state' => 'IN_FLIGHT'], 'VERIFY'],
            'accepted' => [array_merge($confirmed, ['delivery_status' => 'ACCEPTED']), 'ACCEPTED'],
            'sent' => [array_merge($confirmed, ['delivery_status' => 'SENT']), 'SENT'],
            'delivered' => [array_merge($confirmed, ['delivery_status' => 'DELIVERED']), 'DELIVERED'],
            'read' => [array_merge($confirmed, ['delivery_status' => 'READ']), 'READ'],
            'delivery failed' => [array_merge($confirmed, ['delivery_status' => 'FAILED']), 'DELIVERY_FAILED'],
            'retryable' => [$retry, 'RETRYABLE_FAILURE'],
            'retry exhausted' => [array_merge($retry, ['attempt_count' => 3]), 'OUTBOUND_FAILED'],
            'permanent failure' => [array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE']), 'OUTBOUND_FAILED'],
            'uncertain success' => [array_merge($success, ['outbound_state' => 'UNCERTAIN']), 'VERIFY'],
            'uncertain failure' => [['status' => 'FAILED', 'outbound_state' => 'UNCERTAIN'], 'VERIFY'],
            'fake success' => [array_merge($success, ['provider' => 'FAKE']), 'FAKE_SUCCESS'],
            'historical fake' => [array_merge($success, ['provider_message_id' => 'fake-message-id', 'delivery_status' => 'READ']), 'FAKE_SUCCESS'],
            'historical success' => [$success, 'UNKNOWN'],
            'historical delivered' => [array_merge($success, ['delivery_status' => 'DELIVERED']), 'DELIVERED'],
            'historical pending attempted' => [['attempt_count' => 1], 'VERIFY'],
            'historical failure' => [['status' => 'FAILED'], 'VERIFY'],
            'unknown state' => [['outbound_state' => 'INVALID'], 'VERIFY'],
            'partial guard' => [['outbound_retryable' => false], 'VERIFY'],
            'confirmed fake id' => [array_merge($confirmed, ['provider_message_id' => 'fake-message-id', 'delivery_status' => 'READ']), 'VERIFY'],
            'confirmed missing delivery' => [$confirmed, 'VERIFY'],
            'invalid message id' => [array_merge($success, ['provider_message_id' => ' wamid.test', 'delivery_status' => 'READ']), 'UNKNOWN'],
            'unknown provider' => [array_merge($success, ['provider' => 'other', 'delivery_status' => 'READ']), 'UNKNOWN'],
            'DS01 confirmed missing started' => [array_merge($confirmed, ['outbound_started_at' => null, 'delivery_status' => 'READ']), 'VERIFY'],
            'DS02 confirmed retryable' => [array_merge($confirmed, ['outbound_retryable' => true, 'delivery_status' => 'READ']), 'VERIFY'],
            'DS03 confirmed zero attempt' => [array_merge($confirmed, ['attempt_count' => 0, 'delivery_status' => 'READ']), 'VERIFY'],
            'DS04 confirmed excessive attempt' => [array_merge($confirmed, ['attempt_count' => 4, 'delivery_status' => 'READ']), 'VERIFY'],
            'DS05 confirmed future claim' => [array_merge($confirmed, ['outbound_started_at' => '2026-12-01 12:00:01', 'delivery_status' => 'READ']), 'VERIFY'],
            'DS06 processing fake provider' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'provider' => 'FAKE']), 'VERIFY'],
            'DS07 retry fake provider' => [array_merge($retry, ['provider' => 'FAKE']), 'VERIFY'],
            'DS08 retry excessive attempt' => [array_merge($retry, ['attempt_count' => 4]), 'VERIFY'],
            'DS09 retry future claim' => [array_merge($retry, ['outbound_started_at' => '2026-12-01 12:00:01']), 'VERIFY'],
            'DS10 permanent missing metadata' => [['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE'], 'VERIFY'],
            'DS11 permanent retryable' => [array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE', 'outbound_retryable' => true]), 'VERIFY'],
            'DS12 permanent fake provider' => [array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE', 'provider' => 'FAKE']), 'VERIFY'],
            'DS13 waiting delivery evidence' => [['delivery_status' => 'READ'], 'VERIFY'],
            'DS14 waiting message id' => [['provider_message_id' => 'wamid.test'], 'VERIFY'],
            'DS15 processing delivery evidence' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'delivery_status' => 'READ']), 'VERIFY'],
            'DS16 processing message id' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'provider_message_id' => 'wamid.test']), 'VERIFY'],
            'DS17 retry message id' => [array_merge($retry, ['provider_message_id' => 'wamid.test']), 'VERIFY'],
            'DS18 retry delivery evidence' => [array_merge($retry, ['delivery_status' => 'READ']), 'VERIFY'],
            'DS19 permanent message id' => [array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE', 'provider_message_id' => 'wamid.test']), 'VERIFY'],
            'DS20 permanent delivery evidence' => [array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE', 'delivery_status' => 'READ']), 'VERIFY'],
            'boundary before stale' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'outbound_started_at' => '2026-12-01 11:54:59']), 'VERIFY'],
            'boundary after stale' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'outbound_started_at' => '2026-12-01 11:55:01']), 'PROCESSING'],
            'boundary exact now' => [array_merge($guard, ['outbound_state' => 'IN_FLIGHT', 'outbound_started_at' => '2026-12-01 12:00:00']), 'PROCESSING'],
        ];
    }

    #[DataProvider('cases')]
    public function test_display_status(array $attributes, string $expected): void
    {
        $log = new WhatsappLog($attributes);
        $before = $log->getAttributes();
        $now = \Illuminate\Support\Carbon::parse('2026-12-01 12:00:00');
        $service = new WhatsappDisplayStatusService();
        $this->assertSame($expected, $service->resolve($log, $now));
        $this->assertArrayHasKey($expected, WhatsappDisplayStatusService::LABELS);
        $this->assertSame($before, $log->getAttributes());
    }
}
