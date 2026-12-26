# Laravel BCA OpenAPI VA Client

Laravel 12/13 / PHP 8.2+ package for **BCA OpenAPI Virtual Account** (bill presentment + payment flag + optional payment status). Namespace: `ESolution\BCAPayment`.

See [AGENTS.md](AGENTS.md) for a compact API / invariants reference.

## Installation

```bash
composer require elgibor-solution/laravel-payment-bca
php artisan vendor:publish --provider="ESolution\\BCAPayment\\BcaServiceProvider" --tag=bca-config
```

## Configuration

Config lives at `config/bca.php` (aliased to `config/bca-openapi.php`). Keys:

- `base_url` (prod) / `base_url_staging` (sandbox) — defaults: `https://api.klikbca.com` / `https://devapi.klikbca.com`
- `client_id`, `client_secret`, `private_key` (PEM)
- `channel_id`, `partner_id`, optional `origin`
- `timeout`, `connect_timeout`, `retry_times` (total attempts), `retry_sleep_ms` — retries apply only to token, inquiry and payment-status calls, never to payment
- `token_cache_ttl_seconds` (default 900), `retry_on_codes` (default `5002600,5002601,5042600`: marks a failed inquiry/status `BcaRequestException` as `retryable`, no automatic retry; BCA documents `5002601` "Please retry the process again" and `5042600` Timeout for Inquiry Status)
- `debug` toggles staging base URL

Environment example:

```env
BCA_BASE_URL=https://api.klikbca.com
BCA_BASE_URL_STAGING=https://devapi.klikbca.com
BCA_CLIENT_ID=your_client_id
BCA_CLIENT_SECRET=your_symmetric_secret
BCA_PRIVATE_KEY="-----BEGIN PRIVATE KEY-----..."
BCA_CHANNEL_ID=95231
BCA_PARTNER_ID=12345
BCA_ORIGIN=https://merchant.example
BCA_DEBUG=false
```

### Runtime config

- Override defaults globally: `Bca::config([...])` or `Bca::setDefaultConfig([...])`.
- Per-call overrides: `Bca::withConfig([...])` or `Bca::withBaseUrl($url)` returning a client instance.
- Debug staging per call: `Bca::withConfig(['debug' => true])`.

## Usage

```php
use ESolution\BCAPayment\Facades\Bca;

// Access token (cached per client_id + base URL)
$token = Bca::token();

// Inquiry (Bill Presentment)
$inquiry = Bca::withConfig(['debug' => true])->inquiry([
    'partnerServiceId' => '123',
    'customerNo' => '987654',
    'virtualAccountNo' => '123987654',
    'trxDateInit' => now()->toIso8601String(),
    'channelCode' => '6011',
    'amount' => ['value' => '10000', 'currency' => 'IDR'],
    'inquiryRequestId' => 'REQ-1',
]);

// Payment Flag
$payment = Bca::payment([
    'partnerServiceId' => '123',
    'customerNo' => '987654',
    'virtualAccountNo' => '123987654',
    'virtualAccountName' => 'John Doe',
    'paymentRequestId' => 'PAY-1', // should match inquiryRequestId when retrying
    'channelCode' => '6011',
    'paidAmount' => ['value' => '10000', 'currency' => 'IDR'],
    'totalAmount' => ['value' => '10000', 'currency' => 'IDR'],
    'trxDateTime' => now()->toIso8601String(),
    'flagAdvise' => 'N', // N=new, Y=retry
]);

// Payment Status (optional)
$status = Bca::paymentStatus([
    'partnerServiceId' => '123',
    'customerNo' => '987654',
    'virtualAccountNo' => '123987654',
    'inquiryRequestId' => 'REQ-1',
    'paymentRequestId' => 'PAY-1',
]);
```

All transaction calls accept an optional second argument to override headers (e.g. provide your own `X-EXTERNAL-ID`). A caller-supplied `X-EXTERNAL-ID` must be a numeric string of 1-36 digits and not reused the same day (Asia/Jakarta, tracked in the app cache); anything else throws `BcaRequestException` before any request is sent. The same-day check is only as wide as your cache store: use a shared store (Redis, database, memcached) when several workers or servers send payments. With `array`/`file` in production a warning is logged. The package auto-generates a numeric `X-EXTERNAL-ID` (<=36 chars), and always sends `CHANNEL-ID`, `X-PARTNER-ID`, and optional `ORIGIN`.

## Endpoints (fixed)

- Token: `POST /openapi/v1.0/access-token/b2b`
- Inquiry: `POST /openapi/v1.0/transfer-va/inquiry`
- Payment: `POST /openapi/v1.0/transfer-va/payment`
- Payment Status: `POST /openapi/v1.0/transfer-va/status` (or v2.0, see `BCA_STATUS_PATH`)

## Signatures (overview)

