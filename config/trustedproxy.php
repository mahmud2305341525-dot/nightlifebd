<?php

$raw = trim((string) env('TRUSTED_PROXIES', ''));

$isValidProxyEntry = static function (string $entry): bool {
    if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
        return true;
    }

    if (str_contains($entry, '/')) {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        if ($ip !== null && $prefix !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false && ctype_digit($prefix)) {
            $maxPrefix = str_contains($ip, ':') ? 128 : 32;

            return (int) $prefix >= 0 && (int) $prefix <= $maxPrefix;
        }
    }

    return false;
};

if ($raw === '*' || $raw === '**') {
    $proxies = '*';
} elseif ($raw !== '') {
    $proxies = array_values(array_filter(
        array_map('trim', explode(',', $raw)),
        $isValidProxyEntry
    ));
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
    | in deployment (comma-separated valid IP addresses or CIDR ranges).
    | Avoid '*' or '**' in production deployments.
    |
    */
    'proxies' => $proxies,
];
