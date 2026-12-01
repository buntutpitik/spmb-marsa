<?php

namespace App\Services;

use App\Enums\WhatsappOutboundState as State;
use App\Models\WhatsappLog;
use LogicException;

class WhatsappOutboundClaimService
{
    public function isEligible(WhatsappLog $log, int $maxAttempts = 3): bool
    {
        if ($maxAttempts <= 0
            || $log->attempt_count < 0
            || $log->attempt_count >= $maxAttempts
            || $log->status === 'SUCCESS') {
            return false;
        }

        if ($log->outbound_state === null) {
            return $log->status === 'PENDING'
                && $log->attempt_count === 0
                && $log->outbound_started_at === null
                && $log->outbound_retryable === null;
        }

        $state = State::tryFrom($log->outbound_state);

        return $state !== null
            && $state->allowsRetry()
            && $state->canTransitionTo(State::IN_FLIGHT)
            && $log->status === 'FAILED'
            && $log->attempt_count > 0
            && $log->outbound_started_at !== null
            && $log->outbound_retryable === true;
    }

    public function claim(WhatsappLog $log, int $maxAttempts = 3): ?WhatsappLog
    {
        $connection = $log->getConnection();

        if ($connection->transactionLevel() !== 0
            || $connection->getPdo()->inTransaction()) {
            throw new LogicException(
                'WhatsApp outbound claim requires an independent transaction.'
            );
        }

        return $connection->transaction(function () use ($log, $maxAttempts) {
            $current = $log->newQuery()
                ->lockForUpdate()
                ->find($log->getKey());

            if ($current === null || ! $this->isEligible($current, $maxAttempts)) {
                return null;
            }

            $current->fill([
                'provider' => 'META_CLOUD',
                'outbound_state' => State::IN_FLIGHT->value,
                'outbound_started_at' => now(),
                'outbound_retryable' => false,
                'attempt_count' => $current->attempt_count + 1,
                'status' => 'PENDING',
                'error_message' => null,
                'failed_at' => null,
            ]);

            if (! $current->save()) {
                throw new LogicException('WhatsApp outbound claim could not be persisted.');
            }

            return $current->refresh();
        });
    }
}
