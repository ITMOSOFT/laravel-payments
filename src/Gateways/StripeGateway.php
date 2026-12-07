<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Exceptions\GatewayConnectionException;
use ItmoSoft\Payments\Exceptions\GatewayRequestException;
use InvalidArgumentException;

/** Stripe PaymentIntents and customer payment-method adapter. */
final class StripeGateway implements PaymentGateway
{
    public function authorize(array $payload): GatewayResult
    {
        $body = [
            'amount' => $this->amountMinor($payload),
            'currency' => strtolower($this->string($payload, 'currency', (string) config('itmosoft-payments.default_currency', 'USD'))),
            'capture_method' => $this->captureMethod($payload),
        ];
        foreach (['payment_method', 'customer', 'description', 'receipt_email', 'return_url', 'setup_future_usage'] as $key) {
            if (isset($payload[$key])) $body[$key] = $payload[$key];
        }
        if (isset($payload['metadata']) && is_array($payload['metadata'])) $body['metadata'] = $payload['metadata'];
        if (isset($payload['off_session'])) {
            if (! is_bool($payload['off_session'])) throw new InvalidArgumentException('Stripe off_session must be a boolean.');
            $body['off_session'] = $payload['off_session'];
        }
        if (isset($payload['confirm'])) $body['confirm'] = (bool) $payload['confirm'];
        elseif (isset($payload['payment_method']) || ($payload['off_session'] ?? false) === true) $body['confirm'] = true;

        $response = $this->request('POST', '/v1/payment_intents', $body, $payload);
        return $this->result($response, 'pending');
    }

    public function capture(array $payload): GatewayResult
    {
        $id = $this->intentId($payload);
        $body = [];
        if (isset($payload['amount_minor'])) $body['amount_to_capture'] = $this->positiveInteger($payload['amount_minor'], 'amount_minor');
        elseif (isset($payload['amount'])) $body['amount_to_capture'] = $this->amountMinor($payload);
        return $this->result($this->request('POST', '/v1/payment_intents/'.$id.'/capture', $body, $payload), 'captured');
    }

    public function cancel(array $payload): GatewayResult
    {
        $id = $this->intentId($payload);
        $body = [];
        if (isset($payload['cancellation_reason'])) $body['cancellation_reason'] = $payload['cancellation_reason'];
        return $this->result($this->request('POST', '/v1/payment_intents/'.$id.'/cancel', $body, $payload), 'cancelled');
    }

    public function refund(array $payload): GatewayResult
    {
        $body = [];
        if (isset($payload['payment_intent']) || isset($payload['payment_intent_id']) || isset($payload['gateway_reference'])) {
            $body['payment_intent'] = $this->intentId($payload);
        } elseif (isset($payload['charge'])) {
            $body['charge'] = $this->safeId((string) $payload['charge']);
        } else {
            throw new InvalidArgumentException('Stripe refund requires payment_intent_id, gateway_reference, or charge.');
        }
        if (isset($payload['amount_minor'])) $body['amount'] = $this->positiveInteger($payload['amount_minor'], 'amount_minor');
        elseif (isset($payload['amount'])) $body['amount'] = $this->amountMinor($payload);
        if (isset($payload['reason'])) $body['reason'] = $payload['reason'];
        if (isset($payload['metadata']) && is_array($payload['metadata'])) $body['metadata'] = $payload['metadata'];
        $response = $this->request('POST', '/v1/refunds', $body, $payload);
        $providerStatus = (string) ($response['status'] ?? 'pending');
        $status = match ($providerStatus) { 'succeeded' => 'refunded', 'pending' => 'pending', 'failed' => 'failed', default => $providerStatus };
        return new GatewayResult(in_array($providerStatus, ['succeeded', 'pending'], true), $status, $response['id'] ?? null, null, $response);
    }

    /** Create a SetupIntent that saves a payment method for future use. */
    public function createSetupIntent(array $payload): GatewayResult
    {
        $customer = $this->customerId($payload);
        $usage = $payload['usage'] ?? 'off_session';
        if (! is_string($usage) || ! in_array($usage, ['on_session', 'off_session'], true)) {
            throw new InvalidArgumentException('Stripe SetupIntent usage must be on_session or off_session.');
        }
        $types = $payload['payment_method_types'] ?? ['card'];
        if (! is_array($types) || $types === []) {
            throw new InvalidArgumentException('Stripe SetupIntent payment_method_types must be a non-empty array.');
        }
        foreach ($types as $type) {
            if (! is_string($type) || ! preg_match('/^[a-z][a-z0-9_]*$/', $type)) {
                throw new InvalidArgumentException('Stripe SetupIntent payment method type is invalid.');
            }
        }

        $body = ['customer' => $customer, 'usage' => $usage, 'payment_method_types' => array_values($types)];
        foreach (['description', 'return_url'] as $key) {
            if (isset($payload[$key])) $body[$key] = $this->string($payload, $key, '');
        }
        if (isset($payload['metadata'])) {
            if (! is_array($payload['metadata'])) throw new InvalidArgumentException('Stripe SetupIntent metadata must be an array.');
            $body['metadata'] = $payload['metadata'];
        }

        $response = $this->request('POST', '/v1/setup_intents', $body, $payload);
        return $this->resourceResult($response, 'created');
    }

