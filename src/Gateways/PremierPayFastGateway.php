<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Exceptions\GatewayConnectionException;
use ItmoSoft\Payments\Exceptions\GatewayRequestException;
use ItmoSoft\Payments\Services\PayFastSignature;
use InvalidArgumentException;

/** Premier PayFast API v2.3 adapter. Card data should be tokenized by a PCI-compliant flow. */
final class PremierPayFastGateway implements PaymentGateway
{
    public function __construct(private readonly PayFastSignature $signature)
    {
    }

    public function authorize(array $payload): GatewayResult
    {
        $token = $this->accessToken($payload);
        $instrumentToken = $payload['instrument_token'] ?? null;

        if (is_string($instrumentToken) && $instrumentToken !== '') {
            $body = [
                'instrument_token' => $instrumentToken,
                'merchant_user_id' => $this->requiredString($payload, 'merchant_user_id'),
                'user_mobile_number' => $this->requiredString($payload, 'user_mobile_number'),
                'basket_id' => $this->requiredString($payload, 'basket_id'),
                'order_date' => (string) ($payload['order_date'] ?? date('Y-m-d')),
                'txndesc' => (string) ($payload['txndesc'] ?? 'Payment'),
                'txnamt' => $this->requiredAmount($payload),
                'otp' => (string) ($payload['otp'] ?? ''),
            ];
            foreach (['transaction_id', 'eci', 'data_3ds_secureid', 'data_3ds_pares'] as $optional) {
                if (isset($payload[$optional])) {
                    $body[$optional] = $payload[$optional];
                }
            }
            $response = $this->request('POST', '/transaction/tokenized', $body, $token, $this->signature->sign([
                $instrumentToken, $body['merchant_user_id'], $body['user_mobile_number'], $body['txnamt'], $body['otp'],
            ], $this->requiredConfig('secured_key')));
            return $this->resultFromPayFast($response, 'authorized');
        }

        // Initiate the provider's temporary token / OTP / 3DS step. Caller supplies instrument fields.
        $body = $this->allowedInstrumentPayload($payload);
        $body['merchant_user_id'] = $this->requiredString($payload, 'merchant_user_id');
        $body['user_mobile_number'] = $this->requiredString($payload, 'user_mobile_number');
        $body['basket_id'] = $this->requiredString($payload, 'basket_id');
        $body['order_date'] = (string) ($payload['order_date'] ?? date('Y-m-d'));
        $body['txnamt'] = $this->requiredAmount($payload);
        if (isset($payload['data_3ds_pagemode'])) {
            $body['data_3ds_pagemode'] = (string) $payload['data_3ds_pagemode'];
        }
        if (isset($payload['data_3ds_callback_url'])) {
            $body['data_3ds_callback_url'] = (string) $payload['data_3ds_callback_url'];
        }
        $instrumentKeys = ['account_type', 'card_number', 'expiry_month', 'expiry_year', 'cvv', 'account_number', 'cnic_number', 'bank_code'];
        $hashFields = [$body['merchant_user_id'], $body['user_mobile_number']];
        foreach ($instrumentKeys as $instrumentKey) {
            if (array_key_exists($instrumentKey, $body)) {
                $hashFields[] = $body[$instrumentKey];
            }
        }
        $response = $this->request('POST', '/transaction/token', $body, $token, $this->signature->sign($hashFields, $this->requiredConfig('secured_key')));

        return $this->resultFromPayFast($response, 'pending');
    }

    public function capture(array $payload): GatewayResult
    {
        $transactionId = $this->requiredString($payload, 'transaction_id');
        $token = $this->accessToken($payload);
        $response = $this->request('POST', '/transaction/capture/'.$this->safePath($transactionId), [], $token, null);
        return $this->resultFromPayFast($response, 'captured');
    }

    public function cancel(array $payload): GatewayResult
    {
        $transactionId = $this->requiredString($payload, 'transaction_id');
        $token = $this->accessToken($payload);
        $response = $this->request('POST', '/transaction/void/'.$this->safePath($transactionId), [], $token, null);
        return $this->resultFromPayFast($response, 'cancelled');
    }

    public function refund(array $payload): GatewayResult
    {
        $transactionId = $this->requiredString($payload, 'transaction_id');
        $token = $this->accessToken($payload);
        $body = [
            'txnamt' => $this->requiredAmount($payload),
            'refund_reason' => (string) ($payload['refund_reason'] ?? 'Customer refund'),
            'customer_ip' => $this->requiredString($payload, 'customer_ip'),
        ];
        $response = $this->request('POST', '/transaction/refund/'.$this->safePath($transactionId), $body, $token, null);
        return $this->resultFromPayFast($response, 'refunded');
    }

