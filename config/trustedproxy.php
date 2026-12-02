<?php

$raw = env('TRUSTED_PROXIES', '');

if ($raw === '*' || $raw === '**') {
    $proxies = '*';
} elseif (is_string($raw) && trim($raw) !== '') {
    $proxies = array_values(array_filter(array_map('trim', explode(',', $raw))));
} else {
    $proxies = [];
}

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | By default, no proxies are trusted ([]) so arbitrary clients cannot
    | spoof X-Forwarded-For / X-Forwarded-Proto headers. Set TRUSTED_PROXIES
    | in deployment (comma-separated proxy IPs or CIDRs) behind a reverse proxy.
    |
    */
    'proxies' => $proxies,
];
