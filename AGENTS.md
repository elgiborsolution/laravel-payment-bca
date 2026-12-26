# elgibor-solution/laravel-payment-bca

Outbound Laravel client for the BCA SNAP OpenAPI Virtual Account API (access token, inquiry / bill presentment, payment flag, payment status). Namespace `ESolution\BCAPayment`.

## Install

```bash
composer require elgibor-solution/laravel-payment-bca
php artisan vendor:publish --tag=bca-config   # publishes config/bca.php
```

- No migrations, no routes, no views. Nothing to migrate.
- Provider `ESolution\BCAPayment\BcaServiceProvider` is auto-discovered; config is merged under the `bca` key.
- Required env: `BCA_CLIENT_ID`, `BCA_CLIENT_SECRET`, `BCA_PRIVATE_KEY` (PEM), `BCA_CHANNEL_ID`, `BCA_PARTNER_ID`.
  Optional: `BCA_ORIGIN`, `BCA_DEBUG` (use staging base URL), `BCA_STATUS_PATH`, timeouts/retries (see Config).
- Use a shared cache store (redis/database/memcached) in production: tokens and the same-day `X-EXTERNAL-ID` check live in the app cache.

## Public API

- `ESolution\BCAPayment\Facades\Bca` (accessor `bca`) / `ESolution\BCAPayment\BcaManager` (singleton) / `ESolution\BCAPayment\Contracts\BcaClientInterface` (bound to the manager):
  - `token(): string` — B2B access token, cached per client_id + base URL.
  - `inquiry(array $payload, array $headersOverride = []): array` — bill presentment (`POST /openapi/v1.0/transfer-va/inquiry`).
  - `payment(array $payload, array $headersOverride = []): array` — payment flag (`POST /openapi/v1.0/transfer-va/payment`). Sent exactly once, never retried.
  - `paymentStatus(array $payload, array $headersOverride = []): array` — inquiry status (`status_path`, v1.0 or v2.0).
  - `withConfig(array $config): BcaClientInterface`, `withBaseUrl(string $url): BcaClientInterface` — per-call client.
  - `config(array)` / `setDefaultConfig(array)` / `setDebug(bool)` — mutate the default config of the manager.
- Payloads are BCA SNAP JSON, normalized by `src/DTO/{Inquiry,Payment,PaymentStatus}Request::from()` before sending (extra keys are kept):
  - Required fields are checked and a missing one throws `BcaException` (no HTTP call): all three `partnerServiceId` (missing, empty or whitespace-only → `partnerServiceId is required for <inquiry|payment|payment status>.`); inquiry `customerNo` (<= 18 chars), `virtualAccountNo`, `channelCode`, `amount.value`, `inquiryRequestId`; payment `customerNo` (<= 18), `virtualAccountNo`, `virtualAccountName`, `paymentRequestId`, `channelCode`, `flagAdvise` (`N`/`Y`, upper-cased), `paidAmount.value`, `totalAmount.value`; status `customerNo` (<= 18), `virtualAccountNo`, `inquiryRequestId`.
  - A non-blank `partnerServiceId` is cut to its last 8 chars and left-padded with spaces to 8 (`src/DTO/Concerns/NormalizesPartnerServiceId.php`, shared by the three DTOs).
  - Amount values are cast to string; currency defaults to `IDR`. `trxDateInit` / `trxDateTime` default to now (ISO 8601). Status `paymentRequestId` defaults to `inquiryRequestId`.
