<?php

namespace Tests\Feature;

use App\Enums\WhatsappOutboundState as State;
use App\Models\WhatsappLog;
use App\Services\WhatsappOutboundClaimService;
use App\Services\WhatsappOutboundFinalizationService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappOutboundFinalizationTest extends TestCase
{
    use SafeDatabaseMigrations;

    public static function finalizationCases(): array
    {
        return [
            'confirmed' => [State::CONFIRMED, 'SUCCESS', 'wamid.FINALIZATION', false, 'ACCEPTED'],
            'ambiguous success' => [State::UNCERTAIN, 'SUCCESS', null, false, null],
            'uncertain failure' => [State::UNCERTAIN, 'FAILED', null, false, null],
            'retryable failure' => [State::RETRYABLE_FAILURE, 'FAILED', null, true, null],
            'permanent failure' => [State::PERMANENT_FAILURE, 'FAILED', null, false, null],
        ];
    }

    #[DataProvider('finalizationCases')]
    public function test_finalization_state_matrix(
        State $state,
        string $status,
        ?string $messageId,
        bool $retryable,
        ?string $deliveryStatus
    ): void {
        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message' => 'Outbound finalization test',
            'provider' => 'FAKE',
        ]);

        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);
        $this->assertNotNull($claimed);
        $this->assertSame(State::IN_FLIGHT->value, $claimed->outbound_state);
        $startedAt = $claimed->getRawOriginal('outbound_started_at');
        $this->assertNotNull($startedAt);

        $error = $state === State::CONFIRMED ? null : 'Sanitized outbound error.';

        $result = app(WhatsappOutboundFinalizationService::class)->finalize($claimed, $state, [
            'status' => $status,
            'provider_message_id' => $messageId,
            'response' => '{}',
            'error_message' => $error,
            'provider' => 'FAKE',
            'attempt_count' => 99,
            'outbound_retryable' => ! $retryable,
            'sent_at' => '2000-01-01 00:00:00',
            'failed_at' => '2000-01-01 00:00:00',
        ]);

        $this->assertSame($state->value, $result->outbound_state);
        $this->assertSame($status, $result->status);
        $this->assertSame($retryable, $result->outbound_retryable);
        $this->assertSame($messageId, $result->provider_message_id);
        $this->assertSame($deliveryStatus, $result->delivery_status);
        $this->assertSame('META_CLOUD', $result->provider);
        $this->assertSame(1, $result->attempt_count);
        $this->assertSame($startedAt, $result->getRawOriginal('outbound_started_at'));
        $this->assertSame('{}', $result->response);
        $this->assertSame($error, $result->error_message);
        $this->assertSame($state === State::CONFIRMED, $result->sent_at !== null);
        $this->assertSame($status === 'FAILED', $result->failed_at !== null);
        $this->assertNotSame('2000-01-01 00:00:00', $result->getRawOriginal('sent_at'));
        $this->assertNotSame('2000-01-01 00:00:00', $result->getRawOriginal('failed_at'));
        $this->assertSame($result->getAttributes(), $log->fresh()->getAttributes());
        $this->assertSame(0, $result->getConnection()->transactionLevel());
        $this->assertFalse($result->getConnection()->getPdo()->inTransaction());
    }

    public function test_invalid_transition_is_rejected(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Invalid transition']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Invalid WhatsApp outbound finalization state.');

        app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::IN_FLIGHT, []);
    }

    public function test_confirmed_state_rejects_invalid_message_id(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Invalid ID']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Confirmed WhatsApp outbound requires a valid message ID.');

        app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::CONFIRMED, ['status' => 'SUCCESS', 'provider_message_id' => 'fake-message-id']);
    }

    public function test_confirmed_state_rejects_inconsistent_status(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Status mismatch']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Inconsistent WhatsApp outbound finalization status.');

        app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::CONFIRMED, ['status' => 'FAILED', 'provider_message_id' => 'wamid.invalid']);
    }

    public function test_retryable_state_rejects_success_status(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Retry mismatch']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Inconsistent WhatsApp outbound finalization status.');

        app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::RETRYABLE_FAILURE, ['status' => 'SUCCESS']);
    }

    public function test_stale_claim_cannot_finalize_newer_state(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Stale claim']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);
        WhatsappLog::query()->whereKey($log->id)->update(['outbound_state' => State::RETRYABLE_FAILURE->value, 'status' => 'FAILED', 'outbound_retryable' => true]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('WhatsApp outbound claim is no longer current.');

        app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::CONFIRMED, ['status' => 'SUCCESS', 'provider_message_id' => 'wamid.stale']);
    }

    public function test_successful_finalization_cannot_be_overwritten(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Final success protection']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);
        $service = app(WhatsappOutboundFinalizationService::class);
        $success = $service->finalize($claimed, State::CONFIRMED, ['status' => 'SUCCESS', 'provider_message_id' => 'wamid.final']);
        $before = $success->getAttributes();

        $result = $service->finalize($claimed, State::UNCERTAIN, ['status' => 'FAILED', 'error_message' => 'Late failure']);

        $this->assertSame($before, $result->getAttributes());
        $this->assertSame('SUCCESS', $result->status);
        $this->assertSame('wamid.final', $result->provider_message_id);
        $this->assertNull($result->error_message);
    }

    public function test_persistence_failure_rolls_back_finalization(): void
    {
        $log = WhatsappLog::create(['phone' => '081234567890', 'message' => 'Finalization rollback']);
        $claimed = app(WhatsappOutboundClaimService::class)->claim($log);
        $this->assertNotNull($claimed);

        $before = $log->fresh()->getAttributes();
        $originalDispatcher = WhatsappLog::getEventDispatcher();
        $dispatcher = clone $originalDispatcher;
        WhatsappLog::setEventDispatcher($dispatcher);

        $dispatcher->listen('eloquent.saving: '.WhatsappLog::class, function (WhatsappLog $model) {
            if ($model->outbound_state === State::CONFIRMED->value) {
                return false;
            }
        });

        try {
            try {
                app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::CONFIRMED, [
                    'status' => 'SUCCESS',
                    'provider_message_id' => 'wamid.rollback',
                ]);
                $this->fail('Expected finalization persistence failure.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound finalization could not be persisted.', $exception->getMessage());
            }
        } finally {
            WhatsappLog::setEventDispatcher($originalDispatcher);
        }

        $fresh = $log->fresh();
        $this->assertSame($before, $fresh->getAttributes());
        $this->assertSame(State::IN_FLIGHT->value, $fresh->outbound_state);
        $this->assertSame('PENDING', $fresh->status);
        $this->assertSame(1, $fresh->attempt_count);
        $this->assertSame(0, $fresh->getConnection()->transactionLevel());
        $this->assertFalse($fresh->getConnection()->getPdo()->inTransaction());

        $recovered = app(WhatsappOutboundFinalizationService::class)->finalize($claimed, State::CONFIRMED, [
            'status' => 'SUCCESS',
            'provider_message_id' => 'wamid.rollback.recovered',
        ]);

        $this->assertSame(State::CONFIRMED->value, $recovered->outbound_state);
        $this->assertSame('SUCCESS', $recovered->status);
        $this->assertSame('wamid.rollback.recovered', $recovered->provider_message_id);
        $this->assertSame(1, $recovered->attempt_count);
    }
}
