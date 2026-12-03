<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Contracts;

interface PaymentGatewayResolver
{
    public function driver(string $name): PaymentGateway;
}
