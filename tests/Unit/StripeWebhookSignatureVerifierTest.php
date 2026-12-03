<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;

final class StripeWebhookSignatureVerifierTest extends TestCase
{
    public function test_it_verifies_current_timestamped_v1_signature(): void
    {
        $payload = '{"id":"evt_123"}'; $secret = 'whsec_test'; $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        self::assertTrue((new StripeWebhookSignatureVerifier())->verify($payload, "t={$timestamp},v1={$signature}", $secret));
    }

    public function test_it_rejects_invalid_or_stale_signatures(): void
    {
        $payload = '{}'; $secret = 'whsec_test'; $timestamp = time() - 1000;
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        self::assertFalse((new StripeWebhookSignatureVerifier())->verify($payload, "t={$timestamp},v1={$signature}", $secret));
        self::assertFalse((new StripeWebhookSignatureVerifier())->verify($payload, 't='.time().',v1=invalid', $secret));
    }
}
