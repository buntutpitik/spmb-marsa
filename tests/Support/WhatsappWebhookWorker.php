<?php

use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappWebhookService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

if (PHP_SAPI !== 'cli' || $argc !== 5 || getenv('APP_ENV') !== 'testing') {
    exit(10);
}

try {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    if (! $app->environment('testing')
        || $app->configurationIsCached()
        || config('database.default') !== 'mysql'
        || config('database.connections.mysql.host') !== '127.0.0.1'
        || (string) config('database.connections.mysql.port') !== '3308'
        || config('database.connections.mysql.database') !== 'ppdb_v2_test') {
        throw new LogicException('Unsafe child database configuration.');
    }

    $connection = DB::connection('mysql');
    if ($connection->getDatabaseName() !== 'ppdb_v2_test'
        || $connection->selectOne('SELECT DATABASE() AS db', [], false)->db !== 'ppdb_v2_test'
        || $connection->transactionLevel() !== 0
        || $connection->getPdo()->inTransaction()) {
        throw new LogicException('Unsafe child database runtime.');
    }

    Http::preventStrayRequests();
    Http::fake([]);

    config(['services.whatsapp.enabled' => false,
        'services.whatsapp.meta.phone_number_id' => '123456789',
    ]);

    $mode = $argv[1];
    $target = $argv[2];
    $ready = $argv[3];
    $barrier = $argv[4];

    if (! in_array($mode, ['webhook', 'stored-event', 'recovery', 'recovery-hold'], true)) {
        throw new LogicException('Invalid webhook worker mode.');
    }

    $connectionId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS cid', [], false)->cid;
    if ($connectionId <= 0) {
        throw new LogicException('Invalid database connection identity.');
    }

    if (file_put_contents($ready, json_encode([
        'pid' => getmypid(),
        'connection_id' => $connectionId,
    ], JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Unable to signal webhook worker readiness.');
    }

    $deadline = microtime(true) + 20;
    while (true) {
        clearstatcache(true, $barrier);
        if (is_file($barrier)) {
            break;
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Webhook worker barrier timeout.');
        }
        usleep(10000);
    }

    $service = app(WhatsappWebhookService::class);
    $result = null;

    if ($mode === 'webhook') {
        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789'],
                        'statuses' => [[
                            'id' => $target,
                            'status' => 'delivered',
                            'timestamp' => '1795680000',
                        ]],
                    ],
                ]],
            ]],
        ];
        if (! $service->validatePayload($payload)) {
            throw new LogicException('Invalid test webhook payload.');
        }
        $result = $service->processPayload($payload);
    } elseif ($mode === 'stored-event') {
        $eventId = filter_var($target, FILTER_VALIDATE_INT);
        if ($eventId === false || $eventId <= 0) {
            throw new LogicException('Invalid stored event ID.');
        }
        $result = $service->processStoredEvent($eventId);
    } else {
        $hookTriggered = false;
        if ($mode === 'recovery-hold') {
            $connection->beforeExecuting(function ($query) use (&$hookTriggered, $ready, $barrier): void {
                if ($hookTriggered || ! str_contains(strtolower($query), 'whatsapp_webhook_events')) {
                    return;
                }
                $hookTriggered = true;
                if (file_put_contents($ready . '.locked', (string) getmypid()) === false) {
                    throw new RuntimeException('Unable to signal recovery lock.');
                }
                $release = $barrier . '.release';
                $deadline = microtime(true) + 25;
                while (true) {
                    clearstatcache(true, $release);
                    if (is_file($release)) {
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException('Recovery hold timeout.');
                    }
                    usleep(10000);
                }
            });
        }

        $exitCode = Artisan::call('whatsapp:reconcile-pending', ['--limit' => 100]);
        $result = [
            'exit_code' => $exitCode,
            'output' => Artisan::output(),
            'hook_triggered' => $hookTriggered,
        ];
    }

    Http::assertNothingSent();
    if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
        throw new LogicException('Webhook worker transaction not closed.');
    }

    echo json_encode([
        'pid' => getmypid(),
        'connection_id' => $connectionId,
        'mode' => $mode,
        'result' => $result,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Webhook worker failed: ' . get_class($exception) . PHP_EOL);
    exit(1);
}
