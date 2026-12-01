<?php

namespace App\Http\Controllers;

use App\Services\WhatsappWebhookService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsappWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        if (! config('services.whatsapp.webhook.enabled', false)) {
            return response('Webhook unavailable.', 503);
        }

        $expectedToken = config('services.whatsapp.webhook.verify_token');

        if (! is_string($expectedToken) || trim($expectedToken) === '') {
            return response('Webhook unavailable.', 503);
        }

        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        if ($mode !== 'subscribe' || ! is_string($token) || ! hash_equals($expectedToken, $token)) {
            return response('Forbidden.', 403);
        }

        if (! is_string($challenge) || $challenge === '') {
            return response('Invalid challenge.', 400);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): Response
    {
        if (! config('services.whatsapp.webhook.enabled', false)) {
            return response('Webhook unavailable.', 503);
        }

        $appSecret = config('services.whatsapp.webhook.app_secret');

        if (! is_string($appSecret) || trim($appSecret) === '') {
            return response('Webhook unavailable.', 503);
        }

        $signature = $request->header('X-Hub-Signature-256');

        if (! is_string($signature) || ! preg_match('/\Asha256=[a-f0-9]{64}\z/', $signature)) {
            return response('Forbidden.', 403);
        }

        $rawBody = $request->getContent();
        $expectedSignature = 'sha256='.hash_hmac('sha256', $rawBody, $appSecret);

        if (! hash_equals($expectedSignature, $signature)) {
            return response('Forbidden.', 403);
        }

        try {
            $document = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
            $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return response('Invalid JSON payload.', 400);
        }

        if (! is_array($payload)
            || ($payload['object'] ?? null) !== 'whatsapp_business_account'
            || ! isset($payload['entry'])
            || ! is_array($payload['entry'])
            || ! array_is_list($payload['entry'])
            || $payload['entry'] === []) {
            return response('Invalid webhook payload.', 400);
        }

        if (! $this->hasValidJsonStructure($document)) {
            return response('Invalid webhook payload.', 400);
        }

        $expectedWabaId = config('services.whatsapp.meta.business_account_id');
        $expectedPhoneId = config('services.whatsapp.meta.phone_number_id');

        if (! is_string($expectedWabaId) || trim($expectedWabaId) === ''
            || ! is_string($expectedPhoneId) || trim($expectedPhoneId) === '') {
            return response('Webhook unavailable.', 503);
        }

        foreach ($payload['entry'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['id'] ?? null)) {
                return response('Invalid webhook payload.', 400);
            }

            if (! hash_equals($expectedWabaId, $entry['id'])) {
                return response('Forbidden.', 403);
            }

            $changes = $entry['changes'] ?? null;

            if (! is_array($changes) || ! array_is_list($changes) || $changes === []) {
                return response('Invalid webhook payload.', 400);
            }

            foreach ($changes as $change) {
                if (! is_array($change) || ! is_string($change['field'] ?? null)) {
                    return response('Invalid webhook payload.', 400);
                }

                if ($change['field'] !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? null;

                if (! is_array($value)
                    || ($value['messaging_product'] ?? null) !== 'whatsapp'
                    || ! is_array($value['metadata'] ?? null)
                    || ! is_string($value['metadata']['phone_number_id'] ?? null)) {
                    return response('Invalid webhook payload.', 400);
                }

                if (! hash_equals($expectedPhoneId, $value['metadata']['phone_number_id'])) {
                    return response('Forbidden.', 403);
                }
            }
        }

        $service = app(WhatsappWebhookService::class);

        if (! $service->validatePayload($payload)) {
            return response('Invalid delivery payload.', 400);
        }

        try {
            $service->processPayload($payload);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::error(
                'WhatsApp webhook processing failed.',
                ['exception_type' => get_class($exception)]
            );

            return response('Webhook processing failed.', 500);
        }

        return response('EVENT_RECEIVED', 200);
    }

    private function hasValidJsonStructure(mixed $document): bool
    {
        if (! $document instanceof \stdClass || ! is_array($document->entry ?? null)) {
            return false;
        }

        foreach ($document->entry as $entry) {
            if (! $entry instanceof \stdClass || ! is_array($entry->changes ?? null)) {
                return false;
            }

            foreach ($entry->changes as $change) {
                if (! $change instanceof \stdClass) {
                    return false;
                }

                if (($change->field ?? null) !== 'messages') {
                    continue;
                }

                $value = $change->value ?? null;
                if (! $value instanceof \stdClass
                    || ! ($value->metadata ?? null) instanceof \stdClass) {
                    return false;
                }

                if (! property_exists($value, 'statuses')) {
                    continue;
                }

                if (! is_array($value->statuses)) {
                    return false;
                }

                foreach ($value->statuses as $status) {
                    if (! $status instanceof \stdClass) {
                        return false;
                    }
                }
            }
        }

        return true;
    }
}
