<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Exceptions;

use RuntimeException;

class GatewayException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $gateway,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }
}
