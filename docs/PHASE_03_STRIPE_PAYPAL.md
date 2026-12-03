# Phase 3 — Stripe and PayPal

## Scope

This patch adds two optional `PaymentGateway` adapters. Stripe uses PaymentIntents and Refunds APIs. PayPal uses OAuth 2.0, Orders v2, Payments v2 and the verify-webhook-signature endpoint. Both are disabled by default.

## Stripe operation matrix

| Method | Provider operation | Required input |
|---|---|---|
| `authorize` | `POST /v1/payment_intents` with `capture_method=manual` | `amount` or `amount_minor`, `currency` |
| `capture` | `POST /v1/payment_intents/{id}/capture` | `payment_intent_id` or `gateway_reference` |
| `cancel` | `POST /v1/payment_intents/{id}/cancel` | `payment_intent_id` or `gateway_reference` |
| `refund` | `POST /v1/refunds` | PaymentIntent ID or `charge`; optional amount |

Amounts are integer minor units at the API boundary. Decimal strings are converted without floats. Stripe signature verification parses `t` and one or more `v1` values, checks the timestamp tolerance, and uses constant-time comparison.

## PayPal operation matrix

| Method | Provider operation | Required input |
|---|---|---|
| `authorize` | Create `AUTHORIZE` order, or authorize approved order | `amount` + `currency`, or `purchase_units`; `order_id` for authorization step |
| `capture` | Capture authorization or order | `authorization_id` or `order_id` / `gateway_reference` |
| `cancel` | Void authorization | `authorization_id` |
| `refund` | Refund capture | `capture_id`; optional amount and currency |

PayPal authorization is a two-step buyer flow: create an order, redirect to its approval URL, then authorize the approved order. A redirect alone is not proof of payment. The capture reference returned by PayPal is the identifier required for refunding.

Webhook verification posts the transmission headers, configured webhook ID and decoded event to PayPal's verification endpoint. A `SUCCESS` response is required.

## Configuration

See `config/payments.php` and the Phase 3 section of the package README. Keep credentials in environment variables or a secret manager. Set sandbox credentials and test both success and failure paths before enabling live mode.

## Test

```bash
composer test
```

The tests mock all external HTTP requests. They do not move real money and do not replace provider sandbox testing.

## Safety and operational notes

- Use a stable idempotency key for every create/capture/refund operation.
- After an ambiguous timeout, retrieve the provider resource or reconcile before retrying.
- Verify webhooks before writing to the local ledger.
- Validate amount, currency, payment reference, merchant account and event type against the expected local payment.
- The gateway adapters do not automatically call `PaymentManager`; ledger transitions remain an explicit application responsibility.
- No GitHub files, branches, commits, tags or releases are changed by this patch.
