<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

use InvalidArgumentException;
use RuntimeException;

use App\Contracts\WhatsAppProvider;
use App\Enums\WhatsappOutboundState as State;

class MetaWhatsappProvider implements WhatsAppProvider
{
    public function __construct(
        protected WhatsappPhoneNormalizer $phoneNormalizer
    ) {
    }

    public function sendTemplate(
        string $recipient,
        string $template,
        string $languageCode = 'id',
        array $parameters = []
    ): array {
        if (! config('services.whatsapp.enabled')) {
            throw new RuntimeException(
                'Pengiriman WhatsApp dinonaktifkan.'
            );
        }

        $token = config('services.whatsapp.meta.access_token');
        $phoneNumberId = config('services.whatsapp.meta.phone_number_id');
        $apiVersion = config('services.whatsapp.meta.api_version');
        $timeout = (int) config(
            'services.whatsapp.meta.timeout',
            15
        );

        if (! $token) {
            throw new InvalidArgumentException(
                'META_WHATSAPP_ACCESS_TOKEN belum dikonfigurasi.'
            );
        }

        if (! $phoneNumberId) {
            throw new InvalidArgumentException(
                'META_WHATSAPP_PHONE_NUMBER_ID belum dikonfigurasi.'
            );
        }

        if (! $apiVersion) {
            throw new InvalidArgumentException(
                'META_WHATSAPP_API_VERSION belum dikonfigurasi.'
            );
        }

        $recipient = $this->phoneNormalizer->normalize($recipient);

        $templatePayload = [
            'name' => $template,
            'language' => [
                'code' => $languageCode,
            ],
        ];

        if ($parameters !== []) {
            $templatePayload['components'] = [
                [
                    'type' => 'body',
                    'parameters' => array_map(
                        fn ($value) => [
                            'type' => 'text',
                            'text' => (string) $value,
                        ],
                        $parameters
                    ),
                ],
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $recipient,
            'type' => 'template',
            'template' => $templatePayload,
        ];

        $url = sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            $apiVersion,
            $phoneNumberId
        );

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout($timeout)
                ->post($url, $payload);
        } catch (ConnectionException $exception) {
            return [
                'success' => false,
                'message_id' => null,
                'error' => 'Meta WhatsApp API connection outcome is uncertain.',
                'response' => null,
                'status_code' => null,
                'retryable' => false,
                'ambiguous' => true,
                'outbound_state' => State::UNCERTAIN->value,
            ];
        }

        return $this->parseResponse($response);
    }

    protected function parseResponse(Response $response): array
    {
        $json = $response->json();
        $statusCode = $response->status();

        if ($response->successful()) {
            $messageId = data_get($json, 'messages.0.id');

            $validMessageId = is_string($messageId)
                && trim($messageId) !== ''
                && trim($messageId) === $messageId
                && strlen($messageId) <= 150
                && $messageId !== 'fake-message-id';

            $state = $validMessageId ? State::CONFIRMED : State::UNCERTAIN;

            return [
                'success' => true,
                'message_id' => $validMessageId ? $messageId : null,
                'response' => $json,
                'status_code' => $statusCode,
                'retryable' => false,
                'ambiguous' => ! $validMessageId,
                'outbound_state' => $state->value,
            ];
        }

        $error = data_get($json, 'error');
        $errorCode = data_get($json, 'error.code');
        $errorMessage = data_get($json, 'error.message');

        $confirmedRateLimit = $statusCode === 429
            && is_array($json)
            && is_array($error)
            && is_int($errorCode)
            && in_array($errorCode, [4, 80007, 130429, 131056], true)
            && is_string($errorMessage)
            && trim($errorMessage) !== ''
            && ! array_key_exists('messages', $json);

        $state = match (true) {
            $confirmedRateLimit => State::RETRYABLE_FAILURE,
            in_array($statusCode, [400, 401, 403], true) => State::PERMANENT_FAILURE,
            default => State::UNCERTAIN,
        };

        return [
            'success' => false,
            'message_id' => null,
            'error' => 'Meta WhatsApp API request failed (HTTP ' . $statusCode . ').',
            'response' => $json,
            'status_code' => $statusCode,
            'retryable' => $state->allowsRetry(),
            'ambiguous' => $state === State::UNCERTAIN,
            'outbound_state' => $state->value,
        ];
    }
}
