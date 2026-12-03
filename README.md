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
- Provider-specific adapters are documented in the Phase 2 and Phase 3 sections below; this foundation does not itself initiate provider operations.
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


## Stripe and PayPal adapters (Phase 3)

Phase 3 adds native HTTP adapters for Stripe PaymentIntents and PayPal Orders v2 / Payments v2. Both gateways are disabled by default. No third-party SDK dependency is added.

### Environment configuration

```dotenv
ITMOSOFT_PAYMENTS_STRIPE_ENABLED=false
STRIPE_SECRET_KEY=sk_test_replace_me
STRIPE_WEBHOOK_SECRET=whsec_replace_me
STRIPE_API_BASE_URL=https://api.stripe.com

ITMOSOFT_PAYMENTS_PAYPAL_ENABLED=false
PAYPAL_BASE_URL=https://api-m.sandbox.paypal.com
PAYPAL_CLIENT_ID=replace_me
PAYPAL_CLIENT_SECRET=replace_me
PAYPAL_WEBHOOK_ID=replace_me
```

Set the enable flags to `true` only after sandbox testing and credential configuration. Use `https://api-m.paypal.com` for PayPal live mode. Never expose secret credentials in browser code.

### Stripe

`authorize()` creates a PaymentIntent with `capture_method=manual`. Pass a positive decimal string in major currency units, or an integer `amount_minor`; floats are intentionally rejected. For a customer-confirmed flow, supply `payment_method` and optionally `confirm=true`. The response data includes the provider PaymentIntent, including its `client_secret` where Stripe returns one; expose that value only to the intended authenticated checkout client and never log it.

```php
$gateway = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)->driver('stripe');

$intent = $gateway->authorize([
    'amount' => '125.50',
    'currency' => 'USD',
    'payment_method' => 'pm_...',
    'confirm' => true,
    'idempotency_key' => 'order-1001-authorize',
]);

$captured = $gateway->capture([
    'payment_intent_id' => $intent->gatewayReference,
    'idempotency_key' => 'order-1001-capture',
]);

$refund = $gateway->refund([
    'payment_intent_id' => $intent->gatewayReference,
    'amount' => '25.00',
    'idempotency_key' => 'order-1001-refund-1',
]);
```

Stripe amounts are converted to minor units without binary floating-point arithmetic. The built-in exponent map covers common zero- and three-decimal currencies; override exceptional currency precision using `currency_exponents` in package config. For a normal Payment Element / client-confirmation flow, create the intent without `payment_method` and complete confirmation with Stripe.js before acting on the webhook or retrieving the authoritative PaymentIntent status.

Verify Stripe webhooks against the exact raw body and `Stripe-Signature` header:

```php
$valid = app(\ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier::class)->verify(
    $request->getContent(),
    (string) $request->header('Stripe-Signature'),
    (string) config('itmosoft-payments.gateways.stripe.webhook_secret'),
);
```

The verifier validates timestamped `v1` signatures and enforces the configured tolerance (300 seconds by default). Use a separate webhook endpoint secret per Stripe endpoint. Verify the event type, live/test mode, account, object ID, amount and currency before applying ledger transitions.

### PayPal

`authorize()` without `order_id` creates an Orders v2 order with `intent=AUTHORIZE` and returns the order ID and approval URL. After the buyer approves the order, call `authorize(['order_id' => ...])` to authorize the funds. Capture using the returned `authorization_id`, or use `order_id` for an order capture flow. Void requires an uncaptured `authorization_id`. Refund requires a `capture_id`.

```php
$gateway = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)->driver('paypal');

$order = $gateway->authorize([
    'amount' => '125.50',
    'currency' => 'USD',
    'reference' => 'ORDER-1001',
    'idempotency_key' => 'order-1001-create',
]);

// Redirect the buyer to $order->data['approval_url']; after approval:
$authorization = $gateway->authorize(['order_id' => $order->gatewayReference]);

$capture = $gateway->capture([
    'authorization_id' => $authorization->gatewayReference,
    'idempotency_key' => 'order-1001-capture',
]);

$refund = $gateway->refund([
    'capture_id' => $capture->gatewayReference,
    'amount' => '25.00',
    'currency' => 'USD',
    'idempotency_key' => 'order-1001-refund-1',
]);
```

The PayPal adapter obtains OAuth 2.0 access tokens server-side and caches them briefly. It uses `PayPal-Request-Id` for idempotency when supplied. Amounts are decimal strings or integers; floats are rejected. For webhook verification, configure `PAYPAL_WEBHOOK_ID` and pass the request headers plus decoded event to `PayPalGateway::verifyWebhookSignature($headers, $event)`. This calls PayPal's official verify-webhook-signature endpoint; do not process the event unless it returns `true`.

### Integration boundaries

- These adapters execute provider API operations; they do not update the local `Payment` ledger automatically. Call `PaymentManager` only after validating the provider response or a verified webhook.
- The adapters do not create checkout UI, perform client-side 3DS/approval, or infer payment success from a redirect. The server must verify the final provider state.
- Use stable idempotency keys for retried create/capture/refund operations. Never blindly retry a non-idempotent request after an ambiguous network failure; reconcile provider state first.
- The package's current ledger still uses its existing two-decimal schema. The adapter's currency exponent handling does not migrate that ledger; the separate `laravel-money` compatibility workstream remains necessary.
