<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Gateways;

use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Services\GatewayHttpClient;
use InvalidArgumentException;

/** Safepay tracker-based integration. Amounts are supplied in currency minor units. */
final class SafepayGateway implements PaymentGateway
{
    public function __construct(private readonly GatewayHttpClient $http)
    {
    }

    public function authorize(array $payload): GatewayResult
    {
        $apiKey = $this->requiredConfig('api_key');
        $amount = $payload['amount_minor'] ?? null;
        if (! is_int($amount) || $amount < 1) {
            throw new InvalidArgumentException('Safepay requires a positive integer amount_minor in currency minor units.');
        }

        $body = [
            'merchant_api_key' => $apiKey,
            'intent' => (string) ($payload['intent'] ?? config('itmosoft-payments.gateways.safepay.intent', 'CYBERSOURCE')),
            'mode' => (string) ($payload['mode'] ?? 'payment'),
            'currency' => strtoupper((string) ($payload['currency'] ?? config('itmosoft-payments.default_currency', 'PKR'))),
            'amount' => $amount,
            'entry_mode' => (string) ($payload['entry_mode'] ?? 'raw'),
        ];

        foreach (['user', 'metadata', 'authorization'] as $key) {
            if (array_key_exists($key, $payload)) {
                $body[$key] = $payload[$key];
            }
        }

        $response = $this->http->request(
            'safepay', 'POST', '/order/payments/v3/', $body,
            $this->telemetryHeaders($payload), $this->idempotencyKey($payload),
        );
        $tracker = $response['data']['tracker'] ?? $response['tracker'] ?? [];
        $token = is_array($tracker) ? ($tracker['token'] ?? null) : null;

        if (! is_string($token) || $token === '') {
            return new GatewayResult(false, 'failed', null, 'Safepay did not return a tracker token.', $response);
        }

        return new GatewayResult(true, 'pending', $token, 'Safepay tracker created; continue the tracker payment actions.', [
            'tracker' => $tracker,
            'capabilities' => $response['data']['capabilities'] ?? [],
            'raw' => $response,
        ]);
    }

    public function capture(array $payload): GatewayResult
    {
        $tracker = $this->requiredTracker($payload);
        $response = $this->http->request(
            'safepay', 'POST', '/order/payments/v3/'.$tracker, [],
            ['x-sfpy-api-key' => $this->requiredConfig('api_key')],
            $this->idempotencyKey($payload),
        );
        $state = (string) ($response['data']['tracker']['state'] ?? $response['tracker']['state'] ?? '');
        $captured = $state === 'TRACKER_ENDED';

        return new GatewayResult($captured, $captured ? 'captured' : 'pending', $tracker, $response['status']['message'] ?? null, $response);
    }

    public function cancel(array $payload): GatewayResult
    {
        $tracker = $this->requiredTracker($payload);
        $kind = (string) ($payload['void_kind'] ?? 'VOID_PAYMENT');
        if (! in_array($kind, ['VOID_CAPTURE', 'VOID_PAYMENT', 'VOID_REFUND'], true)) {
            throw new InvalidArgumentException('Safepay void_kind must be VOID_CAPTURE, VOID_PAYMENT, or VOID_REFUND.');
        }
        $body = ['kind' => $kind];
        if ($kind === 'VOID_REFUND') {
            $body['refund'] = (string) ($payload['refund_token'] ?? '');
            if ($body['refund'] === '') {
                throw new InvalidArgumentException('Safepay VOID_REFUND requires refund_token.');
            }
        }
        $response = $this->http->request(
            'safepay', 'POST', '/order/payments/v3/'.$tracker.'/void', $body,
            ['x-sfpy-api-key' => $this->requiredConfig('api_key')], $this->idempotencyKey($payload),
        );
        $state = (string) ($response['data']['tracker']['state'] ?? '');
        $cancelled = in_array($state, ['TRACKER_REVERSED', 'TRACKER_CANCELLED'], true);

        return new GatewayResult($cancelled, $cancelled ? 'cancelled' : 'pending', $tracker, $response['status']['message'] ?? null, $response);
    }

    public function refund(array $payload): GatewayResult
    {
        $tracker = $this->requiredTracker($payload);
        $amount = $payload['amount_minor'] ?? null;
        if (! is_int($amount) || $amount < 1) {
            throw new InvalidArgumentException('Safepay refund requires a positive integer amount_minor.');
        }
        $currency = strtoupper((string) ($payload['currency'] ?? config('itmosoft-payments.default_currency', 'PKR')));
        $response = $this->http->request(
            'safepay', 'POST', '/order/payments/v3/'.$tracker.'/refund',
            ['currency' => $currency, 'amount' => $amount],
            ['x-sfpy-api-key' => $this->requiredConfig('api_key')], $this->idempotencyKey($payload),
        );
        $state = (string) ($response['data']['tracker']['state'] ?? '');
        $refunded = in_array($state, ['TRACKER_REFUNDED', 'TRACKER_PARTIAL_REFUND'], true);

        return new GatewayResult($refunded, $state === 'TRACKER_REFUNDED' ? 'refunded' : ($refunded ? 'partially_refunded' : 'pending'), $tracker, $response['status']['message'] ?? null, $response);
    }

    /**
     * Execute one provider-defined Order API action for a tracker.
     * Pass the exact JSON body required by the Safepay action reference in action_payload.
     * This keeps provider-specific 3DS and payment-method action schemas out of the core contract.
     *
     * @return array<string, mixed>
     */
    public function processAction(array $payload): array
    {
        $tracker = $this->requiredTracker($payload);
        $actionPayload = $payload['action_payload'] ?? null;
        if (! is_array($actionPayload)) {
            throw new InvalidArgumentException('Safepay processAction requires the provider Order API action_payload array.');
        }

        return $this->http->request(
            'safepay', 'POST', '/order/payments/v3/'.$tracker, $actionPayload,
            ['x-sfpy-api-key' => $this->requiredConfig('api_key')], $this->idempotencyKey($payload),
        );
    }

    /** @return array<string, string> */
    private function telemetryHeaders(array $payload): array
    {
        $headers = [];
        foreach (['ip_address' => 'X-SFPY-IP-ADDRESS', 'user_agent' => 'X-SFPY-USER-AGENT'] as $key => $header) {
            if (isset($payload[$key]) && is_string($payload[$key]) && $payload[$key] !== '') {
                $headers[$header] = $payload[$key];
            }
        }
        return $headers;
    }

    private function requiredConfig(string $key): string
    {
        $value = config("itmosoft-payments.gateways.safepay.{$key}");
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Safepay configuration [{$key}] is required.");
        }
        return $value;
    }

    private function requiredTracker(array $payload): string
    {
        $tracker = $payload['tracker'] ?? $payload['gateway_reference'] ?? null;
        if (! is_string($tracker) || $tracker === '') {
            throw new InvalidArgumentException('Safepay requires tracker or gateway_reference.');
        }
        return $this->sanitizeTracker($tracker);
    }

    private function sanitizeTracker(string $tracker): string
    {
        if (! preg_match('/^track_[A-Za-z0-9-]+$/', $tracker)) {
            throw new InvalidArgumentException('Safepay tracker token is invalid.');
        }
        return $tracker;
    }

    private function idempotencyKey(array $payload): ?string
    {
        $key = $payload['idempotency_key'] ?? null;
        return is_string($key) && $key !== '' ? $key : null;
    }
}
