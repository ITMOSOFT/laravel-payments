<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Exceptions\GatewayConnectionException;
use ItmoSoft\Payments\Exceptions\GatewayRequestException;
use InvalidArgumentException;

/** Small provider-neutral HTTP transport. Provider adapters own endpoint and payload semantics. */
final class GatewayHttpClient
{
    /** @return array<string, mixed> */
    public function request(
        string $gateway,
        string $method,
        string $path,
        array $payload = [],
        array $headers = [],
        ?string $idempotencyKey = null,
    ): array {
        $gateway = strtolower(trim($gateway));
        $config = config("itmosoft-payments.gateways.{$gateway}");

        if (! is_array($config) || ($config['enabled'] ?? true) !== true) {
            throw new InvalidArgumentException("Payment gateway [{$gateway}] is not configured or is disabled.");
        }

        $baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        if ($baseUrl === '') {
            throw new InvalidArgumentException("Payment gateway [{$gateway}] must define a base_url.");
        }

        $defaultHeaders = is_array($config['headers'] ?? null) ? $config['headers'] : [];
        $request = Http::baseUrl($baseUrl)
            ->acceptJson()
            ->timeout(max(1, (int) ($config['timeout'] ?? 30)))
            ->connectTimeout(max(1, (int) ($config['connect_timeout'] ?? 10)))
            ->withHeaders(array_replace($defaultHeaders, $headers));

        $token = $config['token'] ?? null;
        if (is_string($token) && $token !== '') {
            $request = $request->withToken($token, (string) ($config['token_type'] ?? 'Bearer'));
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headerName = (string) ($config['idempotency_header'] ?? 'Idempotency-Key');
            $request = $request->withHeaders([$headerName => $idempotencyKey]);
        }

        try {
            $response = $request->send(strtoupper($method), ltrim($path, '/'), [
                'json' => $payload === [] ? (object) [] : $payload,
            ]);
        } catch (ConnectionException $exception) {
            throw new GatewayConnectionException(
                "Connection to payment gateway [{$gateway}] failed.",
                $gateway,
                null,
                true,
            );
        }

        if (! $response->successful()) {
            $status = $response->status();
            $retryable = $status === 408 || $status === 425 || $status === 429 || $status >= 500;
            $message = 'Payment gateway request failed.';
            $body = $response->json();
            if (is_array($body) && isset($body['message']) && is_string($body['message'])) {
                $message = mb_substr($body['message'], 0, 300);
            }

            throw new GatewayRequestException($message, $gateway, $status, $retryable);
        }

        $data = $response->json();
        return is_array($data) ? $data : [];
    }
}
