<?php

namespace ESolution\BCAPayment\Testing;

use Closure;
use ESolution\BCAPayment\BcaManager;
use ESolution\BCAPayment\Facades\Bca;
use ESolution\BCAPayment\Support\Signature\SymmetricSignature;
use ESolution\BCAPayment\Support\ValueObjects\BcaConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Test double for the BCA SNAP API: stubs the real endpoints with Http::fake(), so the package's
 * signing, retry and error mapping really run. Never active unless a test calls BcaFake::fake().
 * Composes with the app's own Http::fake() calls (stubs are merged, only the BCA host is stubbed).
 */
final class BcaFake
{
    /** endpoint => SNAP service code (used in responseCode HTTP|service|case). */
    private const SERVICES = ['token' => '73', 'inquiry' => '24', 'payment' => '25', 'status' => '26'];

    /** @var array<string, list<int|\Throwable>> */
    private array $failures = [];

    private string $baseUrl;

    private function __construct(private array $overrides)
    {
    }

    /**
     * Fill missing bca.* credentials with generated test secrets (RSA key, client secret, ids) and stub the
     * BCA endpoints. $overrides: ['token'|'inquiry'|'payment'|'status' => array merged into the default
     * success body | Response/closure used as-is].
     */
    public static function fake(array $overrides = []): static
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            throw new \LogicException('BcaFake can only be used in tests.');
        }

        $defaults = [
            'client_id' => 'test-client-id',
            'client_secret' => Str::random(32),
            'channel_id' => '95231',
            'partner_id' => '12345',
        ];
        foreach ($defaults as $key => $value) {
            if (blank(config("bca.$key"))) {
                config(["bca.$key" => $value]);
            }
        }
        if (blank(config('bca.private_key'))) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
            config(['bca.private_key' => $pem]);
        }
        app()->forgetInstance(BcaManager::class); // singleton must pick up the test config
        Bca::clearResolvedInstance('bca');

        $fake = new self($overrides);
        $fake->baseUrl = BcaConfig::fromArray(config('bca'))->resolveBaseUrl();

        Http::fake([
            $fake->baseUrl.'/openapi/v1.0/access-token/b2b' => fn (Request $r) => $fake->respond('token', $r),
            $fake->baseUrl.'/openapi/v1.0/transfer-va/inquiry' => fn (Request $r) => $fake->respond('inquiry', $r),
            $fake->baseUrl.'/openapi/v1.0/transfer-va/payment' => fn (Request $r) => $fake->respond('payment', $r),
            $fake->baseUrl.'/openapi/v*.0/transfer-va/status' => fn (Request $r) => $fake->respond('status', $r),
        ]);

        return $fake;
    }

    /** Make the next call to $endpoint fail: an HTTP status (SNAP error body) or a ConnectionException (timeout). */
    public function failNext(string $endpoint, int|\Throwable $failure = 500): self
    {
        if (! isset(self::SERVICES[$endpoint])) {
            throw new \InvalidArgumentException("Unknown BCA endpoint [$endpoint]; use token, inquiry, payment or status.");
        }
        $this->failures[$endpoint][] = $failure;

        return $this;
    }

    /** @param  (Closure(array $body, Request $request): bool)|null  $callback */
    public function assertInquirySent(?Closure $callback = null): void
    {
        $this->assertEndpointSent('inquiry', $callback);
    }

    /** @param  (Closure(array $body, Request $request): bool)|null  $callback */
    public function assertPaymentSent(?Closure $callback = null): void
    {
        $this->assertEndpointSent('payment', $callback);
    }

    /** @param  (Closure(array $body, Request $request): bool)|null  $callback */
    public function assertStatusChecked(?Closure $callback = null): void
    {
        $this->assertEndpointSent('status', $callback);
    }

    public function assertPaymentSentTimes(int $times): void
    {
        Assert::assertSame($times, Http::recorded(fn (Request $r) => $this->endpointOf($r) === 'payment')->count(), "BCA payment flag was not sent $times time(s).");
    }

    /** No request at all reached the BCA host (other hosts are ignored). */
    public function assertNothingSent(): void
    {
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), $this->baseUrl.'/'));
    }

    private function assertEndpointSent(string $endpoint, ?Closure $callback): void
    {
        Http::assertSent(fn (Request $r) => $this->endpointOf($r) === $endpoint && ($callback === null || $callback($r->data(), $r)));
    }

    private function endpointOf(Request $r): ?string
    {
        if (! str_starts_with($r->url(), $this->baseUrl.'/')) {
            return null;
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/access-token/b2b') => 'token',
            str_ends_with($path, '/transfer-va/inquiry') => 'inquiry',
            str_ends_with($path, '/transfer-va/payment') => 'payment',
            str_ends_with($path, '/transfer-va/status') => 'status',
            default => null,
        };
    }

    private function respond(string $endpoint, Request $r)
    {
        $service = self::SERVICES[$endpoint];

        $this->failures[$endpoint] ??= [];
        if ($failure = array_shift($this->failures[$endpoint])) {
            if ($failure instanceof ConnectionException) {
                return Http::failedConnection($failure->getMessage());
            }
            if ($failure instanceof \Throwable) {
                throw $failure;
            }

            return Http::response(['responseCode' => $failure.$service.'00', 'responseMessage' => $failure >= 500 ? 'General Error' : 'Bad Request'], $failure);
        }

        // Verify the real SNAP signatures, like BCA does.
        if ($endpoint === 'token') {
            $public = openssl_pkey_get_details(openssl_pkey_get_private((string) config('bca.private_key')))['key'];
            $ok = ($r->header('X-CLIENT-KEY')[0] ?? null) === (string) config('bca.client_id') && openssl_verify($r->header('X-CLIENT-KEY')[0].'|'.$r->header('X-TIMESTAMP')[0], base64_decode($r->header('X-SIGNATURE')[0]), $public, OPENSSL_ALGO_SHA256) === 1;
        } else {
            $token = Str::after($r->header('Authorization')[0] ?? '', 'Bearer ');
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $expected = SymmetricSignature::sign((string) config('bca.client_secret'), 'POST:'.$path.':'.$token.':'.strtolower(hash('sha256', $r->body())).':'.$r->header('X-TIMESTAMP')[0]);
            $ok = hash_equals($expected, $r->header('X-SIGNATURE')[0] ?? '')
                && ($r->header('X-PARTNER-ID')[0] ?? null) === (string) config('bca.partner_id');
        }
        if (! $ok) {
            return Http::response(['responseCode' => '401'.$service.'00', 'responseMessage' => 'Unauthorized. Signature'], 401);
        }

        $override = $this->overrides[$endpoint] ?? [];
        if (! is_array($override)) {
            return $override instanceof Closure ? $override($r) : $override;
        }

        return Http::response(array_replace_recursive($this->successBody($endpoint, $r->data()), $override));
    }

    /** Success shapes per BCA SNAP VA docs; request identifiers are echoed back. */
    private function successBody(string $endpoint, array $req): array
    {
        if ($endpoint === 'token') {
            return ['responseCode' => '2007300', 'responseMessage' => 'Successful', 'accessToken' => Str::random(40), 'tokenType' => 'Bearer', 'expiresIn' => '900'];
        }

        $va = array_intersect_key($req, array_flip(['partnerServiceId', 'customerNo', 'virtualAccountNo', 'virtualAccountName', 'inquiryRequestId', 'paymentRequestId']));

        return match ($endpoint) {
            'inquiry' => ['responseCode' => '2002400', 'responseMessage' => 'Successful', 'virtualAccountData' => $va + [
                'inquiryStatus' => '00',
                'inquiryReason' => ['english' => 'Success', 'indonesia' => 'Sukses'],
                'virtualAccountName' => 'Test Customer',
                'totalAmount' => $req['amount'] ?? ['value' => '10000.00', 'currency' => 'IDR'],
                'billDetails' => [],
            ]],
            'payment' => ['responseCode' => '2002500', 'responseMessage' => 'Successful', 'virtualAccountData' => $va + [
                'paymentFlagStatus' => '00',
                'paymentFlagReason' => ['english' => 'Success', 'indonesia' => 'Sukses'],
                'paidAmount' => $req['paidAmount'] ?? null,
                'totalAmount' => $req['totalAmount'] ?? null,
                'trxDateTime' => $req['trxDateTime'] ?? null,
            ]],
            'status' => ['responseCode' => '2002600', 'responseMessage' => 'Successful', 'virtualAccountData' => $va + [
                'paymentRequestId' => $req['paymentRequestId'] ?? $req['inquiryRequestId'] ?? null,
                'paymentFlagStatus' => '00',
                'paymentFlagReason' => ['english' => 'Success', 'indonesia' => 'Sukses'],
                'paidAmount' => ['value' => '10000.00', 'currency' => 'IDR'],
                'billDetails' => [],
            ]],
        };
    }
}
