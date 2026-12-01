<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SafeDatabaseMigrations;
use Tests\TestCase;

class WhatsappMariaDbLockingTest extends TestCase
{
    use SafeDatabaseMigrations;

    public function test_actual_row_lock_timeout_rolls_back_transaction(): void
    {
        config(['services.whatsapp.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([]);
        $owner = DB::connection();
        $this->assertSame('ppdb_v2_test', $owner->selectOne('SELECT DATABASE() AS db', [], false)->db);
        $this->assertSame(0, $owner->transactionLevel());
        $this->assertFalse($owner->getPdo()->inTransaction());

        $log = WhatsappLog::create([
            'phone' => '081234567890',
            'message_type' => 'REGISTRATION_SUCCESS',
            'message' => 'MariaDB row lock test',
            'provider' => 'FAKE',
            'status' => 'PENDING',
            'attempt_count' => 0,
        ]);
        $before = $log->fresh()->getAttributes();
        config(['database.connections.mysql_lock_test' => config('database.connections.mysql')]);
        $contender = DB::connection('mysql_lock_test');
        try {
            $this->assertSame('ppdb_v2_test', $contender->selectOne('SELECT DATABASE() AS db', [], false)->db);
            $this->assertNotSame((int) $owner->selectOne('SELECT CONNECTION_ID() AS cid', [], false)->cid, (int) $contender->selectOne('SELECT CONNECTION_ID() AS cid', [], false)->cid);
            $contender->statement('SET SESSION innodb_lock_wait_timeout = 2');
            $this->assertSame(2, (int) $contender->selectOne('SELECT @@session.innodb_lock_wait_timeout AS timeout', [], false)->timeout);

            $owner->beginTransaction();
            $locked = $owner->table('whatsapp_logs')->where('id', $log->id)->lockForUpdate()->first();
            $this->assertNotNull($locked);
            $this->assertTrue($owner->getPdo()->inTransaction());

            $exception = null;
            $started = hrtime(true);
            try {
                $contender->transaction(function () use ($contender, $log): void {
                    $contender->table('whatsapp_logs')->where('id', $log->id)->update(['attempt_count' => 1]);
                }, 1);
            } catch (QueryException $caught) {
                $exception = $caught;
            }
            $elapsed = (hrtime(true) - $started) / 1000000000;
            $this->assertNotNull($exception);
            $this->assertSame('HY000', (string) $exception->errorInfo[0]);
            $this->assertSame(1205, (int) $exception->errorInfo[1]);
            $this->assertGreaterThanOrEqual(1.5, $elapsed);
            $this->assertSame(0, $contender->transactionLevel());
            $this->assertFalse($contender->getPdo()->inTransaction());
            $this->assertTrue($owner->getPdo()->inTransaction());
            $this->assertSame($before, $log->fresh()->getAttributes());

            $owner->commit();
            $this->assertSame(0, $owner->transactionLevel());
            $this->assertFalse($owner->getPdo()->inTransaction());
            $affected = $contender->transaction(fn () => $contender->table('whatsapp_logs')->where('id', $log->id)->update(['attempt_count' => 1]));
            $this->assertSame(1, $affected);
            $this->assertSame(1, (int) $log->fresh()->attempt_count);
            $this->assertSame(0, $contender->transactionLevel());
            $this->assertFalse($contender->getPdo()->inTransaction());
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            if ($contender->transactionLevel() > 0) {
                $contender->rollBack();
            }
            DB::purge('mysql_lock_test');
            config(['database.connections.mysql_lock_test' => null]);
        }
        Http::assertNothingSent();
    }
}
