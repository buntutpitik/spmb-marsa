<?php

namespace App\Services;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class WhatsappWebhookService
{
    private const SUPPORTED_STATUSES = [
        'sent' => 'SENT',
        'delivered' => 'DELIVERED',
        'read' => 'READ',
        'failed' => 'FAILED',
    ];

    public function validatePayload(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? [];
                if (! array_key_exists('statuses', $value)) {
                    continue;
                }

                $statuses = $value['statuses'];
                $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

                if (! is_array($statuses) || ! array_is_list($statuses)
                    || ! is_string($phoneNumberId) || trim($phoneNumberId) === '' || trim($phoneNumberId) !== $phoneNumberId
                    || strlen($phoneNumberId) > 50) {
                    return false;
                }

                foreach ($statuses as $status) {
                    if (! is_array($status)
                        || ! is_string($status['status'] ?? null)
                        || trim($status['status']) === '') {
                        return false;
                    }

                    if (! isset(self::SUPPORTED_STATUSES[$status['status']])) {
                        continue;
                    }

                    if ($this->normalizeStatus($phoneNumberId, $status) === null) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    public function processPayload(array $payload): array
    {
        $result = [
            'received' => 0,
            'processed' => 0,
            'duplicate' => 0,
            'unmatched' => 0,
        ];

        foreach ($this->extractEvents($payload) as $event) {
            $result['received']++;
            $storedEvent = $this->persistEvent($event);
            $outcome = $this->processStoredEvent($storedEvent->id);
            $result[$outcome]++;
        }

        return $result;
    }

    public const AUTOMATIC_RECONCILIATION_LIMIT = 100;

    public function reconcilePendingEvents(string $providerMessageId): array
    {
        $result = [
            'received' => 0,
            'processed' => 0,
            'duplicate' => 0,
            'unmatched' => 0,
        ];

        $phoneNumberId = config('services.whatsapp.meta.phone_number_id');

        if (trim($providerMessageId) === '' || trim($providerMessageId) !== $providerMessageId || strlen($providerMessageId) > 150 || $providerMessageId === 'fake-message-id'
            || ! is_string($phoneNumberId) || trim($phoneNumberId) === '' || trim($phoneNumberId) !== $phoneNumberId || strlen($phoneNumberId) > 50) {
            return $result;
        }

        $events = WhatsappWebhookEvent::query()
            ->where('provider_message_id', $providerMessageId)
            ->whereRaw('HEX(provider_message_id) = ?', [strtoupper(bin2hex($providerMessageId))])
            ->where('phone_number_id', $phoneNumberId)
            ->whereRaw('HEX(phone_number_id) = ?', [strtoupper(bin2hex($phoneNumberId))])
            ->whereNull('processed_at')
            ->whereNull('whatsapp_log_id')
            ->orderBy('event_at')
            ->orderBy('id')
            ->limit(self::AUTOMATIC_RECONCILIATION_LIMIT)
            ->get(['id', 'provider_message_id', 'phone_number_id']);

        foreach ($events as $event) {
            if ($event->provider_message_id !== $providerMessageId
                || $event->phone_number_id !== $phoneNumberId) {
                continue;
            }

            $result['received']++;
            $outcome = $this->processStoredEvent($event->id);
            $result[$outcome]++;
        }

        return $result;
    }

    public function processStoredEvent(int $eventId): string
    {
        return DB::transaction(function () use ($eventId): string {
            $event = WhatsappWebhookEvent::query()
                ->lockForUpdate()
                ->findOrFail($eventId);

            if ($event->processed_at !== null) {
                return 'duplicate';
            }

            $log = $this->findMatchingLog($event);

            if ($log === null) {
                return 'unmatched';
            }

            $this->applyDeliveryStatus($log, $event);

            $event->update([
                'whatsapp_log_id' => $log->id,
                'processed_at' => now(),
            ]);

            return 'processed';
        }, 3);
    }

    public function extractEvents(array $payload): array
    {
        $events = [];

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? [];
                $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;
                $statuses = $value['statuses'] ?? [];

                if (! is_string($phoneNumberId) || trim($phoneNumberId) === '' || trim($phoneNumberId) !== $phoneNumberId || strlen($phoneNumberId) > 50
                    || ! is_array($statuses) || ! array_is_list($statuses)) {
                    continue;
                }

                foreach ($statuses as $status) {
                    if (! is_array($status)) {
                        continue;
                    }

                    $event = $this->normalizeStatus($phoneNumberId, $status);

                    if ($event !== null) {
                        $events[] = $event;
                    }
                }
            }
        }

        return $events;
    }

