<?php

namespace App\Services;

use App\Models\WhatsappLog;
use App\Enums\WhatsappOutboundState as OutboundState;
use Illuminate\Support\Facades\DB;

use App\Contracts\WhatsAppProvider;

use InvalidArgumentException;
use Throwable;

class WhatsappService
{
    public function __construct(
        protected WhatsAppProvider $provider
    ) {
    }

    public function markSuccess(
        WhatsappLog $log,
        ?string $providerMessageId = null,
        mixed $response = null
    ): WhatsappLog {
        return DB::transaction(function () use (
            $log,
            $providerMessageId,
            $response
        ) {
            $log = WhatsappLog::query()
                ->lockForUpdate()
                ->findOrFail($log->id);

            if ($log->status === 'SUCCESS') {
                return $log;
            }

            if ($log->outbound_state !== null
                || $log->outbound_started_at !== null
                || $log->outbound_retryable !== null) {
                return $log;
            }

            $updates = [
                'status' => 'SUCCESS',
                'provider_message_id' => $providerMessageId,
                'response' => $this->normalizeResponse($response),
                'error_message' => null,
                'sent_at' => now(),
                'failed_at' => null,
            ];

            if ($this->provider instanceof MetaWhatsappProvider
                && is_string($providerMessageId)
                && trim($providerMessageId) !== ''
                && trim($providerMessageId) === $providerMessageId
                && strlen($providerMessageId) <= 150) {
                $updates['provider'] = 'META_CLOUD';

                if ($log->delivery_status === null) {
                    $updates['delivery_status'] = 'ACCEPTED';
                }
            }

            if ($this->provider instanceof \App\Services\WhatsApp\FakeWhatsAppProvider) {
                $updates['provider'] = 'FAKE';
            }

            $log->update($updates);

            return $log->refresh();
        });
    }

    private function markAmbiguousSuccess(
        WhatsappLog $log,
        mixed $response = null
    ): WhatsappLog {
        return DB::transaction(function () use ($log, $response) {
            $log = WhatsappLog::query()
                ->lockForUpdate()
                ->findOrFail($log->id);

            if ($log->status === 'SUCCESS') {
                return $log;
            }

            $log->update([
                'status' => 'SUCCESS',
                'provider_message_id' => null,
                'delivery_status' => null,
                'response' => $this->normalizeResponse($response),
                'error_message' => 'META_AMBIGUOUS_RESPONSE: Message ID tidak valid. Perlu verifikasi manual.',
                'sent_at' => null,
                'failed_at' => null,
            ]);

            return $log->refresh();
        });
    }

    public function markFailed(
        WhatsappLog $log,
        string $errorMessage,
        mixed $response = null
    ): WhatsappLog {
        return DB::transaction(function () use (
            $log,
            $errorMessage,
            $response
        ) {
            $log = WhatsappLog::query()
                ->lockForUpdate()
                ->findOrFail($log->id);

            if ($log->status === 'SUCCESS') {
                return $log;
            }

            if ($log->outbound_state !== null
                || $log->outbound_started_at !== null
                || $log->outbound_retryable !== null) {
                return $log;
            }

            $log->update([
                'status' => 'FAILED',
                'response' => $this->normalizeResponse($response),
                'error_message' => $errorMessage,
                'failed_at' => now(),
                'sent_at' => null,
            ]);

            return $log->refresh();
        });
    }

    public function beginAttempt(WhatsappLog $log): WhatsappLog
    {
        return DB::transaction(function () use ($log) {
            $log = WhatsappLog::query()
                ->lockForUpdate()
                ->findOrFail($log->id);

            if ($log->status === 'SUCCESS') {
                throw new InvalidArgumentException(
                    'Pesan WhatsApp yang sudah SUCCESS tidak boleh dikirim ulang.'
                );
            }

            if ($log->outbound_state !== null
                || $log->outbound_started_at !== null
                || $log->outbound_retryable !== null) {
                throw new \LogicException(
                    'Guarded WhatsApp log cannot use the legacy outbound path.'
                );
            }

            if ($log->attempt_count < 0
                || $log->attempt_count >= 3
                || ! in_array($log->status, ['PENDING', 'FAILED'], true)) {
                throw new \LogicException(
                    'WhatsApp log is not eligible for another legacy outbound attempt.'
                );
            }

            $log->increment('attempt_count');

            $log->update([
                'status' => 'PENDING',
                'error_message' => null,
                'failed_at' => null,
            ]);

            return $log->refresh();
        });
    }

    public function canSend(WhatsappLog $log, int $maxAttempts = 3): bool
    {
        $current = $log->fresh();

        if ($current === null || $maxAttempts <= 0
            || $current->attempt_count < 0
            || $current->attempt_count >= $maxAttempts
            || $current->status === 'SUCCESS') {
            return false;
        }

        if ($this->provider instanceof MetaWhatsappProvider) {
            return app(WhatsappOutboundClaimService::class)
                ->isEligible($current, $maxAttempts);
        }

        if ($current->outbound_state !== null
            || $current->outbound_started_at !== null
            || $current->outbound_retryable !== null) {
            return false;
        }

        return in_array($current->status, ['PENDING', 'FAILED'], true);
    }

    public function canRetry(WhatsappLog $log, int $maxAttempts = 3): bool
    {
        $current = $log->fresh();

        return $current !== null
            && $current->status === 'FAILED'
            && $this->canSend($current, $maxAttempts);
    }

