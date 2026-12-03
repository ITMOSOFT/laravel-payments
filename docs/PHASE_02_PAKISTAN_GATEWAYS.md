# Phase 2 — Safepay and Premier PayFast

This patch adds two provider adapters to the Phase 1 gateway registry. It does not change the payment ledger schema or `PaymentGateway` contract.

## Prerequisite and overlay

1. Apply the Phase 1 gateway-foundation patch first.
2. Extract this ZIP into the directory containing your `laravel-payments` package so the `laravel-payments/` folder overlays the existing package.
3. Review the merged `config/payments.php`, `PaymentsServiceProvider.php`, and `GatewayHttpClient.php` files before running tests.

## Safepay

Official references:

- API reference: https://apidocs.getsafepay.com/
- Webhook HMAC verification: https://safepay.alihamas.pk/docs/developers/webhooks/verify-hmac-signatures
- Tracker/payment actions: https://safepay.alihamas.pk/docs/payments/concepts/payment-actions
- Capture: https://safepay.alihamas.pk/docs/payments/modify-payments/capture
- Refund: https://safepay.alihamas.pk/docs/payments/modify-payments/refund
- Void: https://safepay.alihamas.pk/docs/payments/modify-payments/void

### Configuration

```dotenv
ITMOSOFT_PAYMENTS_SAFEPAY_ENABLED=true
SAFEPAY_BASE_URL=https://sandbox.api.getsafepay.com
SAFEPAY_API_KEY=sec_your_server_api_key
SAFEPAY_WEBHOOK_SECRET=your_endpoint_hmac_secret
SAFEPAY_INTENT=CYBERSOURCE
```

Use `https://api.getsafepay.com` for production after completing Safepay onboarding. The live and sandbox webhook HMAC secrets are different.

### Create a tracker

```php
$gateway = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)->driver('safepay');

$result = $gateway->authorize([
    // PKR has two minor-unit digits: Rs 100.00 = 10000.
    'amount_minor' => 10000,
    'currency' => 'PKR',
    'entry_mode' => 'raw',
    'metadata' => ['order_id' => 'ORDER-1001'],
    'idempotency_key' => 'checkout-ORDER-1001',
]);

$trackerToken = $result->gatewayReference;
$nextActions = $result->data['tracker']['next_actions'] ?? [];
```

Safepay uses a tracker state machine. The adapter intentionally returns `next_actions` instead of attempting to infer every card/wallet/3DS-specific action body. Execute an action using the exact provider-documented body:

```php
$actionResponse = $gateway->processAction([
    'tracker' => $trackerToken,
    'action_payload' => $providerActionBody,
]);
```

The caller must follow the returned tracker `next_actions` until the provider indicates completion, and must complete any customer-facing authentication. Do not mark a local payment captured merely because tracker creation succeeded. Confirm the final provider state/webhook first.

For manual capture, Safepay documents `POST /order/payments/v3/{tracker}` with an empty JSON object. The shared Phase 1 transport now encodes an empty payload as `{}` for this operation:

```php
$result = $gateway->capture(['tracker' => $trackerToken]);
```

Refunds use minor units:

```php
$result = $gateway->refund([
    'tracker' => $trackerToken,
    'amount_minor' => 2500,
    'currency' => 'PKR',
]);
```

Void defaults to `VOID_PAYMENT`; use `VOID_CAPTURE` or `VOID_REFUND` only when the corresponding provider token/state is known:

```php
$result = $gateway->cancel([
    'tracker' => $trackerToken,
    'void_kind' => 'VOID_PAYMENT',
]);
```

Safepay webhook verification uses SHA-512 HMAC over the exact raw JSON request body and the `X-SFPY-SIGNATURE` header:

```php
$valid = app(\ItmoSoft\Payments\Services\SafepayWebhookVerifier::class)->verify(
    $request->getContent(),
    (string) $request->header('X-SFPY-SIGNATURE'),
    (string) config('itmosoft-payments.gateways.safepay.webhook_secret'),
);
```

Persist the raw event idempotently before acknowledging it. Apply order/payment business logic after acknowledging the event, as recommended by Safepay.

## Premier PayFast

Official references:

- Developer API v2.3: https://premierpayfast.com/developers/
- Authentication, tokenized transactions, status, capture, void, refunds and HMAC field order are documented in the API reference and Security section.

