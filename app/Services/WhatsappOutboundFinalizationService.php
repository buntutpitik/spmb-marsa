<?php

namespace App\Services;

use App\Enums\WhatsappOutboundState as State;
use App\Models\WhatsappLog;
use LogicException;

class WhatsappOutboundFinalizationService
{
    public function finalize(
        WhatsappLog $claimed,
        State $state,
        array $updates
    ): WhatsappLog {
        if (! State::IN_FLIGHT->canTransitionTo($state)) {
            throw new LogicException('Invalid WhatsApp outbound finalization state.');
        }

        $connection = $claimed->getConnection();

        if ($connection->transactionLevel() !== 0
            || $connection->getPdo()->inTransaction()) {
            throw new LogicException('WhatsApp outbound finalization requires an independent transaction.');
        }

        return $connection->transaction(function () use ($claimed, $state, $updates) {
            $current = $claimed->newQuery()
                ->lockForUpdate()
                ->findOrFail($claimed->getKey());

            if ($current->status === 'SUCCESS') {
                return $current;
            }

            if ($current->outbound_state !== State::IN_FLIGHT->value
                || $claimed->outbound_state !== State::IN_FLIGHT->value
                || $current->attempt_count !== $claimed->attempt_count
                || $current->status !== 'PENDING') {
                throw new LogicException('WhatsApp outbound claim is no longer current.');
            }

            $allowed = array_intersect_key($updates, array_flip([
                'status',
                'provider_message_id',
                'response',
                'error_message',
            ]));

            $status = $allowed['status'] ?? null;

            if (! in_array($status, ['SUCCESS', 'FAILED'], true)
                || ($state === State::CONFIRMED && $status !== 'SUCCESS')
                || (in_array($state, [State::RETRYABLE_FAILURE, State::PERMANENT_FAILURE], true)
                    && $status !== 'FAILED')) {
                throw new LogicException('Inconsistent WhatsApp outbound finalization status.');
            }

            $messageId = $allowed['provider_message_id'] ?? null;

            if ($state === State::CONFIRMED) {
                if (! is_string($messageId)
                    || trim($messageId) === ''
                    || trim($messageId) !== $messageId
                    || strlen($messageId) > 150
                    || $messageId === 'fake-message-id') {
                    throw new LogicException('Confirmed WhatsApp outbound requires a valid message ID.');
                }

                if ($current->delivery_status === null) {
                    $allowed['delivery_status'] = 'ACCEPTED';
                }
            } else {
                $allowed['provider_message_id'] = null;
                $allowed['sent_at'] = null;
            }

            $allowed['sent_at'] = $state === State::CONFIRMED ? now() : null;
            $allowed['failed_at'] = $status === 'FAILED' ? now() : null;

            if ($state === State::UNCERTAIN && $status === 'SUCCESS') {
                $allowed['delivery_status'] = null;
            }

            $current->fill(array_merge($allowed, [
                'provider' => 'META_CLOUD',
                'outbound_state' => $state->value,
                'outbound_retryable' => $state->allowsRetry(),
            ]));

            if (! $current->save()) {
                throw new LogicException('WhatsApp outbound finalization could not be persisted.');
            }

            return $current->refresh();
        });
    }
}
