# ITMOSOFT Laravel Payments

Gateway-agnostic payment intents, transactions and webhook event tracking for Laravel 12 and 13.

## Features

- Payment records linked to orders, invoices or polymorphic payable models.
- Authorization, capture, cancellation, failure and refund records.
- Multiple transaction attempts per payment and external gateway references.
- Webhook event persistence with gateway/event idempotency.
- Existing `PaymentGateway` contract and normalized `GatewayResult` DTO.
- Configurable gateway registry and provider-neutral HTTP transport.
- Webhook signature verification contract with a generic HMAC-SHA256 implementation.
- Events for authorization, capture, failure and refund updates.

## Requirements

- PHP 8.3+
- Laravel 12 or 13

## Installation

```bash
composer require itmosoft/laravel-payments
php artisan vendor:publish --tag=itmosoft-payments-config
php artisan migrate
```

## Payment ledger usage

```php
use ItmoSoft\Payments\Facades\Payments;

$payment = Payments::create([
    'order_id' => 123,
    'amount' => 79.95,
    'currency' => 'USD',
    'gateway' => 'example',
    'payment_method' => 'card',
]);
```

The `PaymentManager` continues to record verified gateway outcomes; it does not itself initiate external money movement.

## Register a gateway adapter

```php
// config/itmosoft-payments.php
'gateways' => [
    'example' => [
        'enabled' => true,
        'driver' => App\Payments\ExampleGateway::class,
        'base_url' => env('EXAMPLE_GATEWAY_BASE_URL'),
        'token' => env('EXAMPLE_GATEWAY_TOKEN'),
        'timeout' => 30,
        'connect_timeout' => 10,
        'headers' => [],
        'idempotency_header' => 'Idempotency-Key',
    ],
],
```

Resolve the adapter:

```php
use ItmoSoft\Payments\Services\PaymentGatewayManager;

$gateway = app(PaymentGatewayManager::class)->driver('example');
$result = $gateway->authorize($payload);
```

The adapter must implement the existing `ItmoSoft\Payments\Contracts\PaymentGateway` interface. Runtime factories can be registered using `PaymentGatewayManager::extend()`. Provider adapters own provider-specific request/response mapping and should pass a stable idempotency key for operations where the provider supports it.

## Shared HTTP transport

Use `GatewayHttpClient` from a provider adapter. It applies the gateway's configured base URL, bearer token, timeouts, headers, and idempotency header. It maps HTTP errors to `GatewayRequestException` and connection failures to `GatewayConnectionException`; retryability is exposed as metadata, but the client does not retry automatically.

## Webhook verification

`WebhookSignatureVerifier` is the extension contract. The included `HmacSha256WebhookVerifier` verifies an HMAC-SHA256 digest over the exact raw request body and uses constant-time comparison. Provider formats involving timestamped signatures, signed field concatenation, asymmetric keys, or replay windows require provider-specific implementations. Verify before recording or processing events. Validate account, event type, amount, currency, and payment reference independently.

The existing `recordWebhook()` and `markWebhookProcessed()` methods remain unchanged. A valid signature alone does not authorize a payment state transition.

## Status behavior

- `pending` -> `authorized`, `captured`, `failed`, or `cancelled`
- `authorized` -> `captured`, `failed`, or `cancelled`
- `captured` -> `partially_refunded` or `refunded`
- `partially_refunded` -> `partially_refunded` or `refunded`
- `failed`, `cancelled`, and `refunded` are terminal through the manager API

## Tests

```bash
composer install
composer test
```

## Production boundaries

- A recorded refund is bookkeeping, not a funds transfer. Execute the refund with the provider first.
- Do not trust client-supplied statuses or unverified webhook payloads.
- No provider-specific adapter is included in this foundation phase.
- The current payment schema uses `DECIMAL(14,2)` and existing manager arithmetic uses floats. The organization already has `itmosoft/laravel-money`; migration to currency-aware precision is a separate compatibility phase and is not silently changed here.

## License

MIT.

## Pakistan gateway adapters (Phase 2)

Phase 2 adds first-party adapters for Safepay and Premier PayFast. Both drivers are disabled by default and must be explicitly enabled in environment configuration.

### Safepay

```dotenv
ITMOSOFT_PAYMENTS_SAFEPAY_ENABLED=true
SAFEPAY_BASE_URL=https://sandbox.api.getsafepay.com
SAFEPAY_API_KEY=your_server_api_key
SAFEPAY_WEBHOOK_SECRET=your_webhook_hmac_secret
SAFEPAY_INTENT=CYBERSOURCE
```

Create a tracker using integer minor units (for example, PKR 100.00 is `amount_minor` 10000):

```php
$result = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)
    ->driver('safepay')
    ->authorize([
        'amount_minor' => 10000,
        'currency' => 'PKR',
        'metadata' => ['order_id' => 'ORDER-1001'],
        'idempotency_key' => 'checkout-ORDER-1001',
    ]);

$tracker = $result->gatewayReference;
$trackerData = $result->data['tracker'];
```

Safepay is tracker/action based. The adapter returns the tracker and its `next_actions`; your checkout integration must execute the appropriate provider action payloads with `processAction()` and complete any shopper/3-D Secure interaction. The adapter does not guess provider action schemas. For manual capture, call `capture(['tracker' => $tracker])`. For refunds, call `refund(['tracker' => $tracker, 'amount_minor' => 2500, 'currency' => 'PKR'])`. For a void, call `cancel(['tracker' => $tracker, 'void_kind' => 'VOID_PAYMENT'])`.

Verify Safepay webhooks using the exact raw request body and `X-SFPY-SIGNATURE` header:

```php
$valid = app(\ItmoSoft\Payments\Services\SafepayWebhookVerifier::class)->verify(
    $request->getContent(),
    (string) $request->header('X-SFPY-SIGNATURE'),
    (string) config('itmosoft-payments.gateways.safepay.webhook_secret'),
);
```

### Premier PayFast

```dotenv
ITMOSOFT_PAYMENTS_PREMIER_PAYFAST_ENABLED=true
PREMIER_PAYFAST_BASE_URL=https://the-api-host-issued-to-your-merchant
PREMIER_PAYFAST_MERCHANT_ID=your_merchant_id
PREMIER_PAYFAST_SECURED_KEY=your_secured_key
```

The API host is deliberately not guessed; configure the exact sandbox or production API host issued by Premier PayFast. Each operation obtains a bearer token using the supplied `customer_ip`.

The first `authorize()` call starts the temporary instrument-token / OTP / 3-D Secure flow. Pass the API's returned `instrument_token`, customer identifiers, amount, OTP and any 3DS fields in a second `authorize()` call to submit `/transaction/tokenized`. Amounts are decimal strings (such as `'100.00'`); floats are rejected. The adapter also supports transaction status lookup, capture, void, and refund operations. See `docs/PHASE_02_PAKISTAN_GATEWAYS.md` for payload examples and limitations.

**PCI note:** Premier PayFast's documented tokenization endpoint accepts card/account details from the merchant server. Do not store or log PAN, CVV, OTP, or raw instrument payloads. Confirm your PCI scope and use a compliant collection/tokenization approach before enabling live card processing.
