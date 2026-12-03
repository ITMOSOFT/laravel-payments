<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Gateways\PremierPayFastGateway;
use ItmoSoft\Payments\Services\PayFastSignature;
use ItmoSoft\Payments\Tests\TestCase;

final class PremierPayFastGatewayTest extends TestCase
{
    public function test_authorize_starts_tokenized_flow_and_returns_pending_for_otp(): void
    {
        config()->set('itmosoft-payments.gateways.premier_payfast.base_url', 'https://payfast.test');
        config()->set('itmosoft-payments.gateways.premier_payfast.merchant_id', 'merchant');
        config()->set('itmosoft-payments.gateways.premier_payfast.secured_key', 'secured-key');
        config()->set('itmosoft-payments.gateways.premier_payfast.timeout', 20);
        config()->set('itmosoft-payments.gateways.premier_payfast.connect_timeout', 5);

        Http::fakeSequence()
            ->push(['token' => 'access-token', 'expiry' => 300])
            ->push(['status_code' => '804', 'transaction_id' => 'txn_123', 'otp_required' => true]);

        $result = (new PremierPayFastGateway(new PayFastSignature()))->authorize([
            'customer_ip' => '203.0.113.10',
            'merchant_user_id' => 'customer-1',
            'user_mobile_number' => '03001234567',
            'basket_id' => 'ORDER-1',
            'amount' => '100.00',
            'account_type' => 'CARD',
            'card_number' => '4111111111111111',
            'expiry_month' => '12',
            'expiry_year' => '30',
            'cvv' => '123',
        ]);

        self::assertTrue($result->successful);
        self::assertSame('pending', $result->status);
        self::assertSame('txn_123', $result->gatewayReference);
        Http::assertSentCount(2);
    }
}
