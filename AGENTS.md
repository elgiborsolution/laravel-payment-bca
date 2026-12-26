# elgibor-solution/laravel-payment-bca

Outbound Laravel client for the BCA SNAP OpenAPI Virtual Account API (access token, inquiry / bill presentment, payment flag, payment status). Namespace `ESolution\BCAPayment`.

## Install

```bash
composer require elgibor-solution/laravel-payment-bca
php artisan bca:install   # publishes config/bca.php (tag bca-config); --force overwrites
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

`ESolution\BCAPayment\Testing\BcaFake` (in `src/`, never active unless a test calls it):

- `BcaFake::fake(array $overrides = []): static` — fills blank `bca.client_id|client_secret|private_key|channel_id|partner_id`
  with generated test values (existing values kept), rebuilds the `BcaManager` singleton, and stubs
  `{base_url}/openapi/v1.0/access-token/b2b`, `/transfer-va/inquiry`, `/transfer-va/payment`, `/openapi/v*.0/transfer-va/status`
  via `Http::fake()` (merged with the app's own stubs; base URL resolved from config, so `withBaseUrl()`/runtime hosts are not stubbed:
  call `Http::preventStrayRequests()` so such a call fails instead of hitting the network). Throws `LogicException` outside the `testing` environment.
  It verifies the RSA token signature + `X-CLIENT-KEY` = `bca.client_id`, and the HMAC transaction signature + `X-PARTNER-ID` = `bca.partner_id` (mismatch → 401 `401<svc>00`) and returns SNAP
  success bodies (`2007300` token, `2002400` inquiry, `2002500` payment, `2002600` status, `virtualAccountData` echoing request ids).
  `$overrides[endpoint]`: array merged into the success body, or a Response/closure used as-is (endpoints: `token`, `inquiry`, `payment`, `status`).
- `failNext(string $endpoint, int|\Throwable $failure = 500): self` — next call returns that HTTP status with a SNAP error body
  (`<status><svc>00`), or a connection failure for a `ConnectionException`.
- Assertions: `assertInquirySent(?Closure $fn)`, `assertPaymentSent(?Closure $fn)`, `assertStatusChecked(?Closure $fn)`
  (`$fn(array $body, Request $request): bool`), `assertPaymentSentTimes(int $n)`, `assertNothingSent()` (BCA host only).

```php
use ESolution\BCAPayment\Facades\Bca;
use ESolution\BCAPayment\Testing\BcaFake;

public function test_checkout_flags_bca_payment(): void
{
    $bca = BcaFake::fake();                       // stubs the configured BCA host, fills test credentials
    $this->postJson('/checkout/42/pay')->assertOk(); // your code calls Bca::payment([...])
    $bca->assertPaymentSent(fn (array $body) => $body['paidAmount']['value'] === '10000.00');

    $bca->failNext('payment', 504);               // or new ConnectionException('timeout')
    // Bca::payment() now throws BcaRequestException with outcomeUnknown = true
}
```

Call `fake()` once per test and before any catch-all `Http::fake()` / `Http::fake(['*' => ...])` of your own: stubs are matched first-registered-first, so an earlier catch-all answers the BCA calls instead of the fake. Queue failures on the returned instance.
Use the `array` cache store in tests and `Cache::flush()` between tests (token and external-id state are cached).
No callback builder: the package has no inbound routes.

## Invariants (do not break)

- `payment()` is never retried automatically; its exceptions are never `retryable`. On timeout/5xx callers must check `paymentStatus()` before resending.
- Timeouts/connection errors on transactions, and HTTP 5xx on `payment()`, raise `BcaRequestException` with `outcomeUnknown = true`.
- Every retry attempt gets a fresh `X-EXTERNAL-ID`; a caller id is used only for the first attempt and claimed for the day right before sending.
- Secrets (client secret, private key, token, signatures) are never logged.
- Outbound HTTP always uses `timeout` / `connect_timeout`.
- Transaction signature: HMAC-SHA512 over `METHOD:RelativeUrl:AccessToken:lower(sha256(minified_body)):Timestamp`; token signature: RSA-SHA256 over `client_id|X-TIMESTAMP`.
- Money in payloads is a string (`'10000.00'`), never a float.

## Working on this repo

- `composer install`, then `composer test` (PHPUnit + Orchestra Testbench), `composer validate --strict`, `composer audit`,
  `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings instead of baselining),
  `vendor/bin/esol-lint readme README.md`, `vendor/bin/esol-lint money src` (from `elgibor-solution/laravel-support`).
- Tests: `tests/Feature/*`, base `tests/TestCase.php`. `tests/Feature/BcaFakeTest.php` exercises `BcaFake` (keep it green when changing clients).
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13; PHPStan and both lints run in the 8.4/13 cell.
- Versioning: SemVer, tags without prefix (e.g. `2.2.0`). Every change gets a `CHANGELOG.md` entry (Keep a Changelog). Breaking change = next major + `UPGRADE.md` section.
