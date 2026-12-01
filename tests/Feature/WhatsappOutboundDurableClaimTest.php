<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Services\WhatsappOutboundClaimService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsappOutboundDurableClaimTest extends TestCase
{
    private const CONNECTION = 'outbound_claim_test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.' . self::CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        DB::purge(self::CONNECTION);

        Schema::connection(self::CONNECTION)->create('whatsapp_logs', function (Blueprint $table) {
            $table->id();
            $table->string('phone');
            $table->text('message');
            $table->string('provider');
            $table->string('status');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('outbound_state', 30)->nullable();
            $table->timestamp('outbound_started_at')->nullable();
            $table->boolean('outbound_retryable')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        try {
            DB::purge(self::CONNECTION);
        } finally {
            parent::tearDown();
        }
    }

    private function makeLog(array $attributes = []): WhatsappLog
    {
        return WhatsappLog::on(self::CONNECTION)->create(array_merge([
            'phone' => '081234567890',
            'message' => 'Durable claim test',
        ], $attributes));
    }

    public function test_claim_persists_actual_meta_provider_identity(): void
    {
        $log = $this->makeLog(['provider' => 'FAKE']);
        $this->assertSame('FAKE', $log->fresh()->provider);
        $claimed = (new WhatsappOutboundClaimService())->claim($log);
        $this->assertNotNull($claimed);
        $this->assertSame('META_CLOUD', $claimed->provider);
        $this->assertSame('META_CLOUD', $log->fresh()->provider);
        $this->assertSame('IN_FLIGHT', $log->fresh()->outbound_state);
        $this->assertSame(1, $log->fresh()->attempt_count);
        $this->assertSame(0, $log->getConnection()->transactionLevel());
    }


    public function test_initial_claim_is_committed(): void
    {
        $log = $this->makeLog();
        $service = new WhatsappOutboundClaimService();
        $this->assertSame(0, $log->getConnection()->transactionLevel());

        $claimed = $service->claim($log);

        $this->assertNotNull($claimed);
        $this->assertSame(0, $log->getConnection()->transactionLevel());
        $this->assertSame($log->id, $claimed->id);
        $this->assertSame('IN_FLIGHT', $claimed->outbound_state);
        $this->assertSame('PENDING', $claimed->status);
        $this->assertSame(1, $claimed->attempt_count);
        $this->assertFalse($claimed->outbound_retryable);
        $this->assertNotNull($claimed->outbound_started_at);

        $this->assertDatabaseHas('whatsapp_logs', [
            'id' => $log->id,
            'outbound_state' => 'IN_FLIGHT',
            'attempt_count' => 1,
            'outbound_retryable' => false,
        ], self::CONNECTION);
    }

    public function test_duplicate_claim_is_rejected(): void
    {
        $log = $this->makeLog();
        $service = new WhatsappOutboundClaimService();
        $this->assertNotNull($service->claim($log));
        $log->refresh();
        $startedAt = $log->outbound_started_at->copy();

        $this->assertNull($service->claim($log));
        $log->refresh();
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame('IN_FLIGHT', $log->outbound_state);
        $this->assertTrue($startedAt->equalTo($log->outbound_started_at));
    }

    public function test_stale_model_cannot_claim_the_same_log_twice(): void
    {
        $log = $this->makeLog();
        $stale = WhatsappLog::on(self::CONNECTION)->findOrFail($log->id);
        $service = new WhatsappOutboundClaimService();

        $this->assertNotNull($service->claim($log));
        $this->assertNull($stale->outbound_state);
        $this->assertNull($service->claim($stale));
        $this->assertSame(1, $stale->refresh()->attempt_count);
        $this->assertSame('IN_FLIGHT', $stale->outbound_state);
    }

    public function test_valid_retry_can_be_claimed(): void
    {
        $log = $this->makeLog([
            'status' => 'FAILED',
            'attempt_count' => 1,
            'outbound_state' => 'RETRYABLE_FAILURE',
            'outbound_started_at' => now()->subHour(),
            'outbound_retryable' => true,
            'error_message' => 'Previous retryable failure',
            'failed_at' => now()->subHour(),
        ]);
        $previousStartedAt = $log->outbound_started_at->copy();
        $claimed = (new WhatsappOutboundClaimService())->claim($log);

        $this->assertNotNull($claimed);
        $this->assertSame('IN_FLIGHT', $claimed->outbound_state);
        $this->assertSame('PENDING', $claimed->status);
        $this->assertSame(2, $claimed->attempt_count);
        $this->assertFalse($claimed->outbound_retryable);
        $this->assertNull($claimed->error_message);
        $this->assertNull($claimed->failed_at);
        $this->assertTrue($claimed->outbound_started_at->greaterThan($previousStartedAt));
        $this->assertSame(0, $claimed->getConnection()->transactionLevel());
    }

    public function test_historical_logs_cannot_be_claimed(): void
    {
        $service = new WhatsappOutboundClaimService();

        foreach (['PENDING', 'FAILED', 'SUCCESS'] as $status) {
            $log = $this->makeLog([
                'status' => $status,
                'attempt_count' => 1,
            ]);
            $before = $log->refresh()->getAttributes();

            $this->assertNull($service->claim($log));
            $this->assertSame($before, $log->refresh()->getAttributes());
        }
    }

    public function test_deleted_record_cannot_be_claimed(): void
    {
        $log = $this->makeLog();
        $stale = WhatsappLog::on(self::CONNECTION)->findOrFail($log->id);
        $log->delete();

        $this->assertNull((new WhatsappOutboundClaimService())->claim($stale));
        $this->assertDatabaseMissing('whatsapp_logs', ['id' => $stale->id], self::CONNECTION);
    }

    public function test_persistence_failure_rolls_back_claim(): void
    {
        $log = $this->makeLog(['provider' => 'FAKE']);
        $before = $log->refresh()->getAttributes();
        $dispatcher = WhatsappLog::getEventDispatcher();
        WhatsappLog::setEventDispatcher(clone $dispatcher);

        try {
            WhatsappLog::updated(function (WhatsappLog $updated) use ($log) {
                if ($updated->id === $log->id) {
                    throw new \RuntimeException('Simulated claim persistence failure.');
                }
            });

            try {
                (new WhatsappOutboundClaimService())->claim($log);
                $this->fail('Claim should have failed.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Simulated claim persistence failure.', $exception->getMessage());
            }
        } finally {
            WhatsappLog::setEventDispatcher($dispatcher);
        }

        $this->assertSame(0, $log->getConnection()->transactionLevel());
        $this->assertSame($before, $log->refresh()->getAttributes());
        $this->assertNotNull((new WhatsappOutboundClaimService())->claim($log));
        $this->assertSame(1, $log->refresh()->attempt_count);
    }

    public function test_maximum_attempt_limit_is_preserved(): void
    {
        $log = $this->makeLog([
            'status' => 'FAILED',
            'attempt_count' => 3,
            'outbound_state' => 'RETRYABLE_FAILURE',
            'outbound_started_at' => now()->subHour(),
            'outbound_retryable' => true,
        ]);
        $before = $log->refresh()->getAttributes();

        $this->assertNull((new WhatsappOutboundClaimService())->claim($log));
        $this->assertSame($before, $log->refresh()->getAttributes());
    }

    public function test_outer_transaction_blocks_claim(): void
    {
        $log = $this->makeLog();
        $before = $log->refresh()->getAttributes();
        $connection = $log->getConnection();
        $connection->beginTransaction();

        try {
            $this->assertSame(1, $connection->transactionLevel());

            try {
                (new WhatsappOutboundClaimService())->claim($log);
                $this->fail('Claim inside outer transaction must be rejected.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound claim requires an independent transaction.', $exception->getMessage());
            }

            $this->assertSame(1, $connection->transactionLevel());
            $this->assertSame($before, $log->refresh()->getAttributes());
        } finally {
            $connection->rollBack(0);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($before, $log->refresh()->getAttributes());
    }

    public function test_nested_transaction_blocks_claim(): void
    {
        $log = $this->makeLog();
        $before = $log->refresh()->getAttributes();
        $connection = $log->getConnection();
        $connection->beginTransaction();
        $connection->beginTransaction();

        try {
            $this->assertSame(2, $connection->transactionLevel());

            try {
                (new WhatsappOutboundClaimService())->claim($log);
                $this->fail('Claim inside nested transaction must be rejected.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound claim requires an independent transaction.', $exception->getMessage());
            }

            $this->assertSame(2, $connection->transactionLevel());
            $this->assertSame($before, $log->refresh()->getAttributes());
        } finally {
            $connection->rollBack(0);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($before, $log->refresh()->getAttributes());
    }

    public function test_claim_succeeds_after_outer_transaction_commits(): void
    {
        $log = $this->makeLog();
        $before = $log->refresh()->getAttributes();
        $connection = $log->getConnection();
        $service = new WhatsappOutboundClaimService();
        $connection->beginTransaction();

        try {
            try {
                $service->claim($log);
                $this->fail('Claim must wait until outer transaction ends.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound claim requires an independent transaction.', $exception->getMessage());
            }

            $this->assertSame($before, $log->refresh()->getAttributes());
            $connection->commit();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
        }

        $this->assertSame(0, $connection->transactionLevel());
        $claimed = $service->claim($log);
        $this->assertNotNull($claimed);
        $this->assertSame('IN_FLIGHT', $claimed->outbound_state);
        $this->assertSame(1, $claimed->attempt_count);
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function test_direct_pdo_transaction_blocks_claim(): void
    {
        $log = $this->makeLog();
        $service = app(\App\Services\WhatsappOutboundClaimService::class);
        $connection = $log->getConnection();
        $pdo = $connection->getPdo();
        $before = $log->refresh()->getAttributes();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($pdo->inTransaction());

        $pdo->beginTransaction();

        try {
            $this->assertSame(0, $connection->transactionLevel());
            $this->assertTrue($pdo->inTransaction());

            try {
                $service->claim($log);
                $this->fail('Direct PDO transaction must block outbound claim.');
            } catch (\LogicException $exception) {
                $this->assertSame('WhatsApp outbound claim requires an independent transaction.', $exception->getMessage());
            }

            $this->assertSame($before, $log->fresh()->getAttributes());
            $this->assertTrue($pdo->inTransaction());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame($before, $log->fresh()->getAttributes());

        $claimed = $service->claim($log);

        $this->assertNotNull($claimed);
        $this->assertSame('IN_FLIGHT', $claimed->outbound_state);
        $this->assertSame(1, $claimed->attempt_count);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($pdo->inTransaction());
    }
}
