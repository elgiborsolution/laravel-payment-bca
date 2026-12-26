# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [2.4.0] - 2026-12-26

### Added
- `php artisan bca:install` publishes `config/bca.php` (kept unless `--force`) and prints the next steps.
- `UPGRADE.md` (upgrade notes moved out of the README), PHPStan level 5 (baseline), money lint, README lint,
  dependabot, CODEOWNERS; CI runs PHP 8.3/8.4 × Laravel 12/13.

### Changed
- Requires PHP ^8.3 (PHP 8.2 apps stay on 2.3) and `elgibor-solution/laravel-support` ^1.1.

## [2.3.0] - 2026-12-26

### Added
- `ESolution\BCAPayment\Testing\BcaFake`: test double for apps. `BcaFake::fake()` fills missing `bca.*` credentials
  with generated test secrets and stubs the BCA token, inquiry, payment and status endpoints with `Http::fake()`
  (SNAP success shapes, request ids echoed), verifying the real RSA token signature and HMAC transaction signature.
  `failNext($endpoint, $status|ConnectionException)` queues failures; `assertInquirySent()`, `assertPaymentSent()`,
  `assertStatusChecked()`, `assertPaymentSentTimes()`, `assertNothingSent()`. Never active unless called; throws
  `LogicException` outside the `testing` environment. Also checks `X-CLIENT-KEY` (token) and `X-PARTNER-ID` (transactions).

### Changed
- An HTTP 5xx response to `payment()` now sets `BcaRequestException::$outcomeUnknown = true` (BCA may have booked
  it; query `paymentStatus()` before resending). Previously only connection errors/timeouts set it.

## [2.2.2] - 2026-12-26

### Fixed
- A missing, empty or whitespace-only `partnerServiceId` is now rejected with `BcaException`
  (`partnerServiceId is required for inquiry|payment|payment status.`) before any HTTP call. Previously it was
  padded to 8 spaces before the required check, so the check never fired and the request was sent to BCA.
  Valid ids are normalized exactly as before (last 8 chars, left-padded with spaces). The three DTOs now share
  one `DTO\Concerns\NormalizesPartnerServiceId` trait.

## [2.2.1] - 2026-12-26

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt`: package reference for developers and AI agents (API, config, invariants,
  app responsibilities for callbacks and accounting journals). Docs only, no code change.

## [2.2.0] - 2026-12-26

### Changed
- **Behaviour change:** an invalid `X-EXTERNAL-ID` override now throws instead of being silently stripped to
  its digits. See README "Upgrading → To 2.2".

### Fixed
- A caller-supplied `X-EXTERNAL-ID` header override was sent without validation. It must now be a numeric
  string of 1-36 digits, not reused the same day (in any header-name case); otherwise `BcaRequestException`
  is thrown before any request (token or transaction) is sent. The id is claimed for the day only right before the
  transaction request is sent, so a token failure does not burn it; it stays claimed when the outcome is unknown.
  A warning is logged in production when the cache store is `array`/`file` (same-day check not shared across workers).
- A connection error or timeout on the access-token call escaped as a raw `ConnectionException`; it now raises
  `BcaRequestException` with `retryable = true`.

## [2.1.0] - 2026-12-25

### Added
- `status_path` config (`BCA_STATUS_PATH`): choose the Inquiry Status version BCA enabled for you, `/openapi/v1.0/transfer-va/status` (default) or `/openapi/v2.0/transfer-va/status`. Other values are rejected.

## [2.0.0] - 2026-12-25

### Security
- `payment()` (payment flag) is never retried automatically, so a timeout or 5xx can no longer post the
  same payment twice; its exceptions are never flagged `retryable`.
- Token, inquiry and payment-status calls are retried only on connection errors / HTTP 5xx, each attempt
  with a fresh `X-EXTERNAL-ID`.
- Connection errors/timeouts on transaction calls raise `BcaRequestException` with `outcomeUnknown = true`
  (previously a raw `ConnectionException`).

### Fixed
- Default `retry_on_codes` adds BCA's documented retryable Inquiry Status codes `5002601` and `5042600`.
- With `retry_times` > 1 a final failed response raised Laravel's `RequestException` instead of
  `BcaRequestException`.

### Added
- Retry-policy tests; GitHub Actions CI (PHP 8.3/8.4, Laravel 12/13).
- README Security and Upgrading sections.

### Changed
- Requires PHP `^8.2` and Laravel 12 or 13 (Laravel 11 dropped: security advisories).
