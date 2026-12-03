# Phase 01 — Payment Gateway Foundation

This patch extends `itmosoft/laravel-payments` without changing the existing `PaymentGateway` or `GatewayResult` public contracts, payment database schema, or `PaymentManager` lifecycle behavior.

## Added

- `PaymentGatewayManager`: resolve configured adapters by stable gateway name, register runtime factories with `extend()`, and list enabled drivers.
- `GatewayHttpClient`: shared Laravel HTTP transport with base URL, bearer token, configurable timeouts, headers, idempotency header, normalized HTTP exceptions, and retryability hints.
- `WebhookSignatureVerifier` contract and generic raw-body HMAC-SHA256 implementation using constant-time comparison.
- Gateway exception hierarchy that avoids embedding request credentials or response bodies in exception messages.

## Install / apply

1. Back up the current `laravel-payments` working tree.
2. Overlay the contents of this ZIP's `laravel-payments/` directory onto the repository, preserving unrelated files.
3. Review the merged `composer.json`, `config/payments.php`, `src/PaymentsServiceProvider.php`, `README.md`, and `CHANGELOG.md` before accepting the changes.
4. Run:

```bash
composer validate --strict
composer update --with-dependencies
composer dump-autoload
composer test
```

The patch adds `illuminate/http` as a direct dependency. Do not blindly replace a consumer application's root `composer.json` or lock file; merge the package-level change and let the application resolve its own dependency graph.

## Configuration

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

Resolve an adapter with `app(PaymentGatewayManager::class)->driver('example')`. A configured class must implement the existing `PaymentGateway` contract. Custom factories can be registered using `extend('example', fn ($app) => $app->make(ExampleGateway::class))`.

Use `GatewayHttpClient::request($gateway, $method, $path, $payload, $headers, $idempotencyKey)` from provider adapters. The provider adapter remains responsible for endpoint paths, request/response mapping, authentication schemes other than bearer tokens, provider-specific retry rules, and translating outcomes into `GatewayResult`.

## Webhook verification

The generic verifier validates HMAC-SHA256 over the exact raw request body. It accepts a 64-character hexadecimal digest, optionally prefixed with `sha256=`. Provider formats that sign timestamps, concatenate fields, use asymmetric keys, or require replay windows must implement `WebhookSignatureVerifier` themselves. Do not parse and re-encode JSON before verification. Do not process a webhook merely because it passed signature verification; validate its event type, account, amount, currency, and payment reference, then use the existing idempotent webhook ledger.

## Deliberate exclusions

- No provider-specific gateway implementation is included in Phase 01.
- No routes or controllers are auto-registered.
- No webhook payload is trusted or marked processed automatically.
- No changes to payment amounts, decimal columns, or the existing `PaymentManager` arithmetic are made in this phase.
- No automatic retries are performed by the HTTP client; retryability is exposed for a provider-specific policy to decide.

## Money precision decision

The organization already has `itmosoft/laravel-money`, based on Brick Money, with ISO currency precision, configurable scales, exact decimal-string inputs, and no float inputs. It should be the shared precision authority. The current Payments schema and manager still use `DECIMAL(14,2)` and float arithmetic, while other packages already use integer minor units. This is a separate compatibility/migration workstream and must not be silently changed in this gateway-foundation patch.

## Validation status

This ZIP contains source and PHPUnit tests. The test suite must be run against the full repository with its resolved Composer dependencies; ZIP generation and PHP syntax checks alone do not prove the package tests pass.
