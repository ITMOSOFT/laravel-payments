<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Exceptions\GatewayConnectionException;
use ItmoSoft\Payments\Exceptions\GatewayRequestException;
use InvalidArgumentException;

/** PayPal REST Orders v2 / Payments v2 adapter. */
final class PayPalGateway implements PaymentGateway
{
    public function authorize(array $payload): GatewayResult
    {
        $orderId = $payload['order_id'] ?? null;
        if (is_string($orderId) && $orderId !== '') {
            $response = $this->api('POST', '/v2/checkout/orders/'.$this->safeId($orderId).'/authorize', [], $payload);
            $authorization = $response['purchase_units'][0]['payments']['authorizations'][0] ?? [];
            $authorizationId = $authorization['id'] ?? null;
            $authorized = ($response['status'] ?? '') === 'COMPLETED' && is_string($authorizationId) && $authorizationId !== '';
            return new GatewayResult($authorized, $authorized ? 'authorized' : 'pending', $authorizationId ?? $orderId, $authorized ? null : 'PayPal order is not yet authorized; inspect the provider response before capture.', $response);
        }

        $purchaseUnits = $payload['purchase_units'] ?? [[
            'reference_id' => (string) ($payload['reference'] ?? 'default'),
            'amount' => ['currency_code' => strtoupper($this->string($payload, 'currency', (string) config('itmosoft-payments.default_currency', 'USD'))), 'value' => $this->decimalAmount($payload)],
        ]];
        if (! is_array($purchaseUnits) || $purchaseUnits === []) throw new InvalidArgumentException('PayPal authorize requires non-empty purchase_units or amount/currency.');
        $body = ['intent' => 'AUTHORIZE', 'purchase_units' => $purchaseUnits];
        if (isset($payload['application_context']) && is_array($payload['application_context'])) $body['application_context'] = $payload['application_context'];
        $response = $this->api('POST', '/v2/checkout/orders', $body, $payload);
        $approval = null;
        foreach (($response['links'] ?? []) as $link) if (($link['rel'] ?? '') === 'approve') { $approval = $link['href'] ?? null; break; }
        return new GatewayResult(isset($response['id']), 'pending', $response['id'] ?? null, null, ['order' => $response, 'approval_url' => $approval]);
    }

    public function capture(array $payload): GatewayResult
    {
        if (isset($payload['authorization_id'])) {
            $id = $this->safeId((string) $payload['authorization_id']);
            $body = [];
            if (isset($payload['amount'])) $body['amount'] = ['value' => $this->decimalAmount($payload), 'currency_code' => strtoupper($this->string($payload, 'currency', (string) config('itmosoft-payments.default_currency', 'USD')))];
            $response = $this->api('POST', '/v2/payments/authorizations/'.$id.'/capture', $body, $payload);
        } else {
            $id = $this->safeId((string) ($payload['order_id'] ?? $payload['gateway_reference'] ?? ''));
            $response = $this->api('POST', '/v2/checkout/orders/'.$id.'/capture', [], $payload);
        }
        $capture = $response['purchase_units'][0]['payments']['captures'][0] ?? $response;
        $status = strtolower((string) ($capture['status'] ?? $response['status'] ?? 'pending'));
        return new GatewayResult(in_array($status, ['completed', 'pending'], true), $status === 'completed' ? 'captured' : $status, $capture['id'] ?? $response['id'] ?? null, null, $response);
    }

    public function cancel(array $payload): GatewayResult
    {
        $id = $this->safeId((string) ($payload['authorization_id'] ?? ''));
        $response = $this->api('POST', '/v2/payments/authorizations/'.$id.'/void', [], $payload);
        $status = strtolower((string) ($response['status'] ?? 'voided'));
        return new GatewayResult(in_array($status, ['voided', 'completed'], true), 'cancelled', $response['id'] ?? $id, null, $response);
    }

    public function refund(array $payload): GatewayResult
    {
        $captureId = $this->safeId((string) ($payload['capture_id'] ?? ''));
        $body = [];
        if (isset($payload['amount'])) $body['amount'] = ['value' => $this->decimalAmount($payload), 'currency_code' => strtoupper($this->string($payload, 'currency', (string) config('itmosoft-payments.default_currency', 'USD')))];
        if (isset($payload['invoice_id'])) $body['invoice_id'] = (string) $payload['invoice_id'];
        $response = $this->api('POST', '/v2/payments/captures/'.$captureId.'/refund', $body, $payload);
        $status = strtolower((string) ($response['status'] ?? 'pending'));
        return new GatewayResult(in_array($status, ['completed', 'pending'], true), $status === 'completed' ? 'refunded' : $status, $response['id'] ?? null, null, $response);
    }

