<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappTemplateJob;
use App\Models\AdmissionPath;
use App\Models\Major;
use App\Models\PpdbPeriod;
use App\Models\ReenrollmentPayment;
use App\Models\Registration;
use App\Models\School;
use App\Models\WhatsappLog;
use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappNotificationService;
use App\Services\WhatsappService;
use App\Services\WhatsappWebhookService;
use Tests\Concerns\SafeDatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsappEndToEndIntegrationTest extends TestCase
{
    use SafeDatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp.provider' => 'meta',
            'services.whatsapp.enabled' => true,
            'services.whatsapp.meta.access_token' => 'e2e-test-token',
            'services.whatsapp.meta.business_account_id' => '123456789',
            'services.whatsapp.meta.phone_number_id' => '987654321',
            'services.whatsapp.meta.api_version' => 'v26.0',
            'services.whatsapp.meta.timeout' => 15,
            'services.whatsapp.webhook.enabled' => true,
            'services.whatsapp.webhook.app_secret' => 'e2e-test-secret',
            'whatsapp.templates.registration_success' => [
                'name' => 'registration_success',
                'language' => 'id',
            ],
            'whatsapp.templates.reenrollment_payment_received' => [
                'name' => 'reenrollment_payment_received',
                'language' => 'id',
            ],
        ]);

        Queue::fake();
        Http::preventStrayRequests();
    }

    private function makeRegistration(string $status = 'REGISTERED'): Registration
    {
        $school = School::create(['name' => 'WA E2E TEST']);
        $period = PpdbPeriod::create([
            'school_id' => $school->id,
            'name' => '2027/2028',
            'year_start' => 2027,
            'year_end' => 2028,
            'status' => 'OPEN',
            'is_active' => true,
            'number_year' => 2027,
        ]);
        $path = AdmissionPath::create([
            'period_id' => $period->id,
            'name' => 'UMUM',
            'code' => 'WA-E2E',
            'is_active' => true,
        ]);
        $major = Major::create([
            'school_id' => $school->id,
            'code' => 'WAE',
            'name' => 'WA E2E MAJOR',
            'is_active' => true,
        ]);

        return Registration::create([
            'period_id' => $period->id,
            'admission_path_id' => $path->id,
            'major_id' => $major->id,
            'registration_number' => 'WA-E2E-001',
            'nik' => '3311111111999003',
            'full_name' => 'WA E2E STUDENT',
            'origin_school' => 'SMP TEST',
            'whatsapp' => '081211118888',
            'data_source' => 'ADMIN',
            'status' => $status,
            'registered_at' => now(),
            'accepted_at' => in_array($status, ['ACCEPTED', 'REENROLLED'], true) ? now() : null,
            'reenrolled_at' => $status === 'REENROLLED' ? now() : null,
        ]);
    }

    private function queuedJob(WhatsappLog $log): SendWhatsappTemplateJob
    {
        $jobs = Queue::pushed(SendWhatsappTemplateJob::class,
            fn ($job) => $job->whatsappLogId === $log->id);

        $this->assertCount(1, $jobs);

        return $jobs->first();
    }

    private function fakeMetaResponse(array $body): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response($body, 200),
        ]);
    }

    private function makeStatus(string $status, string $messageId, string $timestamp = '1795680000'): array
    {
        return [
            'id' => $messageId,
            'status' => $status,
            'timestamp' => $timestamp,
        ];
    }

    private function signedWebhook(array $statuses): TestResponse
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '123456789',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => '987654321'],
                        'statuses' => $statuses,
                    ],
                ]],
            ]],
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'e2e-test-secret'),
        ], $body);
    }

    public function test_registration_notification_complete_delivery_lifecycle(): void
    {
        $registration = $this->makeRegistration();
        $messageId = 'wamid.e2e.registration';
        $this->fakeMetaResponse(['messages' => [['id' => $messageId]]]);

        $log = app(WhatsappNotificationService::class)->registrationSuccess($registration);
        $this->assertSame($registration->id, $log->registration_id);
        $this->assertSame('REGISTRATION_SUCCESS', $log->message_type);
        $this->assertSame('PENDING', $log->status);
        $this->assertSame(0, $log->attempt_count);
        $this->assertNull($log->delivery_status);
        Http::assertNothingSent();

        $job = $this->queuedJob($log);
        $this->assertSame('registration_success', $job->templateName);
        $this->assertSame('id', $job->languageCode);
        $this->assertSame([$registration->full_name, $registration->registration_number, $registration->major->name], $job->bodyParameters);
        $job->handle(app(WhatsappService::class));

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('META_CLOUD', $log->provider);
        $this->assertSame($messageId, $log->provider_message_id);
        $this->assertSame('ACCEPTED', $log->delivery_status);
        $this->assertSame(1, $log->attempt_count);
        $this->assertNotNull($log->sent_at);
        Http::assertSentCount(1);

        $this->signedWebhook([$this->makeStatus('sent', $messageId, '1795680000')])->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $this->assertSame('SENT', $log->fresh()->delivery_status);
        $this->assertSame(1795680000, $log->fresh()->delivery_sent_at->getTimestamp());

        $this->signedWebhook([$this->makeStatus('delivered', $messageId, '1795680100')])->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        $this->assertSame(1795680100, $log->fresh()->delivered_at->getTimestamp());

        $this->signedWebhook([$this->makeStatus('read', $messageId, '1795680200')])->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $log->refresh();
        $this->assertSame('READ', $log->delivery_status);
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame(1795680200, $log->read_at->getTimestamp());
        $this->assertSame(1795680200, $log->delivery_updated_at->getTimestamp());
        $this->assertSame(1, $log->attempt_count);
        $this->assertNull($log->delivery_failed_at);
        $this->assertNull($log->error_message);
        $this->assertDatabaseCount('whatsapp_webhook_events', 3);
        $this->assertSame(3, WhatsappWebhookEvent::query()->where('whatsapp_log_id', $log->id)->whereNotNull('processed_at')->count());
        $this->assertSame('REGISTERED', $registration->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_early_signed_webhook_is_reconciled_after_meta_success(): void
    {
        $registration = $this->makeRegistration();
        $messageId = 'wamid.e2e.early';
        $this->fakeMetaResponse(['messages' => [['id' => $messageId]]]);

        $log = app(WhatsappNotificationService::class)->registrationSuccess($registration);
        $this->assertSame('PENDING', $log->status);
        $this->assertNull($log->provider_message_id);

        $this->signedWebhook([$this->makeStatus('delivered', $messageId)])->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertSame($messageId, $event->provider_message_id);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
        $this->assertSame('PENDING', $log->fresh()->status);
        Http::assertNothingSent();

        $this->queuedJob($log)->handle(app(WhatsappService::class));

        $log->refresh();
        $event->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('META_CLOUD', $log->provider);
        $this->assertSame($messageId, $log->provider_message_id);
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertSame(1795680000, $log->delivered_at->getTimestamp());
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame(0, $event->recovery_attempt_count);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        Http::assertSentCount(1);
    }

    public function test_duplicate_signed_webhook_after_actual_service_send_is_idempotent(): void
    {
        $registration = $this->makeRegistration();
        $messageId = 'wamid.e2e.duplicate';
        $this->fakeMetaResponse(['messages' => [['id' => $messageId]]]);

        $notification = app(WhatsappNotificationService::class);
        $log = $notification->registrationSuccess($registration);
        $job = $this->queuedJob($log);
        $service = app(WhatsappService::class);
        $job->handle($service);

        $this->assertSame('SUCCESS', $log->fresh()->status);
        $this->assertSame('ACCEPTED', $log->fresh()->delivery_status);
        Http::assertSentCount(1);

        $statuses = [$this->makeStatus('delivered', $messageId)];
        $this->signedWebhook($statuses)->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNotNull($event->processed_at);
        $processedAt = $event->processed_at->getTimestamp();
        $deliveredAt = $log->fresh()->delivered_at->getTimestamp();
        $updatedAt = $log->fresh()->delivery_updated_at->getTimestamp();

        $this->travel(1)->minutes();
        $this->signedWebhook($statuses)->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $duplicateLog = $notification->registrationSuccess($registration);
        $job->handle($service);

        $log->refresh();
        $event->refresh();
        $this->assertSame($log->id, $duplicateLog->id);
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertSame($messageId, $log->provider_message_id);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame($deliveredAt, $log->delivered_at->getTimestamp());
        $this->assertSame($updatedAt, $log->delivery_updated_at->getTimestamp());
        $this->assertSame($processedAt, $event->processed_at->getTimestamp());
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertDatabaseCount('whatsapp_logs', 1);
        Queue::assertPushed(SendWhatsappTemplateJob::class, 1);
        Http::assertSentCount(1);
    }

    public function test_delivery_failure_does_not_trigger_outbound_resend(): void
    {
        $registration = $this->makeRegistration();
        $messageId = 'wamid.e2e.failed';
        $this->fakeMetaResponse(['messages' => [['id' => $messageId]]]);

        $log = app(WhatsappNotificationService::class)->registrationSuccess($registration);
        $job = $this->queuedJob($log);
        $service = app(WhatsappService::class);
        $job->handle($service);

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('ACCEPTED', $log->delivery_status);
        $this->assertNotNull($log->sent_at);
        $sentAt = $log->sent_at->getTimestamp();
        Http::assertSentCount(1);

        $status = $this->makeStatus('failed', $messageId, '1795680100');
        $status['errors'] = [['code' => 131026, 'title' => 'Message undeliverable', 'message' => 'Sensitive test detail']];
        $this->signedWebhook([$status])->assertStatus(200)->assertContent('EVENT_RECEIVED');

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('FAILED', $log->delivery_status);
        $this->assertSame('131026', $log->delivery_error_code);
        $this->assertNull($log->delivery_error_message);
        $this->assertSame(1795680100, $log->delivery_failed_at->getTimestamp());
        $this->assertNull($log->failed_at);
        $this->assertNull($log->error_message);

        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('131026', $event->error_code);
        $this->assertNull($event->error_message);
        $this->assertFalse(str_contains(json_encode($event->payload), 'Sensitive test detail'));

        $this->travel(1)->minutes();
        $job->handle($service);
        $job->failed(new \RuntimeException('Late queue failure callback'));

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('FAILED', $log->delivery_status);
        $this->assertSame($messageId, $log->provider_message_id);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame($sentAt, $log->sent_at->getTimestamp());
        $this->assertSame('131026', $log->delivery_error_code);
        $this->assertNull($log->failed_at);
        $this->assertNull($log->error_message);
        $this->assertSame('REGISTERED', $registration->fresh()->status);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        Http::assertSentCount(1);
    }

    public function test_recovery_command_recovers_failed_automatic_reconciliation(): void
    {
        $registration = $this->makeRegistration();
        $messageId = 'wamid.e2e.recovery';
        $this->fakeMetaResponse(['messages' => [['id' => $messageId]]]);

        $log = app(WhatsappNotificationService::class)->registrationSuccess($registration);
        $job = $this->queuedJob($log);
        $service = app(WhatsappService::class);

        $this->signedWebhook([$this->makeStatus('delivered', $messageId)])->assertStatus(200);
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);

        $originalDispatcher = WhatsappWebhookEvent::getEventDispatcher();
        WhatsappWebhookEvent::setEventDispatcher(clone $originalDispatcher);

        try {
            WhatsappWebhookEvent::updating(function (): void {
                throw new \RuntimeException('Simulated automatic reconciliation persistence failure');
            });
            $job->handle($service);
        } finally {
            WhatsappWebhookEvent::setEventDispatcher($originalDispatcher);
        }

        $log->refresh();
        $event->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('META_CLOUD', $log->provider);
        $this->assertSame($messageId, $log->provider_message_id);
        $this->assertSame('ACCEPTED', $log->delivery_status);
        $this->assertSame(1, $log->attempt_count);
        $this->assertNull($log->delivered_at);
        $this->assertNull($event->processed_at);
        $this->assertNull($event->whatsapp_log_id);
        $this->assertSame(0, $event->recovery_attempt_count);
        Http::assertSentCount(1);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);

        $log->refresh();
        $event->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('DELIVERED', $log->delivery_status);
        $this->assertSame(1795680000, $log->delivered_at->getTimestamp());
        $this->assertSame($log->id, $event->whatsapp_log_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame(1, $event->recovery_attempt_count);
        $this->assertNotNull($event->recovery_last_attempt_at);
        $processedAt = $event->processed_at->getTimestamp();

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $job->handle($service);

        $this->assertSame(1, $event->fresh()->recovery_attempt_count);
        $this->assertSame($processedAt, $event->fresh()->processed_at->getTimestamp());
        $this->assertSame(1, $log->fresh()->attempt_count);
        $this->assertSame('DELIVERED', $log->fresh()->delivery_status);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        Http::assertSentCount(1);
    }

    public function test_multiple_payment_notifications_keep_independent_delivery_statuses(): void
    {
        $registration = $this->makeRegistration('REENROLLED');
        $firstPayment = ReenrollmentPayment::create([
            'registration_id' => $registration->id,
            'amount' => 100000,
        ]);
        $secondPayment = ReenrollmentPayment::create([
            'registration_id' => $registration->id,
            'amount' => 50000,
        ]);

        $firstId = 'wamid.e2e.payment.first';
        $secondId = 'wamid.e2e.payment.second';
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['messages' => [['id' => $firstId]]], 200)
                ->push(['messages' => [['id' => $secondId]]], 200),
        ]);

        $notification = app(WhatsappNotificationService::class);
        $first = $notification->queuePayment($firstPayment, 'reenrollment_payment_received', ['Pertama']);
        $second = $notification->queuePayment($secondPayment, 'reenrollment_payment_received', ['Kedua']);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($firstPayment->id, $first->reenrollment_payment_id);
        $this->assertSame($secondPayment->id, $second->reenrollment_payment_id);
        $this->assertSame($registration->id, $first->registration_id);
        $this->assertSame($registration->id, $second->registration_id);
        $this->assertSame('REENROLLMENT_PAYMENT_RECEIVED', $first->message_type);
        $this->assertSame($first->message_type, $second->message_type);
        $this->assertSame('PENDING', $first->status);
        $this->assertSame('PENDING', $second->status);

        $firstJob = $this->queuedJob($first);
        $secondJob = $this->queuedJob($second);
        $this->assertSame(['Pertama'], $firstJob->bodyParameters);
        $this->assertSame(['Kedua'], $secondJob->bodyParameters);
        $service = app(WhatsappService::class);
        $firstJob->handle($service);
        $secondJob->handle($service);

        $this->assertSame($firstId, $first->fresh()->provider_message_id);
        $this->assertSame($secondId, $second->fresh()->provider_message_id);
        $this->assertSame('ACCEPTED', $first->fresh()->delivery_status);
        $this->assertSame('ACCEPTED', $second->fresh()->delivery_status);
        Http::assertSentCount(2);

        $this->signedWebhook([$this->makeStatus('read', $secondId, '1795680200')])->assertStatus(200);
        $this->assertSame('ACCEPTED', $first->fresh()->delivery_status);
        $this->assertSame('READ', $second->fresh()->delivery_status);

        $this->signedWebhook([$this->makeStatus('delivered', $firstId, '1795680100')])->assertStatus(200);
        $first->refresh();
        $second->refresh();
        $this->assertSame('DELIVERED', $first->delivery_status);
        $this->assertSame('READ', $second->delivery_status);
        $this->assertSame('SUCCESS', $first->status);
        $this->assertSame('SUCCESS', $second->status);
        $this->assertSame(1795680100, $first->delivered_at->getTimestamp());
        $this->assertSame(1795680200, $second->read_at->getTimestamp());
        $this->assertNull($first->read_at);

        $firstEvent = WhatsappWebhookEvent::query()->where('provider_message_id', $firstId)->sole();
        $secondEvent = WhatsappWebhookEvent::query()->where('provider_message_id', $secondId)->sole();
        $this->assertSame($first->id, $firstEvent->whatsapp_log_id);
        $this->assertSame($second->id, $secondEvent->whatsapp_log_id);
        $this->assertNotNull($firstEvent->processed_at);
        $this->assertNotNull($secondEvent->processed_at);

        $duplicate = $notification->queuePayment($firstPayment, 'reenrollment_payment_received', ['Pertama']);
        $this->assertSame($first->id, $duplicate->id);
        $firstJob->handle($service);
        $secondJob->handle($service);
        $this->assertSame(1, $first->fresh()->attempt_count);
        $this->assertSame(1, $second->fresh()->attempt_count);
        $this->assertSame('REENROLLED', $registration->fresh()->status);
        $this->assertDatabaseCount('whatsapp_logs', 2);
        $this->assertDatabaseCount('whatsapp_webhook_events', 2);
        Queue::assertPushed(SendWhatsappTemplateJob::class, 2);
        Http::assertSentCount(2);
    }

    public function test_ambiguous_meta_response_does_not_trigger_resend(): void
    {
        $registration = $this->makeRegistration();
        $this->fakeMetaResponse(['messaging_product' => 'whatsapp', 'messages' => []]);

        $notification = app(WhatsappNotificationService::class);
        $log = $notification->registrationSuccess($registration);
        $job = $this->queuedJob($log);
        $service = app(WhatsappService::class);
        $job->handle($service);

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('META_CLOUD', $log->provider);
        $this->assertNull($log->provider_message_id);
        $this->assertNull($log->delivery_status);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertSame(1, $log->attempt_count);
        $this->assertNotNull($log->error_message);
        $this->assertStringContainsString('META_AMBIGUOUS_RESPONSE', $log->error_message);
        $diagnostic = $log->error_message;
        $response = $log->response;
        Http::assertSentCount(1);

        $this->travel(1)->minutes();
        $duplicate = $notification->registrationSuccess($registration);
        $this->assertSame($log->id, $duplicate->id);
        $job->handle($service);
        $job->failed(new \RuntimeException('Late queue failure callback'));

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame($diagnostic, $log->error_message);
        $this->assertSame($response, $log->response);
        $this->assertNull($log->provider_message_id);
        $this->assertNull($log->delivery_status);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->failed_at);
        $this->assertDatabaseCount('whatsapp_logs', 1);
        $this->assertDatabaseCount('whatsapp_webhook_events', 0);
        Queue::assertPushed(SendWhatsappTemplateJob::class, 1);
        Http::assertSentCount(1);
    }

    public function test_fake_provider_notification_is_isolated_from_signed_webhook(): void
    {
        config(['whatsapp.provider' => 'fake']);
        Http::fake([]);
        $registration = $this->makeRegistration();
        $notification = app(WhatsappNotificationService::class);
        $log = $notification->registrationSuccess($registration);
        $job = $this->queuedJob($log);
        $service = app(WhatsappService::class);
        $job->handle($service);

        $log->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('FAKE', $log->provider);
        $this->assertSame('fake-message-id', $log->provider_message_id);
        $this->assertSame(1, $log->attempt_count);
        $this->assertNotNull($log->sent_at);
        $sentAt = $log->sent_at->getTimestamp();
        $this->assertNull($log->delivery_status);
        Http::assertNothingSent();

        $this->signedWebhook([$this->makeStatus('delivered', 'fake-message-id')])->assertStatus(200)->assertContent('EVENT_RECEIVED');
        $event = WhatsappWebhookEvent::query()->sole();
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);

        $this->artisan('whatsapp:reconcile-pending')->assertExitCode(0);
        $this->travel(1)->minutes();
        $job->handle($service);

        $log->refresh();
        $event->refresh();
        $this->assertSame('SUCCESS', $log->status);
        $this->assertSame('FAKE', $log->provider);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame($sentAt, $log->sent_at->getTimestamp());
        foreach (['delivery_status', 'delivery_sent_at', 'delivered_at', 'read_at', 'delivery_failed_at', 'delivery_error_code', 'delivery_error_message', 'delivery_updated_at'] as $field) {
            $this->assertNull($log->{$field});
        }
        $this->assertNull($event->whatsapp_log_id);
        $this->assertNull($event->processed_at);
        $this->assertSame(0, $event->recovery_attempt_count);
        $this->assertNull($event->recovery_last_attempt_at);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertDatabaseCount('whatsapp_logs', 1);
        Http::assertNothingSent();
    }
}
