<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Services;

use ItmoSoft\Payments\Contracts\WebhookSignatureVerifier;

/** Safepay webhook verifier: X-SFPY-SIGNATURE is HMAC-SHA512 over the raw JSON body. */
final class SafepayWebhookVerifier implements WebhookSignatureVerifier
{
    public function verify(string $payload, string $signature, string $secret): bool
    {
        if ($payload === '' || $signature === '' || $secret === '') {
            return false;
        }

        $provided = strtolower(trim($signature));
        if (str_starts_with($provided, 'sha512=')) {
            $provided = substr($provided, 7);
        }

        if (! preg_match('/^[a-f0-9]{128}$/', $provided)) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $payload, $secret), $provided);
    }
}
