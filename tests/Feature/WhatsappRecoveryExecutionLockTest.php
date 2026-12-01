<?php

namespace Tests\Feature;

use App\Console\Commands\ReconcilePendingWhatsappEvents;
use App\Services\WhatsappWebhookService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class WhatsappRecoveryExecutionLockTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.meta.phone_number_id' => '987654321']);
    }

    public function test_existing_lock_skips_recovery_without_releasing_owner_lock(): void
    {
        $lock = Cache::store('database')->lock(ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY, 900);
        $this->assertTrue($lock->get());
        try {
            $this->mock(WhatsappWebhookService::class)->shouldReceive('processStoredEvent')->never();
            $this->artisan('whatsapp:reconcile-pending')
                ->expectsOutput('Recovery skipped: another execution holds the lock.')
                ->assertExitCode(0);
            $contender = Cache::store('database')->lock(ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY, 900);
            $this->assertFalse($contender->get());
            $this->assertTrue($lock->isOwnedByCurrentProcess());
        } finally {
            $lock->release();
        }
        $this->assertLockAvailable();
    }

    public function test_lock_backend_failure_prevents_recovery(): void
    {
        Cache::shouldReceive('store')->once()->with('database')->andThrow(new RuntimeException('PRIVATE_LOCK_ERROR'));
        $this->mock(WhatsappWebhookService::class)->shouldReceive('processStoredEvent')->never();
        $this->artisan('whatsapp:reconcile-pending')
            ->expectsOutput('Unable to acquire WhatsApp recovery execution lock.')
            ->doesntExpectOutput('PRIVATE_LOCK_ERROR')
            ->assertExitCode(1);
    }

    public function test_successful_batch_releases_lock_for_next_execution(): void
    {
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertLockAvailable();
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertLockAvailable();
    }

    public function test_batch_query_failure_releases_execution_lock(): void
    {
        $armed = true;
        $failureTriggered = false;
        DB::connection()->beforeExecuting(function ($query) use (&$armed, &$failureTriggered): void {
            if ($armed && str_contains(strtolower($query), 'whatsapp_webhook_events')) {
                $failureTriggered = true;
                throw new RuntimeException('PRIVATE_BATCH_QUERY_ERROR');
            }
        });

        try {
            $this->artisan('whatsapp:reconcile-pending')
                ->expectsOutput('WhatsApp recovery batch failed.')
                ->doesntExpectOutput('PRIVATE_BATCH_QUERY_ERROR')
                ->assertExitCode(1);
            $this->assertTrue($failureTriggered);
        } finally {
            $armed = false;
        }

        $this->assertLockAvailable();
        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->assertLockAvailable();
    }

    private function assertLockAvailable(): void
    {
        $lock = Cache::store('database')->lock(ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY, 900);
        $this->assertTrue($lock->get());
        $this->assertTrue($lock->release());
    }

    public function test_expired_lock_cannot_release_new_owner(): void
    {
        $key = ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY;
        $ttl = ReconcilePendingWhatsappEvents::EXECUTION_LOCK_SECONDS;
        $owner = Cache::store('database')->lock($key, $ttl);
        $successor = Cache::store('database')->lock($key, $ttl);
        $this->assertSame(900, $ttl);
        $this->assertTrue($owner->get());
        try {
            $this->assertFalse($successor->get());
            $this->travel($ttl + 1)->seconds();
            $this->assertTrue($successor->get());
            $this->assertFalse($owner->isOwnedByCurrentProcess());
            $this->assertFalse($owner->release());
            $this->assertTrue($successor->isOwnedByCurrentProcess());
            $probe = Cache::store('database')->lock($key, $ttl);
            $this->assertFalse($probe->get());
            $this->assertTrue($successor->release());
        } finally {
            $successor->release();
            $owner->release();
            $this->travelBack();
        }
        $this->assertLockAvailable();
    }

    public function test_recovery_reports_ownership_loss_without_releasing_successor(): void
    {
        $key = ReconcilePendingWhatsappEvents::EXECUTION_LOCK_KEY;
        $ttl = ReconcilePendingWhatsappEvents::EXECUTION_LOCK_SECONDS;
        $successor = Cache::store('database')->lock($key, $ttl);
        $armed = true;
        $triggered = false;
        $acquired = false;
        DB::connection()->beforeExecuting(function ($query) use (&$armed, &$triggered, &$acquired, $successor, $ttl): void {
            if (! $armed || $triggered || ! str_contains(strtolower($query), 'whatsapp_webhook_events')) {
                return;
            }
            $triggered = true;
            $this->travel($ttl + 1)->seconds();
            $acquired = $successor->get();
        });
        try {
            $this->artisan('whatsapp:reconcile-pending')
                ->expectsOutput('WhatsApp recovery execution lock ownership lost.')
                ->assertExitCode(1);
            $this->assertTrue($triggered);
            $this->assertTrue($acquired);
            $this->assertTrue($successor->isOwnedByCurrentProcess());
            $probe = Cache::store('database')->lock($key, $ttl);
            $this->assertFalse($probe->get());
            $this->assertTrue($successor->release());
        } finally {
            $armed = false;
            $successor->release();
            $this->travelBack();
        }
        $this->assertLockAvailable();
    }
}
