<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use ItmoSoft\Payments\Services\HmacSha256WebhookVerifier;
use ItmoSoft\Payments\Tests\TestCase;

class HmacSha256WebhookVerifierTest extends TestCase
{
    public function test_accepts_valid_raw_body_signature(): void
    {
        $body = '{"id":"evt_123"}';
        $secret = 'local-test-secret';
        $signature = hash_hmac('sha256', $body, $secret);
        $this->assertTrue((new HmacSha256WebhookVerifier())->verify($body, $signature, $secret));
    }

    public function test_accepts_sha256_prefixed_signature(): void
    {
        $body = 'payload';
        $secret = 'secret';
        $signature = 'sha256='.hash_hmac('sha256', $body, $secret);
        $this->assertTrue((new HmacSha256WebhookVerifier())->verify($body, $signature, $secret));
    }

    public function test_rejects_invalid_signature_and_empty_inputs(): void
    {
        $verifier = new HmacSha256WebhookVerifier();
        $this->assertFalse($verifier->verify('payload', str_repeat('0', 64), 'secret'));
        $this->assertFalse($verifier->verify('', str_repeat('0', 64), 'secret'));
        $this->assertFalse($verifier->verify('payload', '', 'secret'));
        $this->assertFalse($verifier->verify('payload', str_repeat('0', 64), ''));
    }
}