    /** Read the provider's authoritative transaction status. */
    public function status(string $transactionId, array $context = []): array
    {
        return $this->request('GET', '/transaction/'.$this->safePath($transactionId), [], $this->accessToken($context), null);
    }

    private function accessToken(array $context): string
    {
        $customerIp = $context['customer_ip'] ?? config('itmosoft-payments.gateways.premier_payfast.customer_ip');
        if (! is_string($customerIp) || trim($customerIp) === '') {
            throw new InvalidArgumentException('Premier PayFast requires customer_ip in the operation payload or package configuration.');
        }
        $response = $this->request('POST', '/token', [
            'merchant_id' => $this->requiredConfig('merchant_id'),
            'secured_key' => $this->requiredConfig('secured_key'),
            'grant_type' => 'client_credentials',
            'customer_ip' => $customerIp,
        ], null, null);
        $token = $response['token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new InvalidArgumentException('Premier PayFast did not return an access token.');
        }
        return $token;
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function request(string $method, string $path, array $body, ?string $bearer, ?string $securedHash): array
    {
        $baseUrl = rtrim($this->requiredConfig('base_url'), '/');
        $request = Http::baseUrl($baseUrl)
            ->asForm()
            ->acceptJson()
            ->timeout((int) config('itmosoft-payments.gateways.premier_payfast.timeout', 30))
            ->connectTimeout((int) config('itmosoft-payments.gateways.premier_payfast.connect_timeout', 10));
        if ($bearer !== null) {
            $request = $request->withToken($bearer);
        }
        if ($securedHash !== null) {
            $body['secured_hash'] = $securedHash;
        }

        try {
            $response = $request->send(strtoupper($method), ltrim($path, '/'), ['form_params' => $body]);
        } catch (ConnectionException) {
            throw new GatewayConnectionException('Connection to Premier PayFast failed.', 'premier_payfast', null, true);
        }

        if (! $response->successful()) {
            $data = $response->json();
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'Premier PayFast request failed.';
            $status = $response->status();
            throw new GatewayRequestException($message, 'premier_payfast', $status, $status === 408 || $status === 429 || $status >= 500);
        }

        $data = $response->json();
        return is_array($data) ? $data : [];
    }

    /** @return array<string, mixed> */
    private function allowedInstrumentPayload(array $payload): array
    {
        $allowed = [
            'account_type', 'account_type_id', 'card_number', 'expiry_month', 'expiry_year', 'cvv',
            'account_number', 'cnic_number', 'bank_code', 'customer_email_address', 'data_3ds_pagemode',
            'data_3ds_callback_url', 'txndesc', 'data_3ds_secureid', 'data_3ds_pares',
        ];
        $body = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload)) {
                $body[$key] = $payload[$key];
            }
        }
        if (! isset($body['account_type']) && ! isset($body['account_type_id'])) {
            throw new InvalidArgumentException('Premier PayFast requires account_type or account_type_id.');
        }
        return $body;
    }

    private function resultFromPayFast(array $response, string $successStatus): GatewayResult
    {
        $code = (string) ($response['code'] ?? '');
        if ($code === '') {
            $code = (string) ($response['status_code'] ?? '');
        }
        $success = in_array($code, ['00', '79'], true);
        $pending = in_array($code, ['001', '002', '803', '804', '805', '850', '851'], true)
            || (($response['otp_required'] ?? false) === true)
            || (isset($response['transaction_id']) && $code === '');
        $reference = $response['transaction_id'] ?? $response['basket_id'] ?? null;
        $status = $success ? $successStatus : ($pending ? 'pending' : 'failed');
        return new GatewayResult($success || $pending, $status, is_string($reference) ? $reference : null, $response['message'] ?? $response['status_msg'] ?? null, $response);
    }

    private function requiredConfig(string $key): string
    {
        $value = config("itmosoft-payments.gateways.premier_payfast.{$key}");
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Premier PayFast configuration [{$key}] is required.");
        }
        return $value;
    }

    private function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Premier PayFast requires [{$key}].");
        }
        return $value;
    }

    private function requiredAmount(array $payload): string
    {
        $amount = $payload['amount'] ?? $payload['txnamt'] ?? null;
        if (! is_string($amount) && ! is_int($amount)) {
            throw new InvalidArgumentException('Premier PayFast requires amount as a decimal string or integer; floats are not accepted.');
        }
        $amount = (string) $amount;
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount) || (float) $amount <= 0) {
            throw new InvalidArgumentException('Premier PayFast amount must be a positive decimal amount with up to two fractional digits.');
        }
        return $amount;
    }

    private function safePath(string $value): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw new InvalidArgumentException('Premier PayFast transaction identifier is invalid.');
        }
        return $value;
    }
}
