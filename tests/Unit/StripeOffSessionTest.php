<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Gateways\StripeGateway;
use ItmoSoft\Payments\Tests\TestCase;
use InvalidArgumentException;

final class StripeOffSessionTest extends TestCase
{
    public function test_it_confirms_an_off_session_intent_with_automatic_capture_and_idempotency(): void
    {
        config(['itmosoft-payments.gateways.stripe.secret_key' => 'sk_test_example']);
        Http::fake(['https://api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_recurring_123', 'status' => 'succeeded', 'amount' => 1299, 'currency' => 'usd',
        ], 200)]);

        $result = app(StripeGateway::class)->authorize([
            'amount_minor' => 1299,
            'currency' => 'USD',
            'customer' => 'cus_123',
            'payment_method' => 'pm_123',
            'confirm' => true,
            'off_session' => true,
            'capture_method' => 'automatic',
            'idempotency_key' => 'subscription-attempt-123',
        ]);

        self::assertTrue($result->successful);
        self::assertSame('captured', $result->status);
        Http::assertSent(fn ($request) =>
            in_array($request['off_session'], ['1', 'true', true], true)
            && $request['capture_method'] === 'automatic'
            && in_array($request['confirm'], ['1', 'true', true], true)
            && $request['customer'] === 'cus_123'
            && $request['payment_method'] === 'pm_123'
            && $request->hasHeader('Idempotency-Key', 'subscription-attempt-123')
        );
    }

    public function test_it_rejects_manual_capture_for_off_session_collection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StripeGateway())->authorize([
            'amount_minor' => 1299,
            'currency' => 'USD',
            'off_session' => true,
            'capture_method' => 'manual',
        ]);
    }
}
