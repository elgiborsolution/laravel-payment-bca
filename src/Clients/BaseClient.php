<?php

namespace ESolution\BCAPayment\Clients;

use ESolution\BCAPayment\Support\ValueObjects\BcaConfig;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;

abstract class BaseClient
{
    public function __construct(protected BcaConfig $config)
    {
    }

    public function getConfig(): BcaConfig
    {
        return $this->config;
    }

    protected function baseUrl(): string
    {
        return $this->config->resolveBaseUrl();
    }

    protected function absoluteUrl(string $path): string
    {
        return rtrim($this->baseUrl(), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Retries only when $idempotent (token, inquiry, status) and only on connection errors / 5xx.
     * Payment flag calls must never be retried automatically: a retry can post the payment twice.
     */
    protected function http(array $headers = [], bool $idempotent = false): PendingRequest
    {
        $request = Http::withHeaders($headers)
            ->timeout($this->config->timeout())
            ->connectTimeout($this->config->connectTimeout());

        if (! $idempotent) {
            return $request;
        }

        return $request->retry(
            max(1, $this->config->retryTimes()),
            $this->config->retrySleepMs(),
            fn ($e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->serverError()),
            throw: false
        );
    }
}
