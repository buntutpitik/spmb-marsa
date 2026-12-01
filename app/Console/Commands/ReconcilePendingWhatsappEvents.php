<?php

namespace App\Console\Commands;

use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappWebhookService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcilePendingWhatsappEvents extends Command
{
    public const EXECUTION_LOCK_KEY = 'whatsapp:reconcile-pending:execution';
    public const EXECUTION_LOCK_SECONDS = 900;

    protected $signature = 'whatsapp:reconcile-pending {--limit=100 : Maximum pending events to process}';

    protected $description = 'Reconcile pending WhatsApp delivery events without resending messages';

    public function handle(WhatsappWebhookService $service): int
    {
        $rawLimit = (string) $this->option('limit');

        if (! ctype_digit($rawLimit) || (int) $rawLimit < 1 || (int) $rawLimit > 1000) {
            $this->error('Limit must be between 1 and 1000.');

            return self::INVALID;
        }

        $phoneNumberId = config('services.whatsapp.meta.phone_number_id');

        if (! is_string($phoneNumberId) || trim($phoneNumberId) === '' || trim($phoneNumberId) !== $phoneNumberId || strlen($phoneNumberId) > 50) {
            $this->error('WhatsApp phone number ID is not configured.');

            return self::FAILURE;
        }

        try {
            $lock = Cache::store('database')->lock(self::EXECUTION_LOCK_KEY, self::EXECUTION_LOCK_SECONDS);
            if (! $lock->get()) {
                $this->info('Recovery skipped: another execution holds the lock.');

                return self::SUCCESS;
            }
        } catch (Throwable $exception) {
            $this->error('Unable to acquire WhatsApp recovery execution lock.');

            return self::FAILURE;
        }

        $exitCode = self::FAILURE;

        try {
            $exitCode = $this->recoverBatch($service, $phoneNumberId, (int) $rawLimit);
        } catch (Throwable $exception) {
            $this->error('WhatsApp recovery batch failed.');
        } finally {
            try {
                if (! $lock->release()) {
                    $this->error('WhatsApp recovery execution lock ownership lost.');
                    $exitCode = self::FAILURE;
                }
            } catch (Throwable $exception) {
                $this->error('Unable to release WhatsApp recovery execution lock.');
                $exitCode = self::FAILURE;
            }
        }

        return $exitCode;
    }

    private function recoverBatch(WhatsappWebhookService $service, string $phoneNumberId, int $limit): int
    {
        $events = WhatsappWebhookEvent::query()
            ->whereNull('processed_at')
            ->whereNull('whatsapp_log_id')
            ->where('phone_number_id', $phoneNumberId)
            ->whereRaw('HEX(phone_number_id) = ?', [strtoupper(bin2hex($phoneNumberId))])
            ->whereRaw('HEX(whatsapp_webhook_events.provider_message_id) <> ?', [strtoupper(bin2hex('fake-message-id'))])
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('whatsapp_logs')
                    ->whereColumn('whatsapp_logs.provider_message_id', 'whatsapp_webhook_events.provider_message_id')
                    ->whereRaw('HEX(whatsapp_logs.provider_message_id) = HEX(whatsapp_webhook_events.provider_message_id)')
                    ->where('whatsapp_logs.provider', 'META_CLOUD')
                    ->where('whatsapp_logs.status', 'SUCCESS');
            })
            ->orderByRaw('CASE WHEN recovery_last_attempt_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('recovery_last_attempt_at')
            ->orderBy('recovery_attempt_count')
            ->orderBy('event_at')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'phone_number_id']);

        $counts = [
            'selected' => $events->count(),
            'processed' => 0,
            'duplicate' => 0,
            'unmatched' => 0,
            'failed' => 0,
        ];

        foreach ($events as $event) {
            if ($event->phone_number_id !== $phoneNumberId) {
                $counts['unmatched']++;
                continue;
            }

            try {
                $recorded = WhatsappWebhookEvent::query()
                    ->whereKey($event->id)
                    ->whereNull('processed_at')
                    ->whereNull('whatsapp_log_id')
                    ->where('phone_number_id', $phoneNumberId)
            ->whereRaw('HEX(phone_number_id) = ?', [strtoupper(bin2hex($phoneNumberId))])
                    ->increment('recovery_attempt_count', 1, [
                        'recovery_last_attempt_at' => now(),
                    ]);

                if ($recorded === 0) {
                    $counts['duplicate']++;
                    continue;
                }

                $result = $service->processStoredEvent($event->id);

                if (in_array($result, ['processed', 'duplicate', 'unmatched'], true)) {
                    $counts[$result]++;
                } else {
                    $counts['failed']++;
                }
            } catch (Throwable $exception) {
                $counts['failed']++;

                try {
                    Log::error('WhatsApp pending event recovery failed.', [
                        'webhook_event_id' => $event->id,
                        'exception_type' => get_class($exception),
                    ]);
                } catch (Throwable) {
                    // Continue recovering other events even if logging fails.
                }
            }
        }

        $this->table(['Result', 'Count'], collect($counts)->map(fn ($count, $key) => [$key, $count])->values()->all());

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
