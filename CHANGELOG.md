# Changelog

## Unreleased — Phase 01 Gateway Foundation
- Added configurable payment gateway resolution and runtime driver registration.
- Added a shared Laravel HTTP transport with timeouts, bearer-token support, idempotency headers, and normalized exceptions.
- Added a webhook signature verification contract and raw-body HMAC-SHA256 implementation.
- Preserved the existing payment lifecycle contract and database schema.

## [1.0.0] - 2026-11-05
- Initial release with payment records, transaction history, gateway contracts, webhook event persistence and refund amount tracking.

## Unreleased — Phase 2

- Added Safepay tracker-based payment, capture, void, refund, provider-action and SHA-512 webhook verification support.
- Added Premier PayFast API v2.3 tokenized transaction, capture, void, refund, status and HMAC-SHA256 request signing support.
- Added opt-in gateway configuration and provider integration tests.

## Unreleased — Phase 3

- Added Stripe PaymentIntents authorization, capture, cancellation and refund operations.
- Added Stripe timestamped webhook signature verification with replay-window tolerance.
- Added PayPal OAuth 2.0, Orders v2 authorization, Payments v2 capture, void and refund operations.
- Added PayPal server-side webhook verification through the official verification endpoint.
- Added opt-in Stripe and PayPal configuration and mocked HTTP / signature tests.