    public function sendTemplate(
        WhatsappLog $log,
        string $templateName,
        string $languageCode = 'id',
        array $bodyParameters = []
    ): array {
        if ($this->provider instanceof MetaWhatsappProvider) {
            $connection = $log->getConnection();

            if ($connection->transactionLevel() !== 0
                || $connection->getPdo()->inTransaction()) {
                throw new \LogicException('WhatsApp outbound send requires an independent transaction.');
            }

            return $this->sendMetaTemplate(
                $log,
                $templateName,
                $languageCode,
                $bodyParameters
            );
        }

        $log = $this->beginAttempt($log);

        try {
            $result = $this->provider->sendTemplate(
                $log->phone,
                $templateName,
                $languageCode,
                $bodyParameters
            );

            if ($result['success'] ?? false) {
                $log = $this->markSuccess(
                    $log,
                    $result['message_id'] ?? null,
                    $result['response'] ?? null
                );

                return ['log' => $log, 'retryable' => false];
            }

            $log = $this->markFailed(
                $log,
                $result['error'] ?? 'Pengiriman WhatsApp gagal.',
                $result['response'] ?? null
            );

            return [
                'log' => $log,
                'retryable' => (bool) ($result['retryable'] ?? false),
            ];
        } catch (Throwable $exception) {
            $log = $this->markFailed($log, $exception->getMessage());

            return ['log' => $log, 'retryable' => true];
        }
    }

    private function sendMetaTemplate(
        WhatsappLog $log,
        string $templateName,
        string $languageCode,
        array $bodyParameters
    ): array {
        $log->refresh();

        if ($log->status === 'SUCCESS') {
            throw new InvalidArgumentException(
                'Pesan WhatsApp yang sudah SUCCESS tidak boleh dikirim ulang.'
            );
        }

        $claimService = app(WhatsappOutboundClaimService::class);
        $claimed = $claimService->claim($log);

        if ($claimed === null) {
            return [
                'log' => $log->fresh(),
                'retryable' => false,
            ];
        }

        try {
            $result = $this->provider->sendTemplate(
                $claimed->phone,
                $templateName,
                $languageCode,
                $bodyParameters
            );
        } catch (Throwable) {
            $result = [
                'success' => false,
                'message_id' => null,
                'error' => 'Meta WhatsApp API outcome is uncertain.',
                'response' => null,
                'outbound_state' => OutboundState::UNCERTAIN->value,
            ];
        }

        $success = (bool) ($result['success'] ?? false);
        $state = OutboundState::tryFrom(
            (string) ($result['outbound_state'] ?? '')
        );

        if ($success) {
            $messageId = $result['message_id'] ?? null;
            $validMessageId = is_string($messageId)
                && trim($messageId) !== ''
                && trim($messageId) === $messageId
                && strlen($messageId) <= 150
                && $messageId !== 'fake-message-id';

            $state = $validMessageId && ! ($result['ambiguous'] ?? false)
                ? OutboundState::CONFIRMED
                : OutboundState::UNCERTAIN;

            if ($state === OutboundState::CONFIRMED) {
                $result['message_id'] = $messageId;
            } else {
                $result['message_id'] = null;
            }
        } elseif (! in_array($state, [
            OutboundState::UNCERTAIN,
            OutboundState::RETRYABLE_FAILURE,
            OutboundState::PERMANENT_FAILURE,
        ], true)) {
            $state = OutboundState::UNCERTAIN;
        }

        $status = $success ? 'SUCCESS' : 'FAILED';

        $updatedLog = app(WhatsappOutboundFinalizationService::class)->finalize(
            $claimed,
            $state,
            [
                'status' => $status,
                'provider_message_id' => $result['message_id'] ?? null,
                'response' => $this->normalizeResponse($result['response'] ?? null),
                'error_message' => $success
                    ? (($state === OutboundState::UNCERTAIN)
                        ? 'META_AMBIGUOUS_RESPONSE: Message ID tidak valid. Perlu verifikasi manual.'
                        : null)
                    : ($result['error'] ?? 'Pengiriman WhatsApp gagal.'),
            ]
        );

        if ($state === OutboundState::CONFIRMED) {
            $this->reconcileAfterSuccess($updatedLog);
            $updatedLog->refresh();
        }

        return [
            'log' => $updatedLog,
            'retryable' => $this->canRetry($updatedLog),
        ];
    }

    private function reconcileAfterSuccess(WhatsappLog $log): void
    {
        if (! $this->provider instanceof MetaWhatsappProvider
            || $log->status !== 'SUCCESS'
            || $log->provider !== 'META_CLOUD'
            || ! is_string($log->provider_message_id)
            || trim($log->provider_message_id) === ''
            || strlen($log->provider_message_id) > 150) {
            return;
        }

        $messageId = $log->provider_message_id;
        $logId = $log->id;

        $reconcile = static function () use ($messageId, $logId): void {
            try {
                app(WhatsappWebhookService::class)
                    ->reconcilePendingEvents($messageId);
            } catch (Throwable $exception) {
                try {
                    \Illuminate\Support\Facades\Log::error(
                        'WhatsApp pending event reconciliation failed.',
                        [
                            'whatsapp_log_id' => $logId,
                            'exception_type' => get_class($exception),
                        ]
                    );
                } catch (Throwable) {
                    // Logging failure must not trigger a message resend.
                }
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($reconcile);
        } else {
            $reconcile();
        }
    }

    private function normalizeResponse(mixed $response): ?string
    {
        if ($response === null) {
            return null;
        }

        if (is_string($response)) {
            return $response;
        }

        return json_encode(
            $response,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
        );
    }
}