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

    public function test_it_creates_an_off_session_setup_intent_with_idempotency(): void
    {
        config(['itmosoft-payments.gateways.stripe.secret_key' => 'sk_test_example']);
        Http::fake([
            'https://api.stripe.com/v1/setup_intents' => Http::response([
                'id' => 'seti_123', 'object' => 'setup_intent', 'status' => 'requires_payment_method',
                'customer' => 'cus_123', 'usage' => 'off_session', 'client_secret' => 'seti_123_secret_example',
            ], 200),
        ]);

        $result = app(StripeGateway::class)->createSetupIntent([
            'customer' => 'cus_123', 'usage' => 'off_session',
            'metadata' => ['subscription_id' => '45'], 'idempotency_key' => 'subscription-45-card-setup-1',
        ]);

        self::assertTrue($result->successful);
        self::assertSame('seti_123', $result->gatewayReference);
        self::assertSame('seti_123_secret_example', $result->data['client_secret']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/setup_intents'
            && $request->hasHeader('Idempotency-Key', 'subscription-45-card-setup-1')
            && $request['customer'] === 'cus_123'
            && $request['usage'] === 'off_session'
            && $request['payment_method_types'][0] === 'card'
            && $request['metadata']['subscription_id'] === '45');
    }

    public function test_it_lists_customer_payment_methods_using_get_query_parameters(): void
    {
        config(['itmosoft-payments.gateways.stripe.secret_key' => 'sk_test_example']);
        Http::fake(['https://api.stripe.com/v1/payment_methods*' => Http::response([
            'object' => 'list', 'data' => [['id' => 'pm_123', 'customer' => 'cus_123', 'type' => 'card']], 'has_more' => false,
        ], 200)]);

        $result = app(StripeGateway::class)->listPaymentMethods(['customer' => 'cus_123', 'type' => 'card']);

        self::assertSame('listed', $result->status);
        self::assertSame('pm_123', $result->data['data'][0]['id']);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), 'customer=cus_123')
            && str_contains($request->url(), 'type=card'));
    }

    public function test_it_retrieves_and_detaches_a_payment_method(): void
    {
        config(['itmosoft-payments.gateways.stripe.secret_key' => 'sk_test_example']);
        Http::fake([
            'https://api.stripe.com/v1/payment_methods/pm_123' => Http::response(['id' => 'pm_123', 'customer' => 'cus_123', 'type' => 'card'], 200),
            'https://api.stripe.com/v1/payment_methods/pm_123/detach' => Http::response(['id' => 'pm_123', 'customer' => null, 'type' => 'card'], 200),
        ]);
        $gateway = app(StripeGateway::class);
        $retrieved = $gateway->retrievePaymentMethod(['payment_method_id' => 'pm_123']);
        $detached = $gateway->detachPaymentMethod(['payment_method_id' => 'pm_123']);
        self::assertSame('pm_123', $retrieved->gatewayReference);
        self::assertNull($detached->data['customer']);
    }

    public function test_it_rejects_invalid_setup_intent_customer_and_usage(): void
    {
        $gateway = new StripeGateway();
        try {
            $gateway->createSetupIntent(['customer' => 'not-a-customer']);
            self::fail('Expected invalid customer ID to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('customer ID', $exception->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $gateway->createSetupIntent(['customer' => 'cus_123', 'usage' => 'future']);
    }

    public function test_it_rejects_float_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StripeGateway())->amountMinor(['amount' => 12.34, 'currency' => 'USD']);
    }
}
