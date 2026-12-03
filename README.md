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