    /** Retrieve a SetupIntent by its provider identifier. */
    public function retrieveSetupIntent(array $payload): GatewayResult
    {
        $id = $this->setupIntentId($payload);
        return $this->resourceResult($this->request('GET', '/v1/setup_intents/'.$id, [], $payload), 'retrieved');
    }

    /** Cancel a SetupIntent that has not completed. */
    public function cancelSetupIntent(array $payload): GatewayResult
    {
        $id = $this->setupIntentId($payload);
        return $this->resourceResult($this->request('POST', '/v1/setup_intents/'.$id.'/cancel', [], $payload), 'cancelled');
    }

    /** List a customer's attached payment methods. The caller must authorize the customer. */
    public function listPaymentMethods(array $payload): GatewayResult
    {
        $customer = $this->customerId($payload);
        $type = $payload['type'] ?? 'card';
        if (! is_string($type) || ! preg_match('/^[a-z][a-z0-9_]*$/', $type)) {
            throw new InvalidArgumentException('Stripe payment method type is invalid.');
        }
        $limit = $payload['limit'] ?? 100;
        if (! is_int($limit) || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Stripe payment method list limit must be between 1 and 100.');
        }
        $response = $this->request('GET', '/v1/payment_methods', ['customer' => $customer, 'type' => $type, 'limit' => $limit], $payload);
        return new GatewayResult(true, 'listed', null, null, $response);
    }

    /** Retrieve a payment method before performing ownership-sensitive operations. */
    public function retrievePaymentMethod(array $payload): GatewayResult
    {
        $id = $this->paymentMethodId($payload);
        return $this->resourceResult($this->request('GET', '/v1/payment_methods/'.$id, [], $payload), 'retrieved');
    }

    /** Detach a payment method from its Stripe customer. Verify ownership before calling. */
    public function detachPaymentMethod(array $payload): GatewayResult
    {
        $id = $this->paymentMethodId($payload);
        return $this->resourceResult($this->request('POST', '/v1/payment_methods/'.$id.'/detach', [], $payload), 'detached');
    }


    /**
     * Resolve Stripe's capture method.
     *
     * Manual capture remains the default for ordinary authorizations.
     * Off-session collection must use automatic capture.
     */
    private function captureMethod(array $payload): string
    {
        $offSession = $payload['off_session'] ?? false;

        if (! is_bool($offSession)) {
            throw new InvalidArgumentException('Stripe off_session must be a boolean.');
        }

        $configuredDefault = config('itmosoft-payments.gateways.stripe.capture_method', 'manual');
        $default = $offSession ? 'automatic' : $configuredDefault;
        $method = $payload['capture_method'] ?? $default;

        if (! is_string($method) || ! in_array($method, ['automatic', 'manual', 'automatic_async'], true)) {
            throw new InvalidArgumentException('Stripe capture_method must be automatic, automatic_async, or manual.');
        }

        if ($offSession && $method === 'manual') {
            throw new InvalidArgumentException('Stripe off-session payments require automatic capture.');
        }

        return $method;
    }