    public function buildEventHash(array $event): string
    {
        $identity = [
            'phone_number_id' => $event['phone_number_id'],
            'provider_message_id' => $event['provider_message_id'],
            'event_type' => $event['event_type'],
            'delivery_status' => $event['delivery_status'],
            'timestamp' => $event['event_at']->getTimestamp(),
            'error_code' => $event['error_code'] ?? null,
        ];

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    private function persistEvent(array $event): WhatsappWebhookEvent
    {
        return WhatsappWebhookEvent::query()->firstOrCreate(
            ['event_hash' => $this->buildEventHash($event)],
            [
                'provider_message_id' => $event['provider_message_id'],
                'phone_number_id' => $event['phone_number_id'],
                'event_type' => $event['event_type'],
                'delivery_status' => $event['delivery_status'],
                'event_at' => $event['event_at']->setTimezone(config('app.timezone')),
                'error_code' => $event['error_code'],
                'error_message' => $event['error_message'],
                'payload' => $event['payload'],
            ]
        );
    }

    private function findMatchingLog(WhatsappWebhookEvent $event): ?WhatsappLog
    {
        $phoneNumberId = config('services.whatsapp.meta.phone_number_id');
        $messageId = $event->provider_message_id;

        if (! is_string($phoneNumberId)
            || trim($phoneNumberId) === ''
            || trim($phoneNumberId) !== $phoneNumberId
            || strlen($phoneNumberId) > 50
            || $event->phone_number_id !== $phoneNumberId
            || ! is_string($messageId)
            || trim($messageId) === ''
            || trim($messageId) !== $messageId
            || strlen($messageId) > 150
            || $messageId === 'fake-message-id') {
            return null;
        }

        $logs = WhatsappLog::query()
            ->where('provider', 'META_CLOUD')
            ->where('provider_message_id', $event->provider_message_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (WhatsappLog $log): bool =>
                $log->provider === 'META_CLOUD'
                && $log->provider_message_id === $event->provider_message_id
            );

        if ($logs->count() !== 1) {
            return null;
        }

        $log = $logs->first();

        return $log->status === 'SUCCESS' ? $log : null;
    }

    private function applyDeliveryStatus(WhatsappLog $log, WhatsappWebhookEvent $event): void
    {
        $current = $log->delivery_status;
        $incoming = $event->delivery_status;
        $eventAt = $event->event_at;

        $allowedTransitions = [
            'ACCEPTED' => ['SENT', 'DELIVERED', 'READ', 'FAILED'],
            'SENT' => ['DELIVERED', 'READ', 'FAILED'],
            'DELIVERED' => ['READ'],
            'READ' => [],
            'FAILED' => ['DELIVERED', 'READ'],
        ];

        $timestampFields = [
            'SENT' => 'delivery_sent_at',
            'DELIVERED' => 'delivered_at',
            'READ' => 'read_at',
            'FAILED' => 'delivery_failed_at',
        ];

        if (! isset($timestampFields[$incoming]) || $eventAt === null) {
            return;
        }

        $updates = [];
        $timestampField = $timestampFields[$incoming];
        $existingTimestamp = $log->{$timestampField};

        if ($existingTimestamp === null || $eventAt->lt($existingTimestamp)) {
            $updates[$timestampField] = $eventAt;
        }

        $canTransition = $current === null
            || in_array($incoming, $allowedTransitions[$current] ?? [], true);

        if ($canTransition) {
            $updates['delivery_status'] = $incoming;

            if ($incoming === 'FAILED') {
                $updates['delivery_error_code'] = $event->error_code;
                $updates['delivery_error_message'] = $event->error_message;
            } else {
                $updates['delivery_error_code'] = null;
                $updates['delivery_error_message'] = null;
            }
        }

        if ($incoming === 'FAILED' && ($updates['delivery_status'] ?? $current) === 'FAILED') {
            $latestFailure = WhatsappWebhookEvent::query()
                ->where('delivery_status', 'FAILED')
                ->where(function ($query) use ($log, $event): void {
                    $query->where(function ($processed) use ($log): void {
                        $processed->where('whatsapp_log_id', $log->id)
                            ->whereNotNull('processed_at');
                    })->orWhere('id', $event->id);
                })
                ->orderByDesc('event_at')
                ->orderByDesc('event_hash')
                ->firstOrFail();

            $updates['delivery_error_code'] = $latestFailure->error_code;
            $updates['delivery_error_message'] = $latestFailure->error_message;
        }

        if ($log->delivery_updated_at === null || $eventAt->gt($log->delivery_updated_at)) {
            $updates['delivery_updated_at'] = $eventAt;
        }

        if ($updates !== []) {
            $log->update($updates);
        }
    }

    private function normalizeStatus(string $phoneNumberId, array $status): ?array
    {
        $messageId = $status['id'] ?? null;
        $rawStatus = $status['status'] ?? null;
        $timestamp = $status['timestamp'] ?? null;

        if (! is_string($messageId) || trim($messageId) === '' || trim($messageId) !== $messageId || strlen($messageId) > 150
            || ! is_string($rawStatus) || ! isset(self::SUPPORTED_STATUSES[$rawStatus])
            || ! is_string($timestamp) || ! preg_match('/\A[0-9]{1,10}\z/', $timestamp)
            || (int) $timestamp <= 0 || (int) $timestamp > 2147483647) {
            return null;
        }

        $deliveryStatus = self::SUPPORTED_STATUSES[$rawStatus];
        $errorCode = null;

        if ($deliveryStatus === 'FAILED') {
            $errors = $status['errors'] ?? [];
            $firstError = is_array($errors) ? ($errors[0] ?? null) : null;
            $code = is_array($firstError) ? ($firstError['code'] ?? null) : null;

            if ((is_int($code) || is_string($code)) && preg_match('/\A[0-9]{1,30}\z/', (string) $code)) {
                $errorCode = (string) $code;
            }
        }

        return [
            'provider_message_id' => $messageId,
            'phone_number_id' => $phoneNumberId,
            'event_type' => 'status',
            'delivery_status' => $deliveryStatus,
            'event_at' => CarbonImmutable::createFromTimestampUTC((int) $timestamp),
            'error_code' => $errorCode,
            'error_message' => null,
            'payload' => [
                'id' => $messageId,
                'status' => $rawStatus,
                'timestamp' => (string) (int) $timestamp,
                'phone_number_id' => $phoneNumberId,
                'error_code' => $errorCode,
            ],
        ];
    }
}
