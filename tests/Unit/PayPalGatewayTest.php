<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Gateways\PayPalGateway;
use ItmoSoft\Payments\Tests\TestCase;

final class PayPalGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['itmosoft-payments.gateways.paypal.client_id' => 'client', 'itmosoft-payments.gateways.paypal.client_secret' => 'secret', 'itmosoft-payments.gateways.paypal.base_url' => 'https://api-m.sandbox.paypal.com']);
    }

    public function test_it_creates_an_authorize_order_and_returns_approval_url(): void
    {
        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'access-token', 'expires_in' => 3600], 200),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response(['id' => 'ORDER-123', 'status' => 'CREATED', 'links' => [['rel' => 'approve', 'href' => 'https://paypal.test/approve']]], 201),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER-123/authorize' => Http::response(['id' => 'ORDER-123', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['authorizations' => [['id' => 'AUTH-123', 'status' => 'CREATED']]]]]], 201),
        ]);
        $result = app(PayPalGateway::class)->authorize(['amount' => '19.95', 'currency' => 'USD', 'idempotency_key' => 'checkout-1']);
        self::assertTrue($result->successful);
        self::assertSame('pending', $result->status);
        self::assertSame('ORDER-123', $result->gatewayReference);
        self::assertSame('https://paypal.test/approve', $result->data['approval_url']);
        $authorization = app(PayPalGateway::class)->authorize(['order_id' => 'ORDER-123']);
        self::assertSame('AUTH-123', $authorization->gatewayReference);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v2/checkout/orders') && $request->hasHeader('PayPal-Request-Id', 'checkout-1') && data_get($request->data(), 'purchase_units.0.amount.value') === '19.95');
    }


    public function test_it_captures_voids_and_refunds_provider_resources(): void
    {
        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'access-token'], 200),
            'https://api-m.sandbox.paypal.com/v2/payments/authorizations/AUTH-1/capture' => Http::response(['id' => 'CAPTURE-1', 'status' => 'COMPLETED'], 201),
            'https://api-m.sandbox.paypal.com/v2/payments/authorizations/AUTH-2/void' => Http::response(['id' => 'AUTH-2', 'status' => 'VOIDED'], 200),
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAPTURE-1/refund' => Http::response(['id' => 'REFUND-1', 'status' => 'COMPLETED'], 201),
        ]);
        $gateway = app(PayPalGateway::class);
        $capture = $gateway->capture(['authorization_id' => 'AUTH-1']);
        $void = $gateway->cancel(['authorization_id' => 'AUTH-2']);
        $refund = $gateway->refund(['capture_id' => 'CAPTURE-1', 'amount' => '5.00', 'currency' => 'USD']);
        self::assertSame('captured', $capture->status);
        self::assertSame('cancelled', $void->status);
        self::assertSame('refunded', $refund->status);
        self::assertSame('REFUND-1', $refund->gatewayReference);
    }

    public function test_it_verifies_webhooks_using_paypal_verify_endpoint(): void
    {
        config(['itmosoft-payments.gateways.paypal.webhook_id' => 'WH-123']);
        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'access-token'], 200),
            'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
        ]);
        $valid = app(PayPalGateway::class)->verifyWebhookSignature([
            'PAYPAL-AUTH-ALGO' => 'SHA256withRSA', 'PAYPAL-CERT-URL' => 'https://api.paypal.com/cert',
            'PAYPAL-TRANSMISSION-ID' => 'transmission', 'PAYPAL-TRANSMISSION-SIG' => 'signature', 'PAYPAL-TRANSMISSION-TIME' => '2026-12-03T08:00:00Z',
        ], ['id' => 'WH-EVENT-1']);
        self::assertTrue($valid);
    }
}
