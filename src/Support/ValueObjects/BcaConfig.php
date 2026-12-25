<?php

namespace ESolution\BCAPayment\Support\ValueObjects;

use Illuminate\Support\Arr;

class BcaConfig
{
    private array $items;

    public function __construct(array $items)
    {
        $defaults = [
            'base_url' => 'https://api.klikbca.com',
            'base_url_staging' => 'https://devapi.klikbca.com',
            'client_id' => null,
            'client_secret' => null,
            'private_key' => null,
            'channel_id' => null,
            'partner_id' => null,
            'origin' => null,
            'timeout' => 20,
            'connect_timeout' => 5,
            'retry_times' => 1,
            'retry_sleep_ms' => 500,
            'token_cache_ttl_seconds' => 900,
            'retry_on_codes' => [],
            'debug' => false,
            'runtime_base_url' => null,
            // BCA enables v1.0 or v2.0 Inquiry Status per partnership.
            'status_path' => '/openapi/v1.0/transfer-va/status',
        ];

        $items = array_merge($defaults, $items);
        $items['retry_on_codes'] = array_values(array_filter($items['retry_on_codes'] ?? []));
        $this->items = $items;
    }

    public static function fromArray(array $config): self
    {
        return new self($config);
    }

    public function merge(array $config): self
    {
        return new self(array_merge($this->items, $config));
    }

    public function withBaseUrl(string $baseUrl): self
    {
        return $this->merge(['runtime_base_url' => rtrim($baseUrl, '/')]);
    }

    public function withDebug(bool $debug): self
    {
        return $this->merge(['debug' => $debug]);
    }

    public function toArray(): array
    {
        return $this->items;
    }

    public function resolveBaseUrl(): string
    {
        if (!empty($this->items['runtime_base_url'])) {
            return rtrim((string) $this->items['runtime_base_url'], '/');
        }

        $base = $this->items['debug'] ? $this->items['base_url_staging'] : $this->items['base_url'];

        return rtrim((string) $base, '/');
    }

    public function clientId(): ?string
    {
        return Arr::get($this->items, 'client_id');
    }

    public function clientSecret(): ?string
    {
        return Arr::get($this->items, 'client_secret');
    }

    public function privateKey(): ?string
    {
        return Arr::get($this->items, 'private_key');
    }

    public function channelId(): ?string
    {
        return Arr::get($this->items, 'channel_id');
    }

    public function partnerId(): ?string
    {
        return Arr::get($this->items, 'partner_id');
    }

    public function origin(): ?string
    {
        return Arr::get($this->items, 'origin');
    }

    public function timeout(): int
    {
        return (int) Arr::get($this->items, 'timeout', 20);
    }

    public function connectTimeout(): int
    {
        return (int) Arr::get($this->items, 'connect_timeout', 5);
    }

    public function retryTimes(): int
    {
        return (int) Arr::get($this->items, 'retry_times', 1);
    }

    public function retrySleepMs(): int
    {
        return (int) Arr::get($this->items, 'retry_sleep_ms', 500);
    }

    public function tokenCacheTtlSeconds(): int
    {
        return (int) Arr::get($this->items, 'token_cache_ttl_seconds', 900);
    }

    public function retryOnCodes(): array
    {
        return Arr::get($this->items, 'retry_on_codes', []);
    }

    public function statusPath(): string
    {
        $path = (string) Arr::get($this->items, 'status_path', '/openapi/v1.0/transfer-va/status');
        if (!preg_match('#^/openapi/v[12]\.0/transfer-va/status$#', $path)) {
            throw new \InvalidArgumentException('bca.status_path must be /openapi/v1.0/transfer-va/status or /openapi/v2.0/transfer-va/status');
        }

        return $path;
    }

    public function debug(): bool
    {
        return (bool) Arr::get($this->items, 'debug', false);
    }
}
