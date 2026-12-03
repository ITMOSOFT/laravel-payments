<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Exceptions\GatewayRequestException;
use ItmoSoft\Payments\Services\GatewayHttpClient;
use ItmoSoft\Payments\Tests\TestCase;
use InvalidArgumentException;

class GatewayHttpClientTest extends TestCase
{
    public function test_sends_json_with_configured_auth_and_idempotency(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways.demo', [
            'enabled' => true,
            'base_url' => 'https://gateway.test/api',
            'token' => 'test-token',
            'timeout' => 12,
            'connect_timeout' => 4,
        ]);
        Http::fake(['gateway.test/*' => Http::response(['id' => 'remote_123'], 200)]);

        $result = app(GatewayHttpClient::class)->request('demo', 'POST', '/charges', ['amount' => 100], [], 'idem-123');

        $this->assertSame(['id' => 'remote_123'], $result);
        Http::assertSent(fn ($request) =>
            $request->url() === 'https://gateway.test/api/charges'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request->hasHeader('Idempotency-Key', 'idem-123')
            && $request['amount'] === 100
        );
    }

    public function test_maps_http_errors_without_exposing_response_body(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways.demo', [
            'enabled' => true,
            'base_url' => 'https://gateway.test',
        ]);
        Http::fake(['gateway.test/*' => Http::response(['message' => 'declined', 'secret' => 'do-not-leak'], 503)]);

        try {
            app(GatewayHttpClient::class)->request('demo', 'POST', '/charges');
            $this->fail('Expected gateway request exception.');
        } catch (GatewayRequestException $exception) {
            $this->assertSame(503, $exception->httpStatus);
            $this->assertTrue($exception->retryable);
            $this->assertStringNotContainsString('do-not-leak', $exception->getMessage());
        }
    }

    public function test_rejects_missing_base_url(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways.demo', ['enabled' => true]);
        $this->expectException(InvalidArgumentException::class);
        app(GatewayHttpClient::class)->request('demo', 'GET', '/health');
    }
}
