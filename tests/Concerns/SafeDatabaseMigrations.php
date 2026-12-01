<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;

trait SafeDatabaseMigrations
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        if (! app()->environment('testing')
            || app()->configurationIsCached()
            || config('database.default') !== 'mysql'
            || config('database.connections.mysql.host') !== '127.0.0.1'
            || (string) config('database.connections.mysql.port') !== '3308'
            || config('database.connections.mysql.database') !== 'ppdb_v2_test') {
            throw new LogicException('Unsafe database configuration for test migrations.');
        }

        $connection = DB::connection('mysql');

        if ($connection->getDatabaseName() !== 'ppdb_v2_test'
            || $connection->selectOne('SELECT DATABASE() AS db', [], false)->db !== 'ppdb_v2_test'
            || $connection->transactionLevel() !== 0
            || $connection->getPdo()->inTransaction()) {
            throw new LogicException('Unsafe database runtime for test migrations.');
        }

        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;

        $this->beforeApplicationDestroyed(function () {
            \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        });

        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
    }
}
