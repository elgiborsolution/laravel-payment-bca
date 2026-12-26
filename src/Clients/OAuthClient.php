<?php

namespace ESolution\BCAPayment\Clients;

use Carbon\Carbon;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Support\Signature\AsymmetricSignature;
use ESolution\BCAPayment\Support\ValueObjects\BcaConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class OAuthClient extends BaseClient
{
    public function withConfig(array $config): self
    {
        return new self($this->config->merge($config));
    }

    public function withBaseUrl(string $baseUrl): self
    {
        return new self($this->config->withBaseUrl($baseUrl));
    }

    public function setDebug(bool $debug): self
    {
        return new self($this->config->withDebug($debug));
    }

    public function getAccessToken(): string
    {
        if (! $this->config->clientId() || ! $this->config->privateKey()) {
            throw new BcaRequestException('client_id and private_key are required to request an access token.');
        }

        $cacheKey = sprintf(
            'bca:openapi:token:%s:%s',
            $this->config->clientId(),
            md5($this->baseUrl())
        );

        $cached = Cache::get($cacheKey);
        if ($cached && isset($cached['token'], $cached['expires_at'])) {
            $expiresAt = Carbon::parse($cached['expires_at']);
            if ($expiresAt->greaterThan(Carbon::now()->addSeconds(20))) {
                return $cached['token'];
            }
        }

        $timestamp = Carbon::now()->format('Y-m-d\TH:i:sP');
        $stringToSign = $this->config->clientId() . '|' . $timestamp;
        $signature = AsymmetricSignature::sign((string) $this->config->privateKey(), $stringToSign);

        try {
            $response = $this->http([
                'X-TIMESTAMP' => $timestamp,
                'X-CLIENT-KEY' => $this->config->clientId(),
                'X-SIGNATURE' => $signature,
                'Content-Type' => 'application/json',
            ], idempotent: true)->post(
                $this->absoluteUrl('/openapi/v1.0/access-token/b2b'),
                ['grantType' => 'client_credentials']
            );
        } catch (ConnectionException $e) {
            Log::warning('BCA OpenAPI token request failed', ['path' => '/openapi/v1.0/access-token/b2b', 'response_message' => 'connection error']);

            // No transaction was sent yet, so the caller may safely retry.
            throw new BcaRequestException('BCA OpenAPI token request failed (connection error/timeout).', retryable: true, context: ['path' => '/openapi/v1.0/access-token/b2b']);
        }

        $body = $response->json();
        $responseCode = $body['responseCode'] ?? null;
        $responseMessage = $body['responseMessage'] ?? null;

        if (! $response->successful()) {
            throw new BcaRequestException(
                $responseMessage ?? 'Unable to request access token.',
                $response->status(),
                $responseCode,
                $responseMessage,
                $body
            );
        }

        if (empty($body['accessToken'])) {
            throw new BcaRequestException(
                'Invalid token response from BCA.',
                $response->status(),
                $responseCode,
                $responseMessage,
                $body
            );
        }

        $token = $body['accessToken'];
        $expiresIn = (int) ($body['expiresIn'] ?? $this->config->tokenCacheTtlSeconds());
        $ttl = max(min($expiresIn, $this->config->tokenCacheTtlSeconds()) - 10, 1);
        $expiresAt = Carbon::now()->addSeconds($ttl);

        Cache::put($cacheKey, [
            'token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
        ], $ttl);

        Log::debug('BCA OpenAPI token refreshed', ['client_id' => $this->config->clientId(), 'base_url' => $this->baseUrl()]);

        return $token;
    }
}
