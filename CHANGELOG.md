# Changelog

All notable changes to `itmosoft/laravel-payments` are documented in this file.

## [Unreleased]

### Fixed
- Defer `PaymentCaptured` and `PaymentFailed` dispatch until the outermost database transaction commits.
- Prevent capture/failure listeners from running when an enclosing transaction rolls back.

### Tests
- Add regression coverage for capture event dispatch after outer transaction commit.
- Add regression coverage for capture event suppression after outer transaction rollback.
- Add regression coverage for failure event suppression after outer transaction rollback.

## [1.3.0] - 2026-12-07

### Added
- Stripe SetupIntent creation, retrieval and cancellation operations.
- Stripe PaymentMethod listing, retrieval and detachment operations.
- Stripe off-session PaymentIntent capture-method validation.

### Improved
- Preserve manual capture as the default for ordinary Stripe PaymentIntents.
- Default off-session Stripe collection to automatic capture.
- Reject manual capture for off-session collection and validate capture-method values.
- Add focused Stripe SetupIntent and saved-payment-method adapter tests.

## [1.2.0] - 2026-12-03

### Added
- Introduce the `PaymentGatewayResolver` contract to allow applications and other packages to resolve payment gateways through an abstraction.
- Bind `PaymentGatewayResolver` to `PaymentGatewayManager` through the service provider.
- Add Stripe off-session PaymentIntent support for recurring subscription payments.
- Add configurable Stripe capture methods.

### Improved
- Preserve manual capture as the default Stripe behavior.
- Require automatic capture for off-session Stripe payments.
- Validate the `off_session` flag and capture method.
- Improve compatibility with subscription billing integrations.

## [1.1.0] - Previously released

### Added
- Configurable payment gateway resolution and runtime driver registration.
- Shared Laravel HTTP transport with timeouts, bearer-token support, idempotency headers and normalized exceptions.
- Generic webhook signature verification contract and HMAC-SHA256 implementation.
- Safepay tracker-based payment, capture, void, refund and SHA-512 webhook verification support.
- Premier PayFast tokenized transaction, capture, void, refund, status and HMAC-SHA256 request signing support.
- Stripe PaymentIntents authorization, capture, cancellation, refund and timestamped webhook verification.
- PayPal OAuth 2.0, Orders v2 authorization, Payments v2 capture, void, refund and server-side webhook verification.
- Provider integration tests and configuration.

## [1.0.0] - 2026-11-05

### Added
- Initial payment records and transaction history.
- Payment gateway contracts and normalized gateway result DTO.
- Webhook event persistence and refund amount tracking.