    /** Convert a major-unit decimal string to Stripe minor units without float arithmetic. */
    public function amountMinor(array $payload): int
    {
        if (isset($payload['amount_minor'])) return $this->positiveInteger($payload['amount_minor'], 'amount_minor');
        $amount = $payload['amount'] ?? null;
        if (! is_string($amount) && ! is_int($amount)) {
            throw new InvalidArgumentException('Stripe amount must be a decimal string/int or amount_minor; floats are not accepted.');
        }
        $amount = (string) $amount;
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d+)?$/', $amount)) throw new InvalidArgumentException('Stripe amount must be a non-negative decimal value.');
        $currency = strtoupper($this->string($payload, 'currency', (string) config('itmosoft-payments.default_currency', 'USD')));
        $zero = ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF'];
        $three = ['BHD','JOD','KWD','OMR','TND'];
        $exponent = (int) config("itmosoft-payments.currency_exponents.{$currency}", in_array($currency, $zero, true) ? 0 : (in_array($currency, $three, true) ? 3 : 2));
        if ($exponent < 0 || $exponent > 3) throw new InvalidArgumentException('Stripe currency exponent must be between 0 and 3.');
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        if (strlen($fraction) > $exponent && trim(substr($fraction, $exponent), '0') !== '') throw new InvalidArgumentException('Stripe amount has more decimal places than the currency supports.');
        $minor = ((int) $whole * (10 ** $exponent)) + (int) str_pad(substr($fraction, 0, $exponent), $exponent, '0');
        if ($minor < 1) throw new InvalidArgumentException('Stripe amount must be greater than zero.');
        return $minor;
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, array $body, array $context): array
    {
        $secret = config('itmosoft-payments.gateways.stripe.secret_key');
        if (! is_string($secret) || $secret === '') throw new InvalidArgumentException('Stripe secret_key configuration is required.');
        $base = rtrim((string) config('itmosoft-payments.gateways.stripe.base_url', 'https://api.stripe.com'), '/');
        $request = Http::baseUrl($base)->acceptJson()->withToken($secret)
            ->timeout((int) config('itmosoft-payments.gateways.stripe.timeout', 30))
            ->connectTimeout((int) config('itmosoft-payments.gateways.stripe.connect_timeout', 10));
        $key = $context['idempotency_key'] ?? null;
        if (is_string($key) && $key !== '') $request = $request->withHeaders(['Idempotency-Key' => $key]);
        try {
            $response = strtoupper($method) === 'GET'
                ? $request->get(ltrim($path, '/'), $body)
                : $request->asForm()->post(ltrim($path, '/'), $body);
        } catch (ConnectionException) {
            throw new GatewayConnectionException('Connection to Stripe failed.', 'stripe', null, true);
        }
        if (! $response->successful()) {
            $json = $response->json();
            $message = is_array($json) ? (string) ($json['error']['message'] ?? 'Stripe request failed.') : 'Stripe request failed.';
            $status = $response->status();
            throw new GatewayRequestException($message, 'stripe', $status, $status === 408 || $status === 429 || $status >= 500);
        }
        $json = $response->json();
        return is_array($json) ? $json : [];
    }

    private function result(array $response, string $fallback): GatewayResult
    {
        $providerStatus = (string) ($response['status'] ?? $fallback);
        $status = match ($providerStatus) {
            'requires_capture' => 'authorized', 'succeeded' => 'captured', 'canceled' => 'cancelled',
            'requires_action', 'processing', 'requires_confirmation', 'requires_payment_method' => 'pending',
            default => $providerStatus,
        };
        return new GatewayResult(true, $status, isset($response['id']) ? (string) $response['id'] : null, $response['last_payment_error']['message'] ?? null, $response);
    }

    private function resourceResult(array $response, string $fallback): GatewayResult
    {
        return new GatewayResult(
            true,
            is_string($response['status'] ?? null) ? $response['status'] : $fallback,
            isset($response['id']) && is_string($response['id']) ? $response['id'] : null,
            null,
            $response,
        );
    }

    private function intentId(array $payload): string
    {
        $id = $payload['payment_intent_id'] ?? $payload['payment_intent'] ?? $payload['gateway_reference'] ?? null;
        if (! is_string($id)) throw new InvalidArgumentException('Stripe operation requires payment_intent_id or gateway_reference.');
        return $this->safeId($id);
    }

    private function setupIntentId(array $payload): string
    {
        $id = $payload['setup_intent_id'] ?? null;
        if (! is_string($id) || ! preg_match('/^seti_[A-Za-z0-9]+$/', $id)) throw new InvalidArgumentException('A valid Stripe setup_intent_id is required.');
        return $id;
    }

    private function paymentMethodId(array $payload): string
    {
        $id = $payload['payment_method_id'] ?? null;
        if (! is_string($id) || ! preg_match('/^pm_[A-Za-z0-9]+$/', $id)) throw new InvalidArgumentException('A valid Stripe payment_method_id is required.');
        return $id;
    }

    private function customerId(array $payload): string
    {
        $id = $payload['customer'] ?? $payload['customer_id'] ?? null;
        if (! is_string($id) || ! preg_match('/^cus_[A-Za-z0-9]+$/', $id)) throw new InvalidArgumentException('A valid Stripe customer ID is required.');
        return $id;
    }

    private function safeId(string $id): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $id)) throw new InvalidArgumentException('Stripe resource ID is invalid.');
        return $id;
    }

    private function positiveInteger(mixed $value, string $field): int
    {
        if ((! is_int($value) && ! (is_string($value) && ctype_digit($value))) || (int) $value < 1) throw new InvalidArgumentException("Stripe {$field} must be a positive integer.");
        return (int) $value;
    }

    private function string(array $payload, string $key, string $default): string
    {
        $value = $payload[$key] ?? $default;
        if (! is_string($value) || trim($value) === '') throw new InvalidArgumentException("Stripe {$key} must be a non-empty string.");
        return $value;
    }
}