- **Token (asymmetric RSA SHA256):** String to sign = `client_id|X-TIMESTAMP`. Headers: `X-TIMESTAMP`, `X-CLIENT-KEY`, `X-SIGNATURE`.
- **Transactions (HMAC SHA-512):**
  - String to sign = `HTTPMethod:RelativeUrl:AccessToken:lowercase(sha256(minified_body)):Timestamp`
  - `RelativeUrl` starts with `/` and includes sorted query params.
  - Body is JSON-minified; empty body => empty string hashed.
  - Header set includes `Authorization: Bearer {token}`, `X-TIMESTAMP`, `X-SIGNATURE`, `X-EXTERNAL-ID`, `CHANNEL-ID`, `X-PARTNER-ID`, optional `ORIGIN`.

## Notes

- Bill Presentment (Inquiry) and Payment Flag must be used together; Payment Status is optional and marks codes `5002600`, `5002601`, `5042600` as retryable by default.
- Tokens are cached using `client_id` + base URL hash with a safety buffer to avoid near-expiry calls.
- HTTP client uses Laravel `Http` with configurable timeouts; secrets are never logged.

## Security

- **No automatic retry of payments.** `payment()` is sent exactly once. Only token, `inquiry()` and
  `paymentStatus()` are retried, and only on connection errors or HTTP 5xx (up to `retry_times` attempts).
  A failed payment is never flagged `retryable`; on a timeout or 5xx call `paymentStatus()` with the same
  `paymentRequestId` before deciding to resend.
- A connection error or timeout, or an HTTP 5xx on `payment()`, raises `BcaRequestException` with
  `outcomeUnknown = true`: the request may have reached BCA. Query `paymentStatus()`; do not resend the payment blindly.
- SNAP requires `X-EXTERNAL-ID` to be unique per day, so every retry attempt of inquiry/status gets a
  fresh generated `X-EXTERNAL-ID` (a caller-supplied one is used for the first attempt only).
  Source: BCA developer docs, SNAP Virtual Account Inquiry Status (https://developer.bca.co.id/en/Dokumentasi):
  `X-EXTERNAL-ID` = "Numeric String reference number that should be unique in the same day"; a reuse is
  rejected with `409 4092600 Conflict` "Cannot use same X-EXTERNAL-ID in the same day". The same page notes
  "Payment status result is available only if the payment flag transaction has been made", which is why a
  timed-out payment must be checked with `paymentStatus()` instead of resent.
- Inquiry Status version: BCA enables `/openapi/v1.0/transfer-va/status` or `/openapi/v2.0/transfer-va/status` per partnership (current BCA docs list v2.0). Set `BCA_STATUS_PATH` (config `bca.status_path`) to the one in your BCA onboarding letter; default is v1.0. Any other value is rejected.
- Outbound calls always use `timeout` / `connect_timeout`. A connection error or timeout on the token call raises
  `BcaRequestException` with `retryable = true` (no transaction was sent).
- Logs contain only path, response code/message, external id and client id — never the client secret,
  private key, access token or signatures.
- This package has **no HTTP routes** (no app-facing endpoints, no permissions, no inbound callbacks).
  If your app exposes BCA-facing endpoints (e.g. bill presentment / payment flag called by BCA), verify the
  SNAP signature with `hash_equals`, enforce an `X-TIMESTAMP` window, make the handler idempotent on
  `paymentRequestId`, and compare the amount with the stored bill (bcmath) before marking it paid.

## Upgrading

### To 2.2

- A caller-supplied `X-EXTERNAL-ID` override is no longer sanitised: a value that is not 1-36 digits, or one already
  used today, throws `BcaRequestException` before anything is sent (2.1 silently stripped non-digits). Pass digits
  only, generate a fresh id per request, and use a shared cache store if several workers send overrides.

### 1.x → 2.0

- Requires Laravel 12 or 13 (Laravel 11 dropped: security advisories) and PHP ^8.2.
- `payment()` is no longer retried even if `retry_times` > 1, and its `BcaRequestException::$retryable` is
  always `false`. Check `paymentStatus()` before resending a payment.
- Retries for other calls now happen only on connection errors / 5xx; a final failed response is mapped to
  `BcaRequestException` (previously Laravel's `RequestException` could leak through when `retry_times` > 1).
- Transaction timeouts now throw `BcaRequestException` (`outcomeUnknown = true`) instead of `ConnectionException`.

## Testing

### In your app

`BcaFake` stubs the BCA endpoints with `Http::fake()` (signatures are verified, package code really runs):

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

Other helpers: `assertInquirySent()`, `assertStatusChecked()`, `assertPaymentSentTimes(1)`, `assertNothingSent()`;
`BcaFake::fake(['payment' => ['virtualAccountData' => ['paymentFlagStatus' => '01']]])` overrides a response.
Call `BcaFake::fake()` once per test, before any catch-all `Http::fake()` of your own (an earlier catch-all wins).
Only the configured base URL is stubbed (not `withBaseUrl()` hosts): add `Http::preventStrayRequests()`.
`fake()` throws outside the `testing` environment. Use the `array` cache store in tests. See AGENTS.md "Testing in apps" for details.

### This package

Run the feature tests with Orchestra Testbench:

```bash
composer test
```
