<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Services;

use ItmoSoft\Payments\Contracts\WebhookSignatureVerifier;

/** Verifies Stripe-Signature v1 signatures over the exact raw request body. */
final class StripeWebhookSignatureVerifier implements WebhookSignatureVerifier
{
    public function __construct(private readonly int $toleranceSeconds = 300) {}

    public function verify(string $payload, string $signature, string $secret): bool
    {
        if ($secret === '' || $signature === '') return false;
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signature) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) $timestamp = (int) $value;
            if ($key === 'v1' && preg_match('/^[a-f0-9]{64}$/i', $value)) $signatures[] = strtolower($value);
        }
        if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > max(0, $this->toleranceSeconds)) return false;
        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $candidate) if (hash_equals($expected, $candidate)) return true;
        return false;
    }
}
