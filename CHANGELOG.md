# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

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
