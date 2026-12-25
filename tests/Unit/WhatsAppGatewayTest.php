<?php

namespace Tests\Unit;

use App\Services\WhatsAppGateway;
use App\Services\WhatsAppMessageBuilder;
use App\Services\WhatsAppNotificationService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class WhatsAppGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp_gateway.url', 'https://waghub.mekayastudio.com');
        config()->set('services.whatsapp_gateway.token', 'wag-secret');
    }

    public function test_it_sends_whatsapp_message_via_waghub(): void
    {
        $history = [];
        $gateway = new WhatsAppGateway($this->clientWithResponses([
            new Response(201, [], '{"id":"msg-1"}'),
        ], $history));

        $this->assertTrue($gateway->send('+62 812-3456-7890', 'Halo'));
        $this->assertCount(1, $history);

        $request = $history[0]['request'];

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://waghub.mekayastudio.com/api/v1/messages', (string) $request->getUri());
        $this->assertSame('Bearer wag-secret', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertStringStartsWith('sam-', $request->getHeaderLine('Idempotency-Key'));
        $this->assertSame([
            'recipient' => ['type' => 'phone', 'value' => '6281234567890'],
            'message' => ['type' => 'text', 'text' => 'Halo'],
            'purpose' => 'notification',
            'mode' => 'sync',
            'route_key' => 'default',
            'client_reference' => 'sam',
        ], json_decode((string) $request->getBody(), true));
    }

    public function test_each_message_has_its_own_idempotency_key_and_the_configured_timeouts(): void
    {
        config()->set('services.whatsapp_gateway.timeout', 7);
        config()->set('services.whatsapp_gateway.connect_timeout', 3);

        $history = [];
        $gateway = new WhatsAppGateway($this->clientWithResponses([new Response(201), new Response(201)], $history));

        $gateway->send('081234567890', 'Halo');
        $gateway->send('081234567890', 'Halo');

        $this->assertNotSame(
            $history[0]['request']->getHeaderLine('Idempotency-Key'),
            $history[1]['request']->getHeaderLine('Idempotency-Key'),
        );
        $this->assertSame(7.0, $history[0]['options']['timeout']);
        $this->assertSame(3.0, $history[0]['options']['connect_timeout']);
    }

    public function test_a_connection_failure_is_reported_as_not_sent(): void
    {
        $history = [];
        $gateway = new WhatsAppGateway($this->clientWithResponses([
            new ConnectException('Connection refused', new Request('POST', 'https://waghub.mekayastudio.com/api/v1/messages')),
        ], $history));

        $this->assertFalse($gateway->send('081234567890', 'Halo'));
    }

    public function test_an_otp_is_sent_with_the_otp_purpose_and_its_expiry(): void
    {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $this->app['env'] = 'production';

        $history = [];
        $notifications = new WhatsAppNotificationService(
            new WhatsAppGateway($this->clientWithResponses([new Response(201)], $history)),
            new WhatsAppMessageBuilder,
        );

        $notifications->sendOtp('6281234567890', '123456', now()->addSeconds(60));

        $payload = json_decode((string) $history[0]['request']->getBody(), true);

        $this->assertSame('otp', $payload['purpose']);
        $this->assertSame(now()->addSeconds(60)->toIso8601String(), $payload['expires_at']);
        $this->assertStringContainsString('123456', $payload['message']['text']);
    }

    public function test_an_otp_that_waghub_refuses_is_reported_as_not_sent(): void
    {
        $this->app['env'] = 'production';

        $history = [];
        $notifications = new WhatsAppNotificationService(
            new WhatsAppGateway($this->clientWithResponses([new Response(422, [], '{"message":"purpose not allowed"}')], $history)),
            new WhatsAppMessageBuilder,
        );

        $this->expectException(RuntimeException::class);

        $notifications->sendOtp('6281234567890', '123456', now()->addSeconds(60));
    }

    public function test_it_does_not_call_waghub_without_a_token(): void
    {
        config()->set('services.whatsapp_gateway.token', '');

        $history = [];
        $gateway = new WhatsAppGateway($this->clientWithResponses([new Response(201)], $history));

        $this->assertFalse($gateway->send('081234567890', 'Halo'));
        $this->assertCount(0, $history);
    }

    #[DataProvider('tokens')]
    public function test_the_token_is_sent_as_one_bearer_value(string $token, string $header): void
    {
        config()->set('services.whatsapp_gateway.token', $token);

        $history = [];
        $gateway = new WhatsAppGateway($this->clientWithResponses([new Response(201)], $history));

        $this->assertTrue($gateway->send('081234567890', 'Halo'));
        $this->assertSame($header, $history[0]['request']->getHeaderLine('Authorization'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tokens(): array
    {
        return [
            'plain token' => ['eyJhbGciOi', 'Bearer eyJhbGciOi'],
            'token saved with its Bearer prefix' => ['Bearer eyJhbGciOi', 'Bearer eyJhbGciOi'],
        ];
    }

    #[DataProvider('gatewayUrls')]
    public function test_the_messages_endpoint_is_built_from_wag_url(string $wagUrl): void
    {
        config()->set('services.whatsapp_gateway.url', $wagUrl);

        $history = [];
        $gateway = new WhatsAppGateway($this->clientWithResponses([new Response(201)], $history));

        $gateway->send('081234567890', 'Halo');

        $this->assertSame('https://waghub.mekayastudio.com/api/v1/messages', (string) $history[0]['request']->getUri());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function gatewayUrls(): array
    {
        return [
            'base url' => ['https://waghub.mekayastudio.com'],
            'base url with slash' => ['https://waghub.mekayastudio.com/'],
            'full endpoint' => ['https://waghub.mekayastudio.com/api/v1/messages'],
        ];
    }

    public function test_it_normalizes_local_indonesian_phone_numbers(): void
    {
        $gateway = new WhatsAppGateway;

        $this->assertSame('6281234567890', $gateway->normalizeTarget('0812-3456-7890'));
        $this->assertSame('6281234567890', $gateway->normalizeTarget('81234567890'));
        $this->assertNull($gateway->normalizeTarget('0812'));
    }

    private function clientWithResponses(array $responses, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new Client([
            'handler' => $stack,
        ]);
    }
}
