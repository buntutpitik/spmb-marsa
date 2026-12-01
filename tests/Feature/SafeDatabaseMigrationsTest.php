<?php

namespace Tests\Feature;

use LogicException;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class SafeDatabaseMigrationsTest extends TestCase
{
    public static function invalidConfigCases(): array
    {
        return [
            'wrong connection' => ['database.default', 'sqlite'],
            'wrong host' => ['database.connections.mysql.host', 'invalid-host'],
            'wrong port' => ['database.connections.mysql.port', '3306'],
            'wrong database' => ['database.connections.mysql.database', 'invalid_database'],
        ];
    }

    private function makeGuard(): object
    {
        return new class {
            use SafeDatabaseMigrations;
        };
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigCases')]
    public function test_guard_rejects_invalid_configuration(string $key, string $value): void
    {
        config([$key => $value]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unsafe database configuration for test migrations.');

        $this->makeGuard()->runDatabaseMigrations();
    }

    public function test_guard_rejects_non_testing_environment(): void
    {
        $this->app->instance('env', 'production');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unsafe database configuration for test migrations.');

        $this->makeGuard()->runDatabaseMigrations();
    }

    public static function transactionCases(): array
    {
        return [
            'Laravel transaction' => [1],
            'nested Laravel transaction' => [2],
            'PDO transaction' => [0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transactionCases')]
    public function test_guard_rejects_active_transaction(int $level): void
    {
        $connection = \Illuminate\Support\Facades\DB::connection('mysql');
        $pdo = $connection->getPdo();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($pdo->inTransaction());

        try {
            if ($level === 0) {
                $pdo->beginTransaction();
            } else {
                for ($i = 0; $i < $level; $i++) {
                    $connection->beginTransaction();
                }
            }

            $this->assertSame($level, $connection->transactionLevel());
            $this->assertTrue($pdo->inTransaction());

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Unsafe database runtime for test migrations.');

            $this->makeGuard()->runDatabaseMigrations();
        } finally {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function test_guard_rejects_cached_configuration(): void
    {
        $this->app->instance('config_loaded_from_cache', true);

        $this->assertTrue($this->app->configurationIsCached());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unsafe database configuration for test migrations.');

        $this->makeGuard()->runDatabaseMigrations();
    }

    public function test_guard_rejects_mismatched_actual_database(): void
    {
        $connection = \Mockery::mock(\Illuminate\Database\MySqlConnection::class);
        $connection->shouldReceive('getDatabaseName')->once()->andReturn('ppdb_v2_test');
        $connection->shouldReceive('selectOne')
            ->once()
            ->with('SELECT DATABASE() AS db', [], false)
            ->andReturn((object) ['db' => 'unexpected_database']);

        \Illuminate\Support\Facades\DB::shouldReceive('connection')
            ->once()
            ->with('mysql')
            ->andReturn($connection);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unsafe database runtime for test migrations.');

        $this->makeGuard()->runDatabaseMigrations();
    }
}
