<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use ItmoSoft\Payments\Services\SafepayWebhookVerifier;
use PHPUnit\Framework\TestCase;

final class SafepayWebhookVerifierTest extends TestCase
{
    public function test_it_verifies_safepay_sha512_signature_over_exact_raw_body(): void
    {
        $body = '{"type":"payment.succeeded","data":{"tracker":"track_123"}}';
        $secret = 'webhook-secret';
        $signature = hash_hmac('sha512', $body, $secret);

        self::assertTrue((new SafepayWebhookVerifier())->verify($body, $signature, $secret));
    }

    public function test_it_accepts_sha512_prefix_and_rejects_invalid_signatures(): void
    {
        $body = '{"type":"payment.failed"}';
        $secret = 'webhook-secret';
        $signature = 'sha512='.hash_hmac('sha512', $body, $secret);
        $verifier = new SafepayWebhookVerifier();

        self::assertTrue($verifier->verify($body, $signature, $secret));
        self::assertFalse($verifier->verify($body, 'invalid', $secret));
        self::assertFalse($verifier->verify('', $signature, $secret));
        self::assertFalse($verifier->verify($body, $signature, ''));
    }
}
