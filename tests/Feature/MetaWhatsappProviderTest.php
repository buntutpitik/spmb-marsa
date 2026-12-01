<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppProvider;
use App\Services\MetaWhatsappProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaWhatsappProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.enabled', true);
        config()->set(
            'services.whatsapp.meta.access_token',
            'test-token'
        );
        config()->set(
            'services.whatsapp.meta.phone_number_id',
            '123456789'
        );
        config()->set(
            'services.whatsapp.meta.api_version',
            'v26.0'
        );
        config()->set(
            'services.whatsapp.meta.timeout',
            15
        );
    }

    public function test_meta_provider_implements_contract(): void
    {
        $provider = app(MetaWhatsappProvider::class);

        $this->assertInstanceOf(
            WhatsAppProvider::class,
            $provider
        );
    }

    public function test_meta_provider_sends_template_payload(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [
                    [
                        'input' => '6281234567890',
                        'wa_id' => '6281234567890',
                    ],
                ],
                'messages' => [
                    [
                        'id' => 'wamid.test123',
                    ],
                ],
            ], 200),
        ]);

        $provider = app(MetaWhatsappProvider::class);

        $result = $provider->sendTemplate(
            '081234567890',
            'registration_success',
            'id',
            [
                'Ahmad Fauzan',
                'MARSA-2027-RPL-0001',
            ]
        );

        $this->assertTrue($result['success']);
        $this->assertSame(
            'wamid.test123',
            $result['message_id']
        );
        $this->assertFalse($result['retryable']);

        Http::assertSent(function ($request) {
            return $request->url()
                === 'https://graph.facebook.com/v26.0/123456789/messages'
                && $request['messaging_product'] === 'whatsapp'
                && $request['recipient_type'] === 'individual'
                && $request['to'] === '6281234567890'
                && $request['type'] === 'template'
                && $request['template']['name']
                    === 'registration_success'
                && $request['template']['language']['code']
                    === 'id'
                && $request['template']['components'][0]['parameters'][0]['text']
                    === 'Ahmad Fauzan'
                && $request['template']['components'][0]['parameters'][1]['text']
                    === 'MARSA-2027-RPL-0001';
        });
    }

    public function test_meta_provider_marks_server_error_as_uncertain(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'error' => [
                    'message' => 'Temporary Meta error',
                ],
            ], 500),
        ]);

        $provider = app(MetaWhatsappProvider::class);

        $result = $provider->sendTemplate(
            '081234567890',
            'registration_success'
        );

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertTrue($result['ambiguous']);
        $this->assertSame('UNCERTAIN', $result['outbound_state']);
        $this->assertSame(
            'Meta WhatsApp API request failed (HTTP 500).',
            $result['error']
        );
        $this->assertSame(500, $result['status_code']);
    }

    public function test_meta_provider_marks_validation_error_as_permanent(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'error' => [
                    'message' => 'Invalid parameter',
                ],
            ], 400),
        ]);

        $provider = app(MetaWhatsappProvider::class);

        $result = $provider->sendTemplate(
            '081234567890',
            'registration_success'
        );

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertSame(400, $result['status_code']);
        $this->assertSame('PERMANENT_FAILURE', $result['outbound_state']);
        $this->assertFalse($result['ambiguous']);
    }

    public static function messageIdCases(): array
    {
        return [
            'valid string' => [['messages' => [['id' => 'wamid.valid']]], 'wamid.valid', false],
            'reserved fake id' => [['messages' => [['id' => 'fake-message-id']]], null, true],
            'missing id' => [['messages' => [[]]], null, true],
            'null id' => [['messages' => [['id' => null]]], null, true],
            'empty string' => [['messages' => [['id' => '']]], null, true],
            'whitespace only' => [['messages' => [['id' => '   ']]], null, true],
            'leading whitespace' => [['messages' => [['id' => ' wamid.valid']]], null, true],
            'trailing whitespace' => [['messages' => [['id' => 'wamid.valid ']]], null, true],
            'integer id' => [['messages' => [['id' => 12345]]], null, true],
            'array id' => [['messages' => [['id' => ['invalid']]]], null, true],
            '150 bytes' => [['messages' => [['id' => str_repeat('a', 150)]]], str_repeat('a', 150), false],
            '151 bytes' => [['messages' => [['id' => str_repeat('a', 151)]]], null, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('messageIdCases')]
    public function test_meta_provider_validates_successful_response_message_id(
        array $responseBody,
        ?string $expectedId,
        bool $expectedAmbiguous
    ): void {
        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => Http::response($responseBody, 200),
        ]);

        $provider = app(MetaWhatsappProvider::class);
        $result = $provider->sendTemplate('081234567890', 'registration_success');

        $this->assertTrue($result['success']);
        $this->assertSame($expectedId, $result['message_id']);
        $this->assertSame($expectedAmbiguous, $result['ambiguous']);
        $this->assertSame($expectedAmbiguous ? 'UNCERTAIN' : 'CONFIRMED', $result['outbound_state']);
        $this->assertFalse($result['retryable']);
        $this->assertSame(200, $result['status_code']);
        $this->assertSame($responseBody, $result['response']);
        Http::assertSentCount(1);
    }

    public static function httpClassificationCases(): array
    {
        $cases = [];
        $error = ['error' => ['code' => 130429, 'message' => 'Rate limit exceeded']];

        foreach ([400, 401, 403] as $status) {
            $cases['permanent HTTP ' . $status] = [$status, $error, 'PERMANENT_FAILURE'];
        }

        foreach ([404, 408, 422, 500, 501, 502, 503, 504, 599] as $status) {
            $cases['uncertain HTTP ' . $status] = [$status, $error, 'UNCERTAIN'];
        }

        foreach ([17, 32, 613] as $code) {
            $cases['unverified rate limit ' . $code] = [
                429,
                ['error' => ['code' => $code, 'message' => 'Rate limit exceeded']],
                'UNCERTAIN',
            ];
        }

        foreach (
[4, 80007, 130429, 131056]
 as $code) {
            $cases['recognized rate limit ' . $code] = [
                429,
                ['error' => ['code' => $code, 'message' => 'Rate limit exceeded']],
                'RETRYABLE_FAILURE',
            ];
        }

        return array_merge($cases, [
            '429 missing error' => [429, [], 'UNCERTAIN'],
            '429 unknown code' => [429, ['error' => ['code' => 999999, 'message' => 'Unknown error']], 'UNCERTAIN'],
            '429 string code' => [429, ['error' => ['code' => '130429', 'message' => 'Rate limit']], 'UNCERTAIN'],
            '429 missing message' => [429, ['error' => ['code' => 130429]], 'UNCERTAIN'],
            '429 blank message' => [429, ['error' => ['code' => 130429, 'message' => '   ']], 'UNCERTAIN'],
            '429 messages present' => [429, array_merge($error, ['messages' => [['id' => 'wamid.conflicting']]]), 'UNCERTAIN'],
            '429 malformed error' => [429, ['error' => 'Rate limit'], 'UNCERTAIN'],
            '429 non JSON' => [429, 'Rate limit exceeded', 'UNCERTAIN'],
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('httpClassificationCases')]
    public function test_meta_provider_classifies_http_failure(int $status, array|string $body, string $expectedState): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => Http::response($body, $status),
        ]);

        $result = app(MetaWhatsappProvider::class)->sendTemplate(
            '081234567890',
            'registration_success'
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['message_id']);
        $this->assertSame($status, $result['status_code']);
        $this->assertSame($expectedState, $result['outbound_state']);
        $this->assertSame($expectedState === 'RETRYABLE_FAILURE', $result['retryable']);
        $this->assertSame($expectedState === 'UNCERTAIN', $result['ambiguous']);
        $this->assertSame('Meta WhatsApp API request failed (HTTP ' . $status . ').', $result['error']);
        Http::assertSentCount(1);
    }

    public static function connectionExceptionCases(): array
    {
        return [
            'timeout' => ['cURL error 28: Operation timed out'],
            'connection refused' => ['cURL error 7: Connection refused'],
            'connection reset' => ['cURL error 56: Connection reset by peer'],
            'DNS failure' => ['cURL error 6: Could not resolve host'],
            'sensitive exception' => ['Connection failed: sensitive-test-token and private recipient data'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionExceptionCases')]
    public function test_meta_provider_classifies_connection_exception(string $exceptionMessage): void
    {
        Http::preventStrayRequests();
        $attempts = 0;

        Http::fake(function () use (&$attempts, $exceptionMessage) {
            $attempts++;
            throw new \Illuminate\Http\Client\ConnectionException($exceptionMessage);
        });

        $result = app(MetaWhatsappProvider::class)->sendTemplate(
            '081234567890',
            'registration_success'
        );

        $this->assertFalse($result['success']);
        $this->assertNull($result['message_id']);
        $this->assertNull($result['response']);
        $this->assertNull($result['status_code']);
        $this->assertFalse($result['retryable']);
        $this->assertTrue($result['ambiguous']);
        $this->assertSame('UNCERTAIN', $result['outbound_state']);
        $this->assertSame('Meta WhatsApp API connection outcome is uncertain.', $result['error']);
        $this->assertFalse(str_contains(json_encode($result, JSON_THROW_ON_ERROR), $exceptionMessage));
        $this->assertSame(1, $attempts);
    }
}
