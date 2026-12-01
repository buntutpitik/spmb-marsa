<?php

use App\Models\WhatsappLog;
use App\Services\WhatsappOutboundClaimService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

if (PHP_SAPI !== 'cli' || ! in_array($argc, [4, 5], true) || getenv('APP_ENV') !== 'testing') {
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

    $mode = $argv[4] ?? 'normal';
    if (! in_array($mode, ['normal', 'hold-after-claim'], true)) {
        throw new LogicException('Invalid worker mode.');
    }

    $logId = filter_var($argv[1], FILTER_VALIDATE_INT);
    $ready = $argv[2];
    $barrier = $argv[3];
    if ($logId === false || $logId <= 0) {
        throw new LogicException('Invalid log ID.');
    }

    $log = WhatsappLog::findOrFail($logId);
    if (file_put_contents($ready, (string) getmypid()) === false) {
        throw new RuntimeException('Unable to signal readiness.');
    }

    $deadline = microtime(true) + 20;
    while (true) {
        clearstatcache(true, $barrier);
        if (is_file($barrier)) {
            break;
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Barrier timeout.');
        }
        usleep(10000);
    }

    $claimed = app(WhatsappOutboundClaimService::class)->claim($log);
    Http::assertNothingSent();

    if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
        throw new LogicException('Child transaction not closed.');
    }

    if ($mode === 'hold-after-claim') {
        if ($claimed === null) {
            throw new LogicException('Crash worker did not obtain claim.');
        }
        $committed = $claimed->fresh();
        if ($committed->outbound_state !== 'IN_FLIGHT' || $committed->attempt_count !== 1) {
            throw new LogicException('Unexpected committed claim state.');
        }
        if (file_put_contents($ready . '.claimed', (string) getmypid()) === false) {
            throw new RuntimeException('Unable to signal committed claim.');
        }
        $deadline = microtime(true) + 25;
        while (microtime(true) < $deadline) {
            usleep(20000);
        }
        throw new RuntimeException('Crash worker was not terminated.');
    }

    echo json_encode([
        'pid' => getmypid(),
        'claimed' => $claimed !== null,
        'log_id' => $logId,
        'attempt_count' => $claimed?->attempt_count,
        'outbound_state' => $claimed?->outbound_state,
        'provider' => $claimed?->provider,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Claim worker failed: ' . get_class($exception) . PHP_EOL);
    exit(1);
}
