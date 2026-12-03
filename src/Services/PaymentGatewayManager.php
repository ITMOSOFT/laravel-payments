<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Services;

use Closure;
use Illuminate\Contracts\Container\Container;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use InvalidArgumentException;
use LogicException;

/** Resolves configured payment gateway adapters without coupling the core to providers. */
final class PaymentGatewayManager implements PaymentGatewayResolver
{
    /** @var array<string, Closure(Container): PaymentGateway> */
    private array $customCreators = [];

    public function __construct(
        private readonly Container $container,
        private readonly mixed $config,
    ) {
    }

    /** Register a runtime driver factory. */
    public function extend(string $name, Closure $factory): self
    {
        $this->customCreators[$this->normalize($name)] = $factory;
        return $this;
    }

    public function driver(string $name): PaymentGateway
    {
        $name = $this->normalize($name);

        if (isset($this->customCreators[$name])) {
            $gateway = ($this->customCreators[$name])($this->container);
            return $this->assertGateway($gateway, $name);
        }

        $definition = $this->config->get("itmosoft-payments.gateways.{$name}");
        if (! is_array($definition)) {
            throw new InvalidArgumentException("Payment gateway [{$name}] is not configured.");
        }
        if (($definition['enabled'] ?? true) !== true) {
            throw new LogicException("Payment gateway [{$name}] is disabled.");
        }

        $class = $definition['driver'] ?? null;
        if (! is_string($class) || $class === '') {
            throw new InvalidArgumentException("Payment gateway [{$name}] must define a driver class.");
        }

        return $this->assertGateway($this->container->make($class), $name);
    }

    /** @return list<string> */
    public function availableDrivers(): array
    {
        $configured = $this->config->get('itmosoft-payments.gateways', []);
        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(
            array_keys($configured),
            fn (string $name): bool => ($configured[$name]['enabled'] ?? true) === true
        ));
    }

    private function assertGateway(mixed $gateway, string $name): PaymentGateway
    {
        if (! $gateway instanceof PaymentGateway) {
            throw new LogicException("Configured payment gateway [{$name}] must implement ".PaymentGateway::class.'.');
        }

        return $gateway;
    }

    private function normalize(string $name): string
    {
        $name = strtolower(trim($name));
        if ($name === '' || ! preg_match('/^[a-z0-9][a-z0-9._-]*$/', $name)) {
            throw new InvalidArgumentException('Payment gateway name is invalid.');
        }
        return $name;
    }
}