- Responses are the decoded BCA JSON array.
- Exceptions (`ESolution\BCAPayment\Exceptions\`): `BcaException` (base, `context()`), `BcaRequestException`
  (`httpStatus`, `responseCode`, `responseMessage`, `responseBody`, `retryable`, `outcomeUnknown`), `BcaSignatureException` (bad private key / signing failed).
- Header override: the optional second argument overrides request headers. A caller `X-EXTERNAL-ID` must be 1-36 digits and unused today (Asia/Jakarta), else `BcaRequestException` before anything is sent.
- Routes: none.

## Config (`config/bca.php`, key `bca`)

| Key | Meaning |
|---|---|
| `base_url` / `base_url_staging` | Production / sandbox host (`debug` selects staging) |
| `client_id`, `client_secret`, `private_key` | OAuth client, HMAC secret, RSA PEM for token signature |
| `channel_id`, `partner_id`, `origin` | Sent as `CHANNEL-ID`, `X-PARTNER-ID`, `ORIGIN` |
| `timeout`, `connect_timeout` | Outbound HTTP timeouts (seconds) |
| `retry_times`, `retry_sleep_ms` | Total attempts / backoff for token, inquiry, status, only on connection errors / HTTP 5xx (never payment) |
| `token_cache_ttl_seconds` | Token cache TTL (default 900) |
| `retry_on_codes` | BCA response codes that set `BcaRequestException::$retryable = true` on inquiry / status failures (never payment). Flag only: nothing is retried automatically on these codes |
| `debug` | Use staging base URL |
| `status_path` | `/openapi/v1.0/transfer-va/status` (default) or `/openapi/v2.0/transfer-va/status`; anything else throws |

`config/bca.php` in the package is an alias of `config/bca-openapi.php`; the published file is `config/bca.php`.

## Permissions

None. The package has no HTTP routes.

## Events

None. The package fires no events and receives no callbacks.

### Inbound callbacks, idempotency and payment completion (app responsibility)

This package only calls BCA. If your app exposes BCA-facing endpoints (BCA calling your bill presentment / payment flag), the app must:

- Verify the SNAP signature with `hash_equals` and enforce an `X-TIMESTAMP` window **before** any side effect.
- Be idempotent on the payment request id (`paymentRequestId`): store it with a unique index; a repeat is a no-op returning the original result.
- Compare the paid amount with the stored bill using bcmath (`bccomp`) before marking it paid.
- Fire the app's own "paid" event once, after commit.

### Accounting journals

There is no payment-to-accounting bridge package (company decision). Apps write their own journals in a listener on their own paid event, keyed on the payment request id (`paymentRequestId`) so a replay never posts twice.

## Testing in apps

No fake yet; use `Http::fake` for the BCA host (`https://api.klikbca.com`, or `https://devapi.klikbca.com` with `debug`):

```php
Http::fake([
    'https://api.klikbca.com/openapi/v1.0/access-token/b2b' => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
    'https://api.klikbca.com/openapi/v1.0/transfer-va/payment' => Http::response(['responseCode' => '2002500', 'responseMessage' => 'Success']),
]);
```

Use the `array` cache store in tests and `Cache::flush()` between tests (token and external-id state are cached). See `tests/TestCase.php` for a full config fixture including a test RSA key.

## Invariants (do not break)

- `payment()` is never retried automatically; its exceptions are never `retryable`. On timeout/5xx callers must check `paymentStatus()` before resending.
- Timeouts/connection errors on transactions raise `BcaRequestException` with `outcomeUnknown = true`.
- Every retry attempt gets a fresh `X-EXTERNAL-ID`; a caller id is used only for the first attempt and claimed for the day right before sending.
- Secrets (client secret, private key, token, signatures) are never logged.
- Outbound HTTP always uses `timeout` / `connect_timeout`.
- Transaction signature: HMAC-SHA512 over `METHOD:RelativeUrl:AccessToken:lower(sha256(minified_body)):Timestamp`; token signature: RSA-SHA256 over `client_id|X-TIMESTAMP`.
- Money in payloads is a string (`'10000.00'`), never a float.

## Working on this repo

- `composer install`, then `composer test` (PHPUnit + Orchestra Testbench), `composer validate --strict`, `composer audit`.
- Tests: `tests/Feature/*`, base `tests/TestCase.php`.
- CI (`.github/workflows/ci.yml`): PHP 8.3 / Laravel 12 and PHP 8.4 / Laravel 13.
- Versioning: SemVer, tags without prefix (e.g. `2.2.0`). Every change gets a `CHANGELOG.md` entry (Keep a Changelog). Breaking change = next major + README "Upgrading".