    /** Ask PayPal to verify a webhook event using the registered webhook ID and transmission headers. */
    public function verifyWebhookSignature(array $headers, array $event): bool
    {
        $webhookId = config('itmosoft-payments.gateways.paypal.webhook_id');
        if (! is_string($webhookId) || $webhookId === '') throw new InvalidArgumentException('PayPal webhook_id configuration is required.');
        $normalized = [];
        foreach ($headers as $key => $value) $normalized[strtolower(str_replace('_', '-', (string) $key))] = is_array($value) ? (string) reset($value) : (string) $value;
        $required = ['paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time'];
        foreach ($required as $key) if (empty($normalized[$key])) return false;
        $body = [
            'auth_algo' => $normalized['paypal-auth-algo'], 'cert_url' => $normalized['paypal-cert-url'],
            'transmission_id' => $normalized['paypal-transmission-id'], 'transmission_sig' => $normalized['paypal-transmission-sig'],
            'transmission_time' => $normalized['paypal-transmission-time'], 'webhook_id' => $webhookId, 'webhook_event' => $event,
        ];
        $response = $this->api('POST', '/v1/notifications/verify-webhook-signature', $body, []);
        return strtoupper((string) ($response['verification_status'] ?? '')) === 'SUCCESS';
    }

    private function accessToken(): string
    {
        $client = config('itmosoft-payments.gateways.paypal.client_id');
        $secret = config('itmosoft-payments.gateways.paypal.client_secret');
        if (! is_string($client) || $client === '' || ! is_string($secret) || $secret === '') throw new InvalidArgumentException('PayPal client_id and client_secret configuration are required.');
        $key = 'itmosoft-paypal-token:'.hash('sha256', $client.'|'.$this->baseUrl());
        return Cache::remember($key, now()->addMinutes(5), function () use ($client, $secret): string {
            try {
                $response = Http::baseUrl($this->baseUrl())->withBasicAuth($client, $secret)->asForm()->acceptJson()
                    ->timeout($this->timeout())->connectTimeout($this->connectTimeout())->post('/v1/oauth2/token', ['grant_type' => 'client_credentials']);
            } catch (ConnectionException) { throw new GatewayConnectionException('Connection to PayPal OAuth failed.', 'paypal', null, true); }
            if (! $response->successful()) throw new GatewayRequestException('PayPal OAuth token request failed.', 'paypal', $response->status(), $response->serverError() || $response->status() === 429);
            $json = $response->json();
            $token = is_array($json) ? ($json['access_token'] ?? null) : null;
            if (! is_string($token) || $token === '') throw new InvalidArgumentException('PayPal did not return an OAuth access token.');
            return $token;
        });
    }

    /** @return array<string, mixed> */
    private function api(string $method, string $path, array $body, array $context): array
    {
        $request = Http::baseUrl($this->baseUrl())->withToken($this->accessToken())->acceptJson()->asJson()
            ->timeout($this->timeout())->connectTimeout($this->connectTimeout());
        $key = $context['idempotency_key'] ?? null;
        if (is_string($key) && $key !== '') $request = $request->withHeaders(['PayPal-Request-Id' => $key]);
        try { $response = $request->send(strtoupper($method), $path, ['json' => $body]); }
        catch (ConnectionException) { throw new GatewayConnectionException('Connection to PayPal failed.', 'paypal', null, true); }
        if (! $response->successful()) {
            $status = $response->status(); $json = $response->json();
            $message = is_array($json) ? (string) ($json['message'] ?? $json['name'] ?? 'PayPal request failed.') : 'PayPal request failed.';
            throw new GatewayRequestException($message, 'paypal', $status, $status === 408 || $status === 429 || $status >= 500);
        }
        $json = $response->json(); return is_array($json) ? $json : [];
    }

    private function baseUrl(): string { return rtrim((string) config('itmosoft-payments.gateways.paypal.base_url', 'https://api-m.sandbox.paypal.com'), '/'); }
    private function timeout(): int { return max(1, (int) config('itmosoft-payments.gateways.paypal.timeout', 30)); }
    private function connectTimeout(): int { return max(1, (int) config('itmosoft-payments.gateways.paypal.connect_timeout', 10)); }
    private function safeId(string $id): string { if (! preg_match('/^[A-Za-z0-9_-]+$/', $id)) throw new InvalidArgumentException('PayPal resource ID is missing or invalid.'); return $id; }
    private function string(array $payload, string $key, string $default): string { $value = $payload[$key] ?? $default; if (! is_string($value) || trim($value) === '') throw new InvalidArgumentException("PayPal {$key} must be a non-empty string."); return $value; }
    private function decimalAmount(array $payload): string
    {
        $amount = $payload['amount'] ?? null;
        if (! is_string($amount) && ! is_int($amount)) throw new InvalidArgumentException('PayPal amount must be a decimal string or integer; floats are not accepted.');
        $amount = (string) $amount;
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,3})?$/', $amount)) throw new InvalidArgumentException('PayPal amount must be a positive decimal string.');
        $currency = strtoupper($this->string($payload, 'currency', (string) config('itmosoft-payments.default_currency', 'USD')));
        $zeroDecimal = ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF'];
        $exponent = (int) config("itmosoft-payments.currency_exponents.{$currency}", in_array($currency, $zeroDecimal, true) ? 0 : 2);
        if ($exponent < 0 || $exponent > 3) throw new InvalidArgumentException('PayPal currency exponent must be between 0 and 3.');
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        if (trim($whole, '0') === '' && trim($fraction, '0') === '') throw new InvalidArgumentException('PayPal amount must be greater than zero.');
        if (strlen($fraction) > $exponent && trim(substr($fraction, $exponent), '0') !== '') throw new InvalidArgumentException('PayPal amount has more decimal places than the currency supports.');
        return $exponent === 0 ? $whole : $whole.'.'.str_pad(substr($fraction, 0, $exponent), $exponent, '0');
    }
}