### Configuration

```dotenv
ITMOSOFT_PAYMENTS_PREMIER_PAYFAST_ENABLED=true
PREMIER_PAYFAST_BASE_URL=https://the-api-host-issued-to-your-merchant
PREMIER_PAYFAST_MERCHANT_ID=your_merchant_id
PREMIER_PAYFAST_SECURED_KEY=your_secured_key
PREMIER_PAYFAST_CUSTOMER_IP=203.0.113.10
```

The public developer guide describes the API routes but does not provide a definitive API host in its reference text. Do not use the docs website host as the API host. Set the sandbox/production host supplied during merchant onboarding.

### One-time tokenized checkout

First call obtains a bearer token, then creates a temporary instrument token using `/transaction/token`:

```php
$gateway = app(\ItmoSoft\Payments\Services\PaymentGatewayManager::class)->driver('premier_payfast');

$init = $gateway->authorize([
    'customer_ip' => request()->ip(),
    'merchant_user_id' => (string) $customer->getKey(),
    'user_mobile_number' => '03001234567',
    'basket_id' => 'ORDER-1001',
    'amount' => '100.00', // decimal string; floats are rejected
    'account_type' => 'CARD',
    'card_number' => $cardNumber,
    'expiry_month' => '12',
    'expiry_year' => '30',
    'cvv' => $cvv,
    'data_3ds_pagemode' => 'SIMPLE',
    'data_3ds_callback_url' => route('payments.payfast.3ds-callback'),
]);

$temporaryInstrumentToken = $init->data['instrument_token'] ?? null;
$transactionId = $init->data['transaction_id'] ?? null;
```

The provider response may require OTP or 3-D Secure. Complete the customer authentication, then submit the temporary `instrument_token` and the required OTP/3DS response values:

```php
$completion = $gateway->authorize([
    'customer_ip' => request()->ip(),
    'merchant_user_id' => (string) $customer->getKey(),
    'user_mobile_number' => '03001234567',
    'basket_id' => 'ORDER-1001',
    'amount' => '100.00',
    'instrument_token' => $temporaryInstrumentToken,
    'transaction_id' => $transactionId,
    'otp' => $otp,
    // Include eci, data_3ds_secureid and data_3ds_pares when returned/required.
]);
```

`authorize()` returns `pending` when the provider indicates OTP/3DS or a transaction id without a definitive success code. Verify the final state using `status($transactionId, ['customer_ip' => request()->ip()])` before marking the local payment captured.

### Capture, void, and refund

```php
$gateway->capture(['transaction_id' => $transactionId, 'customer_ip' => request()->ip()]);
$gateway->cancel(['transaction_id' => $transactionId, 'customer_ip' => request()->ip()]);
$gateway->refund([
    'transaction_id' => $transactionId,
    'amount' => '100.00',
    'refund_reason' => 'Customer request',
    'customer_ip' => request()->ip(),
]);
```

The provider's API docs specify `00` and `79` as successful response codes, `001` as pending, and `803`/`804`/`805`/`850`/`851` as OTP-flow statuses that must not be treated as settled payments. Treat ambiguous responses as pending and reconcile through transaction status lookup. The adapter does not infer success from a redirect or browser callback.

### Security and PCI

- PayFast documents `secured_hash` as HMAC-SHA256 over endpoint-specific fields concatenated with `+`, using the ASCII secured key. The adapter implements the documented field order for `/transaction/token` and `/transaction/tokenized`.
- The documented `/transaction/token` endpoint accepts card/account instrument fields. This means the merchant application may handle sensitive payment data. Do not persist or log PAN, CVV, OTP, or raw instrument payloads. Confirm PCI obligations with your acquirer and use an approved secure collection/tokenization approach.
- No PayFast webhook signature format was specified in the reviewed API reference. This patch does not invent one or claim webhook verification support. Use authenticated status lookup/reconciliation unless PayFast provides a separate signed notification specification for your merchant account.

## Test and apply

Run from the package root after overlaying the patch:

```bash
composer validate --strict
composer dump-autoload
composer test
```

The included tests cover Safepay SHA-512 verification, Safepay tracker creation/minor-unit validation, PayFast HMAC signing, and a mocked PayFast OTP initiation. They do not perform live transactions and do not prove production merchant credentials or provider account configuration.
