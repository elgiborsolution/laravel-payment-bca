<?php

return [
    'base_url' => env('BCA_BASE_URL', 'https://api.klikbca.com'),
    'base_url_staging' => env('BCA_BASE_URL_STAGING', 'https://devapi.klikbca.com'),
    'client_id' => env('BCA_CLIENT_ID'),
    'client_secret' => env('BCA_CLIENT_SECRET'),
    'private_key' => env('BCA_PRIVATE_KEY'),
    'channel_id' => env('BCA_CHANNEL_ID'),
    'partner_id' => env('BCA_PARTNER_ID'),
    'origin' => env('BCA_ORIGIN'),
    'timeout' => (int) env('BCA_TIMEOUT', 20),
    'connect_timeout' => (int) env('BCA_CONNECT_TIMEOUT', 5),
    'retry_times' => (int) env('BCA_RETRY_TIMES', 1),
    'retry_sleep_ms' => (int) env('BCA_RETRY_SLEEP_MS', 500),
    'token_cache_ttl_seconds' => (int) env('BCA_TOKEN_CACHE_TTL_SECONDS', 900),
    'retry_on_codes' => array_filter(array_map('trim', explode(',', env('BCA_RETRY_ON_CODES', '5002600,5002601,5042600')))),
    'debug' => (bool) env('BCA_DEBUG', false),
    // Inquiry Status version enabled for your BCA partnership (v1.0 or v2.0).
    'status_path' => env('BCA_STATUS_PATH', '/openapi/v1.0/transfer-va/status'),
];
