<?php

namespace ESolution\BCAPayment\Clients;

use Carbon\Carbon;
use ESolution\BCAPayment\Contracts\BcaClientInterface;
use ESolution\BCAPayment\DTO\InquiryRequest;
use ESolution\BCAPayment\DTO\PaymentRequest;
use ESolution\BCAPayment\DTO\PaymentStatusRequest;
use ESolution\BCAPayment\Exceptions\BcaException;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Support\ExternalId;
use ESolution\BCAPayment\Support\Http\RequestNormalizer;
use ESolution\BCAPayment\Support\Signature\SymmetricSignature;
use ESolution\BCAPayment\Support\ValueObjects\BcaConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class VaClient extends BaseClient implements BcaClientInterface
{
    public function __construct(BcaConfig $config, private OAuthClient $oauth)
    {
        parent::__construct($config);
    }

    public function withConfig(array $config): self
    {
        $merged = $this->config->merge($config);

        return new self($merged, $this->oauth->withConfig($config));
    }

    public function withBaseUrl(string $baseUrl): self
    {
        $merged = $this->config->withBaseUrl($baseUrl);

        return new self($merged, $this->oauth->withBaseUrl($baseUrl));
    }

    public function setDebug(bool $debug): self
    {
        $merged = $this->config->withDebug($debug);

        return new self($merged, $this->oauth->setDebug($debug));
    }

    public function token(): string
    {
        return $this->oauth->getAccessToken();
    }

    public function inquiry(array $payload, array $headersOverride = []): array
    {
        $body = InquiryRequest::from($payload);

        return $this->sendTransaction('POST', '/openapi/v1.0/transfer-va/inquiry', $body, $headersOverride, idempotent: true);
    }

    public function payment(array $payload, array $headersOverride = []): array
    {
        $body = PaymentRequest::from($payload);

        return $this->sendTransaction('POST', '/openapi/v1.0/transfer-va/payment', $body, $headersOverride, idempotent: false);
    }

    public function paymentStatus(array $payload, array $headersOverride = []): array
    {
        $body = PaymentStatusRequest::from($payload);

        return $this->sendTransaction('POST', $this->config->statusPath(), $body, $headersOverride, idempotent: true);
    }

    protected function sendTransaction(string $method, string $path, array $payload, array $headersOverride = [], array $query = [], bool $idempotent = false): array
    {
        $this->assertMandatoryConfig();
        $headersOverride = $this->validateExternalIdOverride($headersOverride);

        $timestamp = Carbon::now()->format('Y-m-d\TH:i:sP');
        $relativeUrl = RequestNormalizer::relativeUrl($path, $query);
        $accessToken = $this->oauth->getAccessToken();
        $bodyHash = RequestNormalizer::hashBody($payload);
        $stringToSign = sprintf('%s:%s:%s:%s:%s', strtoupper($method), $relativeUrl, $accessToken, $bodyHash, $timestamp);
        $signature = SymmetricSignature::sign((string) $this->config->clientSecret(), $stringToSign);

        $headers = $this->buildHeaders($signature, $timestamp, $accessToken, $headersOverride);

        $request = $this->http($headers, $idempotent)
            ->withBody(RequestNormalizer::minifyJson($payload), 'application/json');

        if ($idempotent) {
            // SNAP requires X-EXTERNAL-ID unique per day, so each retry attempt gets a fresh one
            // (the header is not part of the signature).
            $attempt = 0;
            $request = $request->withRequestMiddleware(function ($psr) use (&$attempt) {
                return $attempt++ === 0 ? $psr : $psr->withHeader('X-EXTERNAL-ID', ExternalId::generateNumeric36());
            });
        }

        // Reserve a caller-supplied id only now, so a token/validation failure does not burn it for the day.
        $reservation = isset($headersOverride['X-EXTERNAL-ID']) ? $this->reserveExternalId($headersOverride['X-EXTERNAL-ID']) : null;

        try {
            $response = $request->send(strtoupper($method), $this->absoluteUrl($relativeUrl));
        } catch (ConnectionException $e) {
            // The request may have reached BCA: keep the reservation.
            $this->logFailure($path, null, 'connection error', $headers['X-EXTERNAL-ID'] ?? null);

            throw new BcaRequestException(
                'BCA OpenAPI request outcome unknown (connection error/timeout). Query payment status before resending.',
                null, null, null, null, false, ['path' => $path], outcomeUnknown: true
            );
        } catch (\Throwable $e) {
            // Failed while building the request, before it left: the id is still unused.
            if ($reservation) {
                Cache::forget($reservation);
            }
            throw $e;
        }

        $body = $response->json() ?? [];
        $responseCode = $body['responseCode'] ?? null;
        $responseMessage = $body['responseMessage'] ?? ($body['errorMessage'] ?? null);
        $retryableCodes = array_map('strval', $this->config->retryOnCodes());
        // Never advertise a payment as retryable: the caller must check paymentStatus first.
        $retryable = $idempotent && $responseCode !== null && in_array((string) $responseCode, $retryableCodes, true);

        if (! $response->successful() || ($responseCode && ! str_starts_with((string) $responseCode, '200'))) {
            $this->logFailure($path, $responseCode, $responseMessage, $headers['X-EXTERNAL-ID'] ?? null);

            throw new BcaRequestException(
                $responseMessage ?? 'BCA OpenAPI request failed.',
                $response->status(),
                $responseCode,
                $responseMessage,
                $body,
                $retryable,
                ['path' => $path],
                // A 5xx on the payment flag may still have been booked by BCA: query status, do not resend.
                outcomeUnknown: ! $idempotent && $response->serverError()
            );
        }

        return $body ?? [];
    }

    protected function buildHeaders(string $signature, string $timestamp, string $accessToken, array $overrides): array
    {
        $externalId = $overrides['X-EXTERNAL-ID'] ?? ExternalId::generateNumeric36();
        unset($overrides['X-EXTERNAL-ID']);
        $headers = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Content-Type' => 'application/json',
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => $signature,
            'X-EXTERNAL-ID' => $externalId,
            'CHANNEL-ID' => $overrides['CHANNEL-ID'] ?? $this->config->channelId(),
            'X-PARTNER-ID' => $overrides['X-PARTNER-ID'] ?? $this->config->partnerId(),
        ];

        $origin = $overrides['ORIGIN'] ?? $this->config->origin();
        if (! empty($origin)) {
            $headers['ORIGIN'] = $origin;
        }

        foreach ($overrides as $key => $value) {
            if (strtoupper((string) $key) === 'QUERY') {
                continue;
            }
            $headers[$key] = $value;
        }

        if (empty($headers['CHANNEL-ID']) || empty($headers['X-PARTNER-ID'])) {
            throw new BcaException('CHANNEL-ID and X-PARTNER-ID are required headers.');
        }

        return $headers;
    }

    /**
     * Validates a caller-supplied X-EXTERNAL-ID (any header-name case) before anything is sent.
     * SNAP: numeric string, max 36 chars, unique in the same day. Returns overrides with one canonical key.
     */
    protected function validateExternalIdOverride(array $overrides): array
    {
        $id = null;
        foreach ($overrides as $key => $value) {
            if (strtoupper((string) $key) === 'X-EXTERNAL-ID') {
                $id = $value;
                unset($overrides[$key]);
            }
        }
        if ($id === null) {
            return $overrides;
        }

        if (! is_string($id) || ! preg_match('/^\d{1,36}$/D', $id)) {
            throw new BcaRequestException('Invalid X-EXTERNAL-ID override: must be a numeric string of 1-36 digits.');
        }

        return $overrides + ['X-EXTERNAL-ID' => $id];
    }

    /** Claims the id for today (Asia/Jakarta) in the app cache; returns the cache key. */
    protected function reserveExternalId(string $id): string
    {
        $store = config('cache.stores.'.config('cache.default').'.driver');
        if (app()->isProduction() && in_array($store, ['array', 'file'], true)) {
            Log::warning('BCA X-EXTERNAL-ID same-day check uses a non-shared cache store; use redis/database/memcached across workers.', ['store' => $store]);
        }

        $day = Carbon::now('Asia/Jakarta');
        $key = sprintf('bca:openapi:external-id:%s:%s:%s', $this->config->partnerId(), $day->format('Ymd'), $id);
        if (! Cache::add($key, true, $day->copy()->endOfDay())) {
            throw new BcaRequestException('Invalid X-EXTERNAL-ID override: already used today (SNAP requires it unique per day).');
        }

        return $key;
    }

    protected function assertMandatoryConfig(): void
    {
        if (! $this->config->clientSecret()) {
            throw new BcaException('client_secret is required for symmetric signature.');
        }

        if (! $this->config->channelId() || ! $this->config->partnerId()) {
            throw new BcaException('channel_id and partner_id are required.');
        }
    }

    protected function logFailure(string $path, ?string $responseCode, ?string $responseMessage, ?string $externalId): void
    {
        Log::warning('BCA OpenAPI request failed', [
            'path' => $path,
            'response_code' => $responseCode,
            'response_message' => $responseMessage,
            'external_id' => $externalId,
        ]);
    }
}
