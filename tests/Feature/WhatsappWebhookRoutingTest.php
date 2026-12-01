<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class WhatsappWebhookRoutingTest extends TestCase
{
    public function test_get_webhook_returns_service_unavailable(): void
    {
        $this->get('/webhooks/whatsapp')
            ->assertStatus(503)
            ->assertSeeText('Webhook unavailable.');
    }

    public function test_post_webhook_returns_service_unavailable(): void
    {
        $this->postJson('/webhooks/whatsapp', ['object' => 'whatsapp_business_account'])
            ->assertStatus(503)
            ->assertSeeText('Webhook unavailable.');
    }

    public function test_webhook_routes_are_registered(): void
    {
        $verify = Route::getRoutes()->getByName('webhooks.whatsapp.verify');
        $receive = Route::getRoutes()->getByName('webhooks.whatsapp.receive');
        $this->assertNotNull($verify);
        $this->assertNotNull($receive);
        $this->assertSame('webhooks/whatsapp', $verify->uri());
        $this->assertSame('webhooks/whatsapp', $receive->uri());
        $this->assertContains('GET', $verify->methods());
        $this->assertContains('POST', $receive->methods());
    }

    public function test_webhook_routes_are_stateless(): void
    {
        foreach (['webhooks.whatsapp.verify', 'webhooks.whatsapp.receive'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertSame([], $route->gatherMiddleware());
        }
    }

    public function test_webhook_is_disabled_by_default(): void
    {
        $this->assertFalse(config('services.whatsapp.webhook.enabled'));
    }

    public function test_webhook_configuration_is_independent_of_outbound_sending(): void
    {
        config(['services.whatsapp.enabled' => true]);
        $this->assertFalse(config('services.whatsapp.webhook.enabled'));
        config(['services.whatsapp.enabled' => false, 'services.whatsapp.webhook.enabled' => true]);
        $this->assertTrue(config('services.whatsapp.webhook.enabled'));
        $this->assertFalse(config('services.whatsapp.enabled'));
    }
}
