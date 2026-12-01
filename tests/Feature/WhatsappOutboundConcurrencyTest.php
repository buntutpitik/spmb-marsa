<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappOutboundConcurrencyTest extends TestCase
{
    use SafeDatabaseMigrations;

    public function test_two_independent_processes_cannot_claim_same_log(): void
    {
        Http::preventStrayRequests();
        Http::fake([]);
        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Concurrent outbound claim test.',
            'provider' => 'FAKE',
        ]);
        $connection = DB::connection('mysql');
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wa-claim-' . bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($directory, 0700));
        $barrier = $directory . DIRECTORY_SEPARATOR . 'go';
        $readyA = $directory . DIRECTORY_SEPARATOR . 'a.ready';
        $readyB = $directory . DIRECTORY_SEPARATOR . 'b.ready';
        $processes = [];

        try {
            $connection->beginTransaction();
            $locked = WhatsappLog::query()->lockForUpdate()->findOrFail($log->id);
            $this->assertSame('PENDING', $locked->status);
            $this->assertSame(0, $locked->attempt_count);

            foreach ([$readyA, $readyB] as $ready) {
                $process = new Process([
                    PHP_BINARY,
                    base_path('tests/Support/WhatsappClaimWorker.php'),
                    (string) $log->id,
                    $ready,
                    $barrier,
                ], base_path(), [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'mysql',
                    'DB_HOST' => '127.0.0.1',
                    'DB_PORT' => '3308',
                    'DB_DATABASE' => 'ppdb_v2_test',
                    'DB_URL' => false,
                    'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                    'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
                ], null, 40);
                $processes[] = $process;
                $process->start();
            }

            $deadline = microtime(true) + 15;
            while (true) {
                clearstatcache();
                if (is_file($readyA) && is_file($readyB)) {
                    break;
                }
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Child exited before readiness: ' . $process->getErrorOutput());
                    }
                }
                if (microtime(true) >= $deadline) {
                    $this->fail('Child readiness timeout.');
                }
                usleep(20000);
            }

            $pidA = (int) file_get_contents($readyA);
            $pidB = (int) file_get_contents($readyB);
            $this->assertGreaterThan(0, $pidA);
            $this->assertGreaterThan(0, $pidB);
            $this->assertNotSame($pidA, $pidB);
            $this->assertNotSame(getmypid(), $pidA);
            $this->assertNotSame(getmypid(), $pidB);
            $this->assertNotFalse(file_put_contents($barrier, 'go'));
            usleep(500000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), 'Child exited while parent held row lock.');
            }
            $this->assertSame(0, $locked->fresh()->attempt_count);
            $connection->commit();

            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
            }

            $this->assertSame($pidA, $results[0]['pid']);
            $this->assertSame($pidB, $results[1]['pid']);
            $this->assertSame($log->id, $results[0]['log_id']);
            $this->assertSame($log->id, $results[1]['log_id']);
            $this->assertIsBool($results[0]['claimed']);
            $this->assertIsBool($results[1]['claimed']);
            $this->assertNotSame($results[0]['claimed'], $results[1]['claimed']);
            $winner = $results[0]['claimed'] ? $results[0] : $results[1];
            $loser = $results[0]['claimed'] ? $results[1] : $results[0];
            $this->assertSame(1, $winner['attempt_count']);
            $this->assertSame('IN_FLIGHT', $winner['outbound_state']);
            $this->assertSame('META_CLOUD', $winner['provider']);
            $this->assertNull($loser['attempt_count']);
            $this->assertNull($loser['outbound_state']);
            $this->assertNull($loser['provider']);

            $updated = $log->fresh();
            $this->assertSame('PENDING', $updated->status);
            $this->assertSame('IN_FLIGHT', $updated->outbound_state);
            $this->assertSame('META_CLOUD', $updated->provider);
            $this->assertSame(1, $updated->attempt_count);
            $this->assertFalse($updated->outbound_retryable);
            $this->assertNotNull($updated->outbound_started_at);
            $this->assertNull($updated->provider_message_id);
            Http::assertNothingSent();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(2);
                }
            }
            foreach ([$readyA, $readyB, $barrier] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function test_committed_claim_survives_worker_crash(): void
    {
        Http::preventStrayRequests();
        Http::fake([]);
        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Worker crash simulation test.',
            'provider' => 'FAKE',
        ]);
        $connection = DB::connection('mysql');
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wa-crash-' . bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($directory, 0700));
        $ready = $directory . DIRECTORY_SEPARATOR . 'worker.ready';
        $barrier = $directory . DIRECTORY_SEPARATOR . 'go';
        $claimed = $ready . '.claimed';
        $process = null;

        try {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/WhatsappClaimWorker.php'),
                (string) $log->id,
                $ready,
                $barrier,
                'hold-after-claim',
            ], base_path(), [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '3308',
                'DB_DATABASE' => 'ppdb_v2_test',
                'DB_URL' => false,
                'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
            ], null, 50);
            $process->start();

            $deadline = microtime(true) + 15;
            while (true) {
                clearstatcache(true, $ready);
                if (is_file($ready)) {
                    break;
                }
                if (! $process->isRunning()) {
                    $this->fail('Crash worker exited before readiness.');
                }
                if (microtime(true) >= $deadline) {
                    $this->fail('Crash worker readiness timeout.');
                }
                usleep(20000);
            }
            $pid = (int) file_get_contents($ready);
            $this->assertGreaterThan(0, $pid);
            $this->assertNotSame(getmypid(), $pid);
            $this->assertNotFalse(file_put_contents($barrier, 'go'));

            $deadline = microtime(true) + 15;
            while (true) {
                clearstatcache(true, $claimed);
                if (is_file($claimed)) {
                    break;
                }
                if (! $process->isRunning()) {
                    $this->fail('Crash worker exited before committed claim.');
                }
                if (microtime(true) >= $deadline) {
                    $this->fail('Committed claim signal timeout.');
                }
                usleep(20000);
            }

            $this->assertSame($pid, (int) file_get_contents($claimed));
            $this->assertTrue($process->isRunning());
            $committed = $log->fresh();
            $this->assertSame('META_CLOUD', $committed->provider);
            $this->assertSame('IN_FLIGHT', $committed->outbound_state);
            $this->assertSame('PENDING', $committed->status);
            $this->assertSame(1, $committed->attempt_count);
            $this->assertFalse($committed->outbound_retryable);
            $this->assertNotNull($committed->outbound_started_at);
            $this->assertNull($committed->provider_message_id);
            $before = $committed->getAttributes();

            $process->stop(0);
            $this->assertFalse($process->isRunning());
            $this->assertFalse($process->isSuccessful());
            $this->assertSame($before, $log->fresh()->getAttributes());

            config(['services.whatsapp.enabled' => true,
                'services.whatsapp.provider' => 'meta',
                'services.whatsapp.meta.access_token' => 'test-token',
                'services.whatsapp.meta.phone_number_id' => '123456789',
                'services.whatsapp.webhook.enabled' => false,
            ]);
            $service = app(\App\Services\WhatsappService::class);
            $this->assertFalse($service->canSend($log->fresh()));
            $this->assertFalse($service->canRetry($log->fresh()));

            $job = new \App\Jobs\SendWhatsappTemplateJob($log->id, 'registration_success');
            $job->handle($service);
            $this->assertSame($before, $log->fresh()->getAttributes());
            Http::assertNothingSent();

            $duplicate = new \App\Jobs\SendWhatsappTemplateJob($log->id, 'registration_success');
            $duplicate->handle($service);
            $this->assertSame($before, $log->fresh()->getAttributes());
            Http::assertNothingSent();

            $job->failed(new \RuntimeException('Late worker failure after committed claim.'));
            $this->assertSame($before, $log->fresh()->getAttributes());

            config(['services.whatsapp.provider' => 'fake']);
            app()->forgetInstance(\App\Services\WhatsappService::class);
            $fakeService = app(\App\Services\WhatsappService::class);
            $this->assertFalse($fakeService->canSend($log->fresh()));
            $this->assertFalse($fakeService->canRetry($log->fresh()));
            $duplicate->handle($fakeService);
            $this->assertSame($before, $log->fresh()->getAttributes());
            Http::assertNothingSent();
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop(0);
            }
            foreach ([$ready, $barrier, $claimed] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }
}
