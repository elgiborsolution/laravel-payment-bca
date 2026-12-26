# Upgrade guide

## From 2.3 to 2.4

Requires PHP ^8.3 (composer keeps PHP 8.2 apps on 2.3) and `elgibor-solution/laravel-support` ^1.0 (pulled in
automatically). No config, API or behaviour change. New: `php artisan bca:install` publishes `config/bca.php`
(existing files are kept unless `--force`) and prints the next steps.

## To 2.2

- A caller-supplied `X-EXTERNAL-ID` override is no longer sanitised: a value that is not 1-36 digits, or one already
  used today, throws `BcaRequestException` before anything is sent (2.1 silently stripped non-digits). Pass digits
  only, generate a fresh id per request, and use a shared cache store if several workers send overrides.

## From 1.x to 2.0

- Requires Laravel 12 or 13 (Laravel 11 dropped: security advisories) and PHP ^8.2.
- `payment()` is no longer retried even if `retry_times` > 1, and its `BcaRequestException::$retryable` is
  always `false`. Check `paymentStatus()` before resending a payment.
- Retries for other calls now happen only on connection errors / 5xx; a final failed response is mapped to
  `BcaRequestException` (previously Laravel's `RequestException` could leak through when `retry_times` > 1).
- Transaction timeouts now throw `BcaRequestException` (`outcomeUnknown = true`) instead of `ConnectionException`.
