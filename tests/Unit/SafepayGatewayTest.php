<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Gateways\SafepayGateway;
use ItmoSoft\Payments\Services\GatewayHttpClient;
use ItmoSoft\Payments\Tests\TestCase;
use InvalidArgumentException;

final class SafepayGatewayTest extends TestCase
{
    public function test_authorize_creates_tracker_using_minor_units(): void
    {
        config()->set('itmosoft-payments.gateways.safepay.enabled', true);
        config()->set('itmosoft-payments.gateways.safepay.base_url', 'https://sandbox.api.getsafepay.com');
        config()->set('itmosoft-payments.gateways.safepay.api_key', 'sec_test');
        config()->set('itmosoft-payments.gateways.safepay.intent', 'CYBERSOURCE');
        Http::fake(['*' => Http::response(['data' => ['tracker' => ['token' => 'track_123', 'state' => 'TRACKER_STARTED']]], 201)]);

        $result = (new SafepayGateway(new GatewayHttpClient()))->authorize([
            'amount_minor' => 12345,
            'currency' => 'PKR',
            'metadata' => ['order_id' => 'ORDER-1'],
        ]);

        self::assertInstanceOf(GatewayResult::class, $result);
        self::assertTrue($result->successful);
        self::assertSame('pending', $result->status);
        self::assertSame('track_123', $result->gatewayReference);
        Http::assertSentCount(1);
    }

    public function test_authorize_rejects_float_or_missing_minor_amount(): void
    {
        config()->set('itmosoft-payments.gateways.safepay.api_key', 'sec_test');
        $gateway = new SafepayGateway(new GatewayHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $gateway->authorize(['amount_minor' => 10.50]);
    }
}
