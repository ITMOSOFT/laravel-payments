<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Services\PaymentGatewayManager;
use ItmoSoft\Payments\Tests\TestCase;
use LogicException;
use InvalidArgumentException;

class PaymentGatewayManagerTest extends TestCase
{
    public function test_resolves_a_configured_gateway(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways.demo', [
            'enabled' => true,
            'driver' => TestPaymentGateway::class,
        ]);

        $gateway = app(PaymentGatewayManager::class)->driver('demo');
        $this->assertInstanceOf(TestPaymentGateway::class, $gateway);
    }

    public function test_rejects_unknown_gateway(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(PaymentGatewayManager::class)->driver('missing');
    }

    public function test_rejects_disabled_gateway(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways.disabled', [
            'enabled' => false,
            'driver' => TestPaymentGateway::class,
        ]);
        $this->expectException(LogicException::class);
        app(PaymentGatewayManager::class)->driver('disabled');
    }

    public function test_rejects_driver_that_does_not_implement_contract(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways.invalid', [
            'enabled' => true,
            'driver' => \stdClass::class,
        ]);
        $this->expectException(LogicException::class);
        app(PaymentGatewayManager::class)->driver('invalid');
    }

    public function test_supports_runtime_factory_registration(): void
    {
        $manager = app(PaymentGatewayManager::class);
        $manager->extend('runtime', fn () => new TestPaymentGateway());
        $this->assertInstanceOf(TestPaymentGateway::class, $manager->driver('runtime'));
    }

    public function test_lists_only_enabled_configured_drivers(): void
    {
        $this->app['config']->set('itmosoft-payments.gateways', [
            'one' => ['enabled' => true, 'driver' => TestPaymentGateway::class],
            'two' => ['enabled' => false, 'driver' => TestPaymentGateway::class],
        ]);
        $this->assertSame(['one'], app(PaymentGatewayManager::class)->availableDrivers());
    }
}

class TestPaymentGateway implements PaymentGateway
{
    public function authorize(array $payload): GatewayResult { return new GatewayResult(true, 'authorized'); }
    public function capture(array $payload): GatewayResult { return new GatewayResult(true, 'captured'); }
    public function cancel(array $payload): GatewayResult { return new GatewayResult(true, 'cancelled'); }
    public function refund(array $payload): GatewayResult { return new GatewayResult(true, 'refunded'); }
}
