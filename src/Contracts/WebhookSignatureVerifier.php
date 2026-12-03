<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Contracts;

interface WebhookSignatureVerifier
{
    /** Verify a signature against the exact, unmodified raw request body. */
    public function verify(string $payload, string $signature, string $secret): bool;
}
