# Changelog

## Unreleased — Phase 01 Gateway Foundation
- Added configurable payment gateway resolution and runtime driver registration.
- Added a shared Laravel HTTP transport with timeouts, bearer-token support, idempotency headers, and normalized exceptions.
- Added a webhook signature verification contract and raw-body HMAC-SHA256 implementation.
- Preserved the existing payment lifecycle contract and database schema.

## [1.0.0] - 2026-11-05
- Initial release with payment records, transaction history, gateway contracts, webhook event persistence and refund amount tracking.
