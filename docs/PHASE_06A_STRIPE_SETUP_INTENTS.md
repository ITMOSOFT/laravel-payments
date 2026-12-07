# Phase 6A — Stripe SetupIntents and saved payment methods

This phase extends the existing Stripe adapter in `itmosoft/laravel-payments`. It does not change the `PaymentGateway` interface or the existing PaymentIntent operations.

## Added Stripe operations

- `createSetupIntent()` — creates a customer-bound SetupIntent. Defaults to `usage=off_session` and `payment_method_types=['card']`.
- `retrieveSetupIntent()` — retrieves a SetupIntent by `seti_...` ID.
- `cancelSetupIntent()` — cancels a SetupIntent that has not completed.
- `listPaymentMethods()` — lists a customer's attached methods, defaulting to cards.
- `retrievePaymentMethod()` — retrieves a `pm_...` resource.
- `detachPaymentMethod()` — detaches a `pm_...` resource from its Stripe customer.

A successful SetupIntent with a `customer` automatically attaches the confirmed PaymentMethod to that customer. Use SetupIntents rather than directly attaching raw client-supplied PaymentMethod IDs for normal card-on-file setup. The application must confirm the SetupIntent with Stripe.js / the Payment Element using the returned client secret.

## Example

```php
use ItmoSoft\Payments\Services\PaymentGatewayManager;

$stripe = app(PaymentGatewayManager::class)->driver('stripe');

$setup = $stripe->createSetupIntent([
    'customer' => 'cus_...',
    'usage' => 'off_session',
    'payment_method_types' => ['card'],
    'metadata' => ['subscription_id' => (string) $subscription->id],
    'idempotency_key' => 'subscription-'.$subscription->id.'-setup-1',
]);

$setupIntentId = $setup->gatewayReference;
$clientSecret = $setup->data['client_secret'];
```

Return the client secret only to the authenticated customer who owns the subscription. Do not persist it, log it, place it in analytics, or expose Stripe secret keys. A client secret is a short-lived capability and must be treated as sensitive.

List methods:

```php
$methods = $stripe->listPaymentMethods([
    'customer' => $subscription->provider_customer_reference,
    'type' => 'card',
]);
```

Before detaching a method, retrieve it and verify that its `customer` matches the authenticated subscription's saved Stripe customer. This adapter method performs the provider operation but intentionally does not infer local subscription ownership or clear local references. The subscription integration phase must reconcile verified webhooks and local references.

## Operational boundaries

- All Stripe requests remain server-side and use the configured secret key.
- The client must confirm the SetupIntent; creating it is not proof that a card was saved.
- Only a verified `setup_intent.succeeded` webhook (or a server-side retrieve after verifying the customer and status) may be used to persist the PaymentMethod reference for recurring collection.
- Never accept `pm_...` from a browser and save it directly as the subscription's default method.
- This phase does not create Stripe Customers, subscriptions at Stripe, or Stripe Billing objects. It prepares reusable PaymentMethods for the existing PaymentIntent-based recurring collector.
- This phase does not alter database schemas.

## Validation

```bash
composer validate --strict
composer dump-autoload
composer test
```

No commits, pushes, tags, or releases are performed by this patch workflow.
