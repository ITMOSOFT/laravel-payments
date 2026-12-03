<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Services;

use ItmoSoft\Payments\Contracts\WebhookSignatureVerifier;

/** Generic raw-body HMAC-SHA256 verifier; provider-specific signature formats need their own adapter. */
final class HmacSha256WebhookVerifier implements WebhookSignatureVerifier
{
    public function verify(string $payload, string $signature, string $secret): bool
    {
        if ($payload === '' || $signature === '' || $secret === '') {
            return false;
        }

        $provided = trim($signature);
        if (str_starts_with($provided, 'sha256=')) {
            $provided = substr($provided, 7);
        }
        if (! preg_match('/^[a-f0-9]{64}$/i', $provided)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $payload, $secret), strtolower($provided));
    }
}
