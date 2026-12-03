<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Gateways\StripeGateway;
use ItmoSoft\Payments\Tests\TestCase;
use InvalidArgumentException;

final class StripeGatewayTest extends TestCase
{
    public function test_it_creates_a_manual_capture_payment_intent(): void
    {
        config(['itmosoft-payments.gateways.stripe.secret_key' => 'sk_test_example']);
        Http::fake(['https://api.stripe.com/v1/payment_intents' => Http::response(['id' => 'pi_123', 'status' => 'requires_capture'], 200)]);
        $result = app(StripeGateway::class)->authorize(['amount' => '12.34', 'currency' => 'USD', 'idempotency_key' => 'order-1']);
        self::assertTrue($result->successful);
        self::assertSame('authorized', $result->status);
        self::assertSame('pi_123', $result->gatewayReference);
        Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key', 'order-1') && $request['amount'] === 1234 && $request['capture_method'] === 'manual');
    }

    public function test_it_converts_zero_decimal_currency_without_float_math(): void
    {
        $gateway = new StripeGateway();
        self::assertSame(1500, $gateway->amountMinor(['amount' => '1500', 'currency' => 'JPY']));
    }


    public function test_it_captures_and_refunds_payment_intents(): void
    {
        config(['itmosoft-payments.gateways.stripe.secret_key' => 'sk_test_example']);
        Http::fake([
            'https://api.stripe.com/v1/payment_intents/pi_123/capture' => Http::response(['id' => 'pi_123', 'status' => 'succeeded'], 200),
            'https://api.stripe.com/v1/refunds' => Http::response(['id' => 're_123', 'status' => 'succeeded'], 200),
            'https://api.stripe.com/v1/payment_intents/pi_cancel/cancel' => Http::response(['id' => 'pi_cancel', 'status' => 'canceled'], 200),
        ]);
        $gateway = app(StripeGateway::class);
        $captured = $gateway->capture(['payment_intent_id' => 'pi_123']);
        $refunded = $gateway->refund(['payment_intent_id' => 'pi_123', 'amount_minor' => 500]);
        $cancelled = $gateway->cancel(['payment_intent_id' => 'pi_cancel']);
        self::assertSame('captured', $captured->status);
        self::assertSame('refunded', $refunded->status);
        self::assertSame('cancelled', $cancelled->status);
        self::assertSame('re_123', $refunded->gatewayReference);
    }

    public function test_it_rejects_float_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StripeGateway())->amountMinor(['amount' => 12.34, 'currency' => 'USD']);
    }
}
