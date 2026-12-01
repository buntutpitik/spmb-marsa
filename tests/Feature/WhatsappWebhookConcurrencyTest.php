<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappWebhookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappWebhookConcurrencyTest extends TestCase
{
    use SafeDatabaseMigrations;

    private string $directory;
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.enabled' => false,
            'services.whatsapp.meta.phone_number_id' => '123456789',
        ]);
        Http::preventStrayRequests();
        Http::fake([]);
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wa-webhook-' . bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($this->directory, 0700));
    }

    private function makeLog(string $messageId): WhatsappLog
    {
        return WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'Webhook concurrency test.',
            'provider' => 'META_CLOUD',
            'status' => 'SUCCESS',
            'provider_message_id' => $messageId,
            'delivery_status' => 'ACCEPTED',
        ]);
    }

    private function path(string $name): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $name;
    }

    private function startWorker(string $name, string $mode, string $target, string $barrier): Process
    {
        $process = new Process([
            PHP_BINARY,
            base_path('tests/Support/WhatsappWebhookWorker.php'),
            $mode,
            $target,
            $this->path($name . '.ready'),
            $this->path($barrier),
        ], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3308',
            'DB_DATABASE' => 'ppdb_v2_test',
            'DB_URL' => false,
            'DB_USERNAME' => (string) config('database.connections.mysql.username'),
            'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        ], null, 60);
        $this->workers[] = $process;
        $process->start();
        return $process;
    }

    private function awaitSignal(Process $process, string $name): string
    {
        $path = $this->path($name);
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $path);
            if (is_file($path)) {
                $content = file_get_contents($path);
                if (is_string($content) && $content !== '') {
                    return $content;
                }
            }
            if (! $process->isRunning()) {
                $this->fail('Worker exited before signal: ' . $process->getErrorOutput());
            }
            usleep(20000);
        }
        $this->fail('Worker signal timeout: ' . $name);
    }

    private function ready(Process $process, string $name): array
    {
        $identity = json_decode($this->awaitSignal($process, $name . '.ready'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(0, $identity['pid']);
        $this->assertNotSame(getmypid(), $identity['pid']);
        $this->assertGreaterThan(0, $identity['connection_id']);
        $parentId = (int) DB::connection()->selectOne('SELECT CONNECTION_ID() AS cid', [], false)->cid;
        $this->assertNotSame($parentId, $identity['connection_id']);
        return $identity;
    }

    private function release(string $barrier): void
    {
        $this->assertNotFalse(file_put_contents($this->path($barrier), 'go'));
    }

    private function collectWorkerResult(Process $process, array $identity): array
    {
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($identity['pid'], $result['pid']);
        $this->assertSame($identity['connection_id'], $result['connection_id']);
        return $result['result'];
    }

    public function test_concurrent_duplicate_webhook_is_processed_once(): void
    {
        $messageId = 'wamid.concurrent-duplicate';
        $log = $this->makeLog($messageId);
        $this->assertSame(0, WhatsappWebhookEvent::query()->count());

        $workerA = $this->startWorker('a', 'webhook', $messageId, 'go');
        $workerB = $this->startWorker('b', 'webhook', $messageId, 'go');
        $identityA = $this->ready($workerA, 'a');
        $identityB = $this->ready($workerB, 'b');
        $this->assertNotSame($identityA['pid'], $identityB['pid']);
        $this->assertNotSame($identityA['connection_id'], $identityB['connection_id']);

        $this->release('go');
        $a = $this->collectWorkerResult($workerA, $identityA);
        $b = $this->collectWorkerResult($workerB, $identityB);

        $this->assertSame(1, $a['received']);
        $this->assertSame(1, $b['received']);
        $this->assertSame(1, $a['processed'] + $b['processed']);
        $this->assertSame(1, $a['duplicate'] + $b['duplicate']);
        $this->assertSame(0, $a['unmatched'] + $b['unmatched']);

        $this->assertSame(1, WhatsappWebhookEvent::query()->count());
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertSame($messageId, $event->provider_message_id);
        $this->assertSame('123456789', $event->phone_number_id);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertSame('DELIVERED', $event->delivery_status);
        $this->assertNotNull($event->processed_at);
        $this->assertSame(0, $event->recovery_attempt_count);
        $this->assertNull($event->recovery_last_attempt_at);

        $updated = $log->fresh();
        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('META_CLOUD', $updated->provider);
        $this->assertSame($messageId, $updated->provider_message_id);
        $this->assertSame('DELIVERED', $updated->delivery_status);
        $this->assertNotNull($updated->delivered_at);
        $this->assertSame(1795680000, $updated->delivered_at->getTimestamp());
        $this->assertSame(1795680000, $updated->delivery_updated_at->getTimestamp());
        $this->assertSame($log->attempt_count, $updated->attempt_count);
        Http::assertNothingSent();
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(0);
                }
                $this->assertFalse($worker->isRunning());
            }
            if (isset($this->directory) && is_dir($this->directory)) {
                foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                rmdir($this->directory);
                $this->assertDirectoryDoesNotExist($this->directory);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_webhook_and_recovery_process_event_once(): void
    {
        $messageId = 'wamid.concurrent-recovery';
        $service = app(WhatsappWebhookService::class);
        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789'],
                        'statuses' => [[
                            'id' => $messageId,
                            'status' => 'delivered',
                            'timestamp' => '1795680000',
                        ]],
                    ],
                ]],
            ]],
        ];
        $initial = $service->processPayload($payload);
        $this->assertSame(1, $initial['unmatched']);
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $log = $this->makeLog($messageId);
        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            WhatsappWebhookEvent::query()->lockForUpdate()->findOrFail($event->id);
            $webhook = $this->startWorker('webhook', 'webhook', $messageId, 'go');
            $recovery = $this->startWorker('recovery', 'recovery-hold', $messageId, 'go');
            $webhookIdentity = $this->ready($webhook, 'webhook');
            $recoveryIdentity = $this->ready($recovery, 'recovery');
            $this->assertNotSame($webhookIdentity['pid'], $recoveryIdentity['pid']);
            $this->assertNotSame($webhookIdentity['connection_id'], $recoveryIdentity['connection_id']);
            $this->release('go');
            $this->assertSame((string) $recoveryIdentity['pid'], $this->awaitSignal($recovery, 'recovery.ready.locked'));
            $this->release('go.release');
            usleep(500000);
            $this->assertTrue($webhook->isRunning());
            $this->assertTrue($recovery->isRunning());
            $this->assertNull($event->fresh()->processed_at);
            $connection->commit();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        $webhookResult = $this->collectWorkerResult($webhook, $webhookIdentity);
        $recoveryResult = $this->collectWorkerResult($recovery, $recoveryIdentity);
        $this->assertSame(1, $webhookResult['received']);
        $this->assertSame(0, $webhookResult['unmatched']);
        $this->assertSame(1, $webhookResult['processed'] + $webhookResult['duplicate']);
        $this->assertSame(0, $recoveryResult['exit_code']);
        $this->assertTrue($recoveryResult['hook_triggered']);
        $this->assertSame(1, preg_match('/\|\s*processed\s*\|\s*([01])\s*\|/', $recoveryResult['output'], $matches));
        $this->assertSame(1, $webhookResult['processed'] + (int) $matches[1]);

        $this->assertSame(1, WhatsappWebhookEvent::query()->count());
        $updatedEvent = $event->fresh();
        $this->assertNotNull($updatedEvent->processed_at);
        $this->assertSame($log->id, $updatedEvent->whatsapp_log_id);
        $this->assertContains($updatedEvent->recovery_attempt_count, [0, 1]);
        $this->assertSame($updatedEvent->recovery_attempt_count === 0, $updatedEvent->recovery_last_attempt_at === null);
        $updatedLog = $log->fresh();
        $this->assertSame('SUCCESS', $updatedLog->status);
        $this->assertSame('META_CLOUD', $updatedLog->provider);
        $this->assertSame($messageId, $updatedLog->provider_message_id);
        $this->assertSame('DELIVERED', $updatedLog->delivery_status);
        $this->assertSame(1795680000, $updatedLog->delivered_at->getTimestamp());
        $this->assertSame($log->attempt_count, $updatedLog->attempt_count);
        $lock = Cache::store('database')->lock(\App\Console\Commands\ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY, 900);
        $this->assertTrue($lock->get());
        $this->assertTrue($lock->release());
        Http::assertNothingSent();
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function test_concurrent_recovery_commands_preserve_execution_lock(): void
    {
        $messageId = 'wamid.concurrent-lock';
        $seed = $this->startWorker('seed', 'webhook', $messageId, 'seed-go');
        $seedIdentity = $this->ready($seed, 'seed');
        $this->release('seed-go');
        $seedResult = $this->collectWorkerResult($seed, $seedIdentity);
        $this->assertSame(1, $seedResult['unmatched']);
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->processed_at);
        $log = $this->makeLog($messageId);
        $key = \App\Console\Commands\ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY;

        $owner = $this->startWorker('owner', 'recovery-hold', $messageId, 'owner-go');
        $ownerIdentity = $this->ready($owner, 'owner');
        $this->release('owner-go');
        $this->assertSame((string) $ownerIdentity['pid'], $this->awaitSignal($owner, 'owner.ready.locked'));

        $probe = Cache::store('database')->lock($key, 900);
        $acquired = $probe->get();
        if ($acquired) {
            $probe->release();
        }
        $this->assertFalse($acquired);
        $this->assertTrue($owner->isRunning());

        $contender = $this->startWorker('contender', 'recovery', $messageId, 'contender-go');
        $contenderIdentity = $this->ready($contender, 'contender');
        $this->assertNotSame($ownerIdentity['pid'], $contenderIdentity['pid']);
        $this->assertNotSame($ownerIdentity['connection_id'], $contenderIdentity['connection_id']);
        $this->release('contender-go');
        $contenderResult = $this->collectWorkerResult($contender, $contenderIdentity);
        $this->assertSame(0, $contenderResult['exit_code']);
        $this->assertStringContainsString('Recovery skipped: another execution holds the lock.', $contenderResult['output']);
        $this->assertTrue($owner->isRunning());

        $probe = Cache::store('database')->lock($key, 900);
        $acquired = $probe->get();
        if ($acquired) {
            $probe->release();
        }
        $this->assertFalse($acquired);
        $pending = $event->fresh();
        $this->assertNull($pending->processed_at);
        $this->assertNull($pending->whatsapp_log_id);
        $this->assertSame(0, $pending->recovery_attempt_count);
        $this->assertNull($pending->recovery_last_attempt_at);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);

        $this->release('owner-go.release');
        $ownerResult = $this->collectWorkerResult($owner, $ownerIdentity);
        $this->assertSame(0, $ownerResult['exit_code']);
        $this->assertTrue($ownerResult['hook_triggered']);
        $this->assertSame(1, preg_match('/\|\s*processed\s*\|\s*1\s*\|/', $ownerResult['output']));

        $this->assertSame(1, WhatsappWebhookEvent::query()->count());
        $processed = $event->fresh();
        $this->assertNotNull($processed->processed_at);
        $this->assertSame($log->id, $processed->whatsapp_log_id);
        $this->assertSame(1, $processed->recovery_attempt_count);
        $this->assertNotNull($processed->recovery_last_attempt_at);
        $updated = $log->fresh();
        $this->assertSame('SUCCESS', $updated->status);
        $this->assertSame('META_CLOUD', $updated->provider);
        $this->assertSame($messageId, $updated->provider_message_id);
        $this->assertSame('DELIVERED', $updated->delivery_status);
        $this->assertSame(1795680000, $updated->delivered_at->getTimestamp());
        $this->assertSame($log->attempt_count, $updated->attempt_count);

        $next = Cache::store('database')->lock($key, 900);
        $this->assertTrue($next->get());
        $this->assertTrue($next->release());
        Http::assertNothingSent();
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }
}
