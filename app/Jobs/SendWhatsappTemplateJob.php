<?php

namespace App\Jobs;

use App\Models\WhatsappLog;
use App\Services\WhatsappService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

class SendWhatsappTemplateJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [
        60,
        300,
        900,
    ];

    public function __construct(
        public int $whatsappLogId,
        public string $templateName,
        public string $languageCode = 'id',
        public array $bodyParameters = []
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'whatsapp-log:' . $this->whatsappLogId
            ))
                ->releaseAfter(10)
                ->expireAfter(120),
        ];
    }

    public function handle(
        WhatsappService $whatsappService
    ): void {
        $log = WhatsappLog::query()
            ->find($this->whatsappLogId);

        if (! $log) {
            return;
        }

        if ($log->status === 'SUCCESS') {
            return;
        }

        if (! config('services.whatsapp.enabled', false)) {
            return;
        }

        if (! $whatsappService->canSend($log, $this->tries)) {
            return;
        }

        $result = $whatsappService->sendTemplate(
            $log,
            $this->templateName,
            $this->languageCode,
            $this->bodyParameters
        );

        /** @var WhatsappLog $updatedLog */
        $updatedLog = $result['log'];

        $retryable = (bool) ($result['retryable'] ?? false);

        if (
            $updatedLog !== null
            && $updatedLog->status === 'FAILED'
            && $retryable
            && $whatsappService->canRetry($updatedLog, $this->tries)
        ) {
            throw new RuntimeException(
                $updatedLog->error_message
                    ?? 'Pengiriman WhatsApp gagal.'
            );
        }

        /*
         * FAILED tetapi permanent:
         * jangan throw exception, sehingga job dianggap selesai
         * dan tidak di-retry oleh queue.
         */
    }

    public function failed(
        ?Throwable $exception
    ): void {
        $model = new WhatsappLog();

        $model->getConnection()->transaction(function () use ($exception): void {
            $log = WhatsappLog::query()
                ->lockForUpdate()
                ->find($this->whatsappLogId);

            if (! $log || $log->status === 'SUCCESS') {
                return;
            }

            if ($log->outbound_state !== null
                || $log->outbound_started_at !== null
                || $log->outbound_retryable !== null) {
                return;
            }

            $log->update([
                'status' => 'FAILED',
                'error_message' => $exception?->getMessage()
                    ?? $log->error_message
                    ?? 'Job WhatsApp gagal permanen.',
                'failed_at' => now(),
            ]);
        });
    }
}
