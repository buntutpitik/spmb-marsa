<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappTemplateJob;
use App\Models\WhatsappLog;
use App\Services\WhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Tests\TestCase;

class SendWhatsappTemplateJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_sends_template_using_configured_fake_provider(): void
    {
        config()->set('whatsapp.provider', 'fake');
        config()->set('services.whatsapp.enabled', true);

        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Notifikasi pendaftaran berhasil.',
            'status' => 'PENDING',
            'attempt_count' => 0,
        ]);

        $job = new SendWhatsappTemplateJob(
            $log->id,
            'registration_success',
            'id',
            [
                'Ahmad Fauzan',
                'MARSA-2027-RPL-0001',
            ]
        );

        $job->handle(
            app(WhatsappService::class)
        );

        $log->refresh();

        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame(
            'fake-message-id',
            $log->provider_message_id
        );
        $this->assertSame(1, $log->attempt_count);
        $this->assertNotNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNull($log->error_message);
    }

    public function test_job_does_nothing_when_whatsapp_is_disabled(): void
    {
        config()->set('whatsapp.provider', 'fake');
        config()->set('services.whatsapp.enabled', false);

        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Notifikasi pendaftaran berhasil.',
            'status' => 'PENDING',
            'attempt_count' => 0,
        ]);

        $job = new SendWhatsappTemplateJob(
            $log->id,
            'registration_success',
            'id',
            []
        );

        $job->handle(
            app(WhatsappService::class)
        );

        $log->refresh();

        $this->assertSame('PENDING', $log->status);
        $this->assertSame(0, $log->attempt_count);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertNull($log->provider_message_id);
    }

    public function test_job_has_expected_retry_policy(): void
    {
        $job = new SendWhatsappTemplateJob(
            1,
            'registration_success',
            'id',
            []
        );

        $this->assertSame(3, $job->tries);
        $this->assertSame(
            [60, 300, 900],
            $job->backoff
        );
    }

    public function test_failed_marks_log_as_terminal_failed(): void
    {
        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Notifikasi pendaftaran berhasil.',
            'status' => 'PENDING',
            'attempt_count' => 3,
        ]);

        $job = new SendWhatsappTemplateJob(
            $log->id,
            'registration_success',
            'id',
            []
        );

        $job->failed(
            new \RuntimeException(
                'Queue exhausted.'
            )
        );

        $log->refresh();

        $this->assertSame(
            'FAILED',
            $log->status
        );

        $this->assertSame(
            'Queue exhausted.',
            $log->error_message
        );

        $this->assertNotNull(
            $log->failed_at
        );
    }

    public function test_job_prevents_overlapping_same_whatsapp_log(): void
    {
        $job = new SendWhatsappTemplateJob(
            123,
            'registration_success',
            'id',
            []
        );

        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);

        $this->assertInstanceOf(
            WithoutOverlapping::class,
            $middleware[0]
        );
    }

    public function test_failed_callback_preserves_outbound_guard(): void
    {
        $cases = [
            ['IN_FLIGHT', 'PENDING', false],
            ['CONFIRMED', 'SUCCESS', false],
            ['UNCERTAIN', 'FAILED', false],
            ['UNCERTAIN', 'SUCCESS', false],
            ['RETRYABLE_FAILURE', 'FAILED', true],
            ['PERMANENT_FAILURE', 'FAILED', false],
            ['UNKNOWN_STATE', 'PENDING', false],
            [null, 'PENDING', false],
        ];

        foreach ($cases as [$state, $status, $retryable]) {
            $log = WhatsappLog::create([
                'phone' => '081234567890',
                'message_type' => 'REGISTRATION_SUCCESS',
                'message' => 'Outbound guard test.',
                'provider' => 'META_CLOUD',
                'status' => $status,
                'attempt_count' => 1,
                'outbound_state' => $state,
                'outbound_started_at' => now()->subMinute(),
                'outbound_retryable' => $retryable,
                'error_message' => 'Original outbound result.',
            ]);

            $before = $log->fresh()->getAttributes();
            $job = new SendWhatsappTemplateJob($log->id, 'registration_success');

            $job->failed(new \RuntimeException('Simulated late queue failure.'));

            $this->assertSame($before, $log->fresh()->getAttributes());
        }
    }

    public function test_job_timeout_hierarchy_is_safe(): void
    {
        $job = new \App\Jobs\SendWhatsappTemplateJob(1, 'registration_success');
        $httpTimeout = (int) config('services.whatsapp.meta.timeout');
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);
        $overlap = $middleware[0];
        $this->assertInstanceOf(\Illuminate\Queue\Middleware\WithoutOverlapping::class, $overlap);

        $this->assertSame(60, $job->timeout);
        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff);
        $this->assertSame(10, $overlap->releaseAfter);
        $this->assertSame(120, $overlap->expiresAfter);

        $this->assertGreaterThan(0, $httpTimeout);
        $this->assertLessThan($job->timeout, $httpTimeout);
        $this->assertLessThan($retryAfter, $job->timeout);
        $this->assertLessThan($overlap->expiresAfter, $retryAfter);
        $this->assertLessThan($job->timeout, $overlap->releaseAfter);
    }
}
