<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsappOutboundGuardPersistenceTest extends TestCase
{
    use RefreshDatabase;

    private function makeLog(array $attributes = []): WhatsappLog
    {
        return WhatsappLog::create(array_merge([
            'phone' => '081234567890',
            'message' => 'Outbound guard test',
        ], $attributes));
    }

    public function test_outbound_guard_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('whatsapp_logs', [
            'outbound_state',
            'outbound_started_at',
            'outbound_retryable',
        ]));
    }

    public function test_outbound_guard_defaults_to_null(): void
    {
        $log = $this->makeLog()->refresh();
        $this->assertNull($log->outbound_state);
        $this->assertNull($log->outbound_started_at);
        $this->assertNull($log->outbound_retryable);
    }

    public function test_outbound_state_can_be_persisted(): void
    {
        $log = $this->makeLog(['outbound_state' => 'IN_FLIGHT'])->refresh();
        $this->assertSame('IN_FLIGHT', $log->outbound_state);
        $this->assertDatabaseHas('whatsapp_logs', [
            'id' => $log->id,
            'outbound_state' => 'IN_FLIGHT',
        ]);
    }

    public function test_outbound_started_at_is_cast_to_datetime(): void
    {
        $time = now()->startOfSecond();
        $log = $this->makeLog(['outbound_started_at' => $time])->refresh();
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $log->outbound_started_at);
        $this->assertTrue($time->equalTo($log->outbound_started_at));
    }

    public function test_outbound_retryable_true_is_persisted(): void
    {
        $log = $this->makeLog(['outbound_retryable' => true])->refresh();
        $this->assertTrue($log->outbound_retryable);
        $this->assertDatabaseHas('whatsapp_logs', [
            'id' => $log->id,
            'outbound_retryable' => true,
        ]);
    }

    public function test_outbound_retryable_false_is_persisted(): void
    {
        $log = $this->makeLog(['outbound_retryable' => false])->refresh();
        $this->assertFalse($log->outbound_retryable);
        $this->assertDatabaseHas('whatsapp_logs', [
            'id' => $log->id,
            'outbound_retryable' => false,
        ]);
    }

    public function test_outbound_guard_can_be_reset_to_null(): void
    {
        $log = $this->makeLog([
            'outbound_state' => 'IN_FLIGHT',
            'outbound_started_at' => now(),
            'outbound_retryable' => false,
        ]);
        $log->update([
            'outbound_state' => null,
            'outbound_started_at' => null,
            'outbound_retryable' => null,
        ]);
        $log->refresh();
        $this->assertNull($log->outbound_state);
        $this->assertNull($log->outbound_started_at);
        $this->assertNull($log->outbound_retryable);
    }

    public function test_outbound_guard_does_not_change_existing_statuses(): void
    {
        $log = $this->makeLog([
            'status' => 'SUCCESS',
            'delivery_status' => 'DELIVERED',
            'provider_message_id' => 'wamid.guard.persistence',
            'attempt_count' => 1,
        ]);
        $log->update([
            'outbound_state' => 'CONFIRMED',
            'outbound_started_at' => now(),
            'outbound_retryable' => false,
        ]);
        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertSame('wamid.guard.persistence', $log->provider_message_id);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame('CONFIRMED', $log->outbound_state);
        $this->assertFalse($log->outbound_retryable);
    }
}
