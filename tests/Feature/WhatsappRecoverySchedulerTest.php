<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class WhatsappRecoverySchedulerTest extends TestCase
{
    private function recoveryEvents(): array
    {
        return array_values(array_filter(app(Schedule::class)->events(), static fn ($event) => str_contains((string) ($event->command ?? ''), 'whatsapp:reconcile-pending')));
    }

    private function recoveryEvent(): Event
    {
        $events = $this->recoveryEvents();
        $this->assertCount(1, $events);

        return $events[0];
    }

    public function test_recovery_scheduler_is_registered_exactly_once(): void
    {
        $this->assertCount(1, $this->recoveryEvents());
    }

    public function test_recovery_scheduler_runs_every_five_minutes(): void
    {
        $this->assertSame('*/5 * * * *', $this->recoveryEvent()->expression);
    }

    public function test_recovery_scheduler_uses_batch_limit_of_one_hundred(): void
    {
        $this->assertStringContainsString('whatsapp:reconcile-pending --limit=100', $this->recoveryEvent()->command);
    }

    public function test_recovery_scheduler_prevents_overlapping(): void
    {
        $this->assertTrue($this->recoveryEvent()->withoutOverlapping);
    }

    public function test_recovery_scheduler_mutex_expires_after_fifteen_minutes(): void
    {
        $this->assertSame(15, $this->recoveryEvent()->expiresAt);
    }

    public function test_disabled_webhook_prevents_scheduled_recovery(): void
    {
        config(['services.whatsapp.webhook.enabled' => false]);
        $this->assertFalse($this->recoveryEvent()->filtersPass($this->app));
    }

    public function test_enabled_webhook_allows_scheduled_recovery(): void
    {
        config(['services.whatsapp.webhook.enabled' => true]);
        $this->assertTrue($this->recoveryEvent()->filtersPass($this->app));
    }
}
