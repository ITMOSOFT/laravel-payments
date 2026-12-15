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
- Stripe PaymentIntents, SetupIntents and saved PaymentMethod API operations.
- Stripe off-session PaymentIntent support with automatic-capture enforcement.
- Capture and failure events are dispatched after the outermost database transaction commits.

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

The `PaymentManager` records verified gateway outcomes; it does not itself initiate external money movement.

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

## Stripe configuration

Configure the Stripe secret key and keep it server-side:

```dotenv
ITMOSOFT_PAYMENTS_STRIPE_ENABLED=true
STRIPE_SECRET_KEY=sk_test_replace_me
STRIPE_WEBHOOK_SECRET=whsec_replace_me
STRIPE_API_BASE_URL=https://api.stripe.com
```

Never expose secret credentials in browser code.

### PaymentIntents and capture behavior

`authorize()` creates a Stripe PaymentIntent. Manual capture remains the default for ordinary authorizations. For off-session collection, the adapter defaults to automatic capture and rejects an explicit `manual` capture method.

```php
$gateway = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)->driver('stripe');

$intent = $gateway->authorize([
    'amount' => '125.50',
    'currency' => 'USD',
    'payment_method' => 'pm_...',
    'confirm' => true,
    'idempotency_key' => 'order-1001-authorize',
]);

$offSessionIntent = $gateway->authorize([
    'amount' => '125.50',
    'currency' => 'USD',
    'customer' => 'cus_...',
    'payment_method' => 'pm_...',
    'off_session' => true,
    'idempotency_key' => 'subscription-1001-cycle-1',
]);
```

The adapter supports `automatic`, `automatic_async`, and `manual` capture methods. Off-session payments cannot use `manual` capture. Amounts may be positive decimal strings or integers, or integer `amount_minor`; floats are rejected. Currency precision is applied without binary floating-point arithmetic.

### SetupIntents and saved payment methods

The Stripe adapter exposes provider operations for customer payment-method setup and management:

- `createSetupIntent()` creates a SetupIntent for an existing Stripe customer.
- `retrieveSetupIntent()` retrieves a SetupIntent by ID.
- `cancelSetupIntent()` cancels a pending SetupIntent.
- `listPaymentMethods()` lists a customer's attached payment methods.
- `retrievePaymentMethod()` retrieves a PaymentMethod.
- `detachPaymentMethod()` detaches a PaymentMethod.

Example:

```php
$gateway = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)->driver('stripe');

$setup = $gateway->createSetupIntent([
    'customer' => 'cus_...',
    'usage' => 'off_session',
    'payment_method_types' => ['card'],
    'metadata' => ['subscription_id' => '123'],
    'idempotency_key' => 'subscription-123-card-setup',
]);

$methods = $gateway->listPaymentMethods([
    'customer' => 'cus_...',
    'type' => 'card',
]);
```

These methods are low-level Stripe adapter operations. The calling application or integration package must authorize access to the customer and verify ownership before retrieving, listing, or detaching saved methods. Subscription-specific lifecycle and webhook orchestration belongs in `laravel-subscriptions`, not this package.

Verify Stripe webhooks against the exact raw request body and `Stripe-Signature` header using `StripeWebhookSignatureVerifier`. Verify the event type, live/test mode, account, object ID, amount and currency before applying ledger transitions.

## Shared HTTP transport

Use `GatewayHttpClient` from a provider adapter. It applies the gateway's configured base URL, bearer token, timeouts, headers, and idempotency header. It maps HTTP errors to `GatewayRequestException` and connection failures to `GatewayConnectionException`; the client does not retry automatically.

## Webhook verification

`WebhookSignatureVerifier` is the extension contract. The included `HmacSha256WebhookVerifier` verifies an HMAC-SHA256 digest over the exact raw request body and uses constant-time comparison. Provider formats involving timestamped signatures, signed field concatenation, asymmetric keys, or replay windows require provider-specific implementations. Verify before recording or processing events. Validate account, event type, amount, currency, and payment reference independently.

The existing `recordWebhook()` and `markWebhookProcessed()` methods remain unchanged. A valid signature alone does not authorize a payment state transition.

## Payment events and database transactions

`PaymentCaptured` and `PaymentFailed` implement Laravel's `ShouldDispatchAfterCommit` contract. If `PaymentManager::capture()` or `PaymentManager::fail()` runs inside an existing transaction, listeners are invoked only after the outermost transaction commits. If that transaction rolls back, those events are not dispatched.

This prevents listeners from sending notifications, granting entitlements, or triggering other external side effects for a payment state change that did not commit.

## Status behavior

- `pending` -> `authorized`, `captured`, `failed`, or `cancelled`
- `authorized` -> `captured`, `failed`, or `cancelled`
- `captured` -> `partially_refunded` or `refunded`
- `partially_refunded` -> `partially_refunded` or `refunded`
- `failed`, `cancelled`, and `refunded` are terminal through the manager API

## Tests

```bash
composer install
composer validate --strict
composer dump-autoload
composer test
```

## Production boundaries

- A recorded refund is bookkeeping, not a funds transfer. Execute the refund with the provider first.
- Do not trust client-supplied statuses or unverified webhook payloads.
- Use stable idempotency keys for retried create/capture/refund/setup operations.
- Never blindly retry a non-idempotent request after an ambiguous network failure; reconcile provider state first.
- The current payment schema uses `DECIMAL(14,2)` and existing manager arithmetic uses floats. The organization already has `itmosoft/laravel-money`; migration to currency-aware ledger precision is a separate compatibility phase.

## License

MIT.
