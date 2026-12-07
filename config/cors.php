<?php

$defaultOrigins = array_values(array_filter([
    rtrim((string) env('APP_URL', ''), '/'),
]));

$rawOrigins = env('CORS_ALLOWED_ORIGINS', '');
$configuredOrigins = is_string($rawOrigins) && trim($rawOrigins) !== ''
    ? array_values(array_filter(array_map(fn ($origin) => rtrim(trim($origin), '/'), explode(',', $rawOrigins))))
    : $defaultOrigins;

// Reject wildcard origins in configuration; CORS should explicitly list trusted origins only.
$allowedOrigins = array_values(array_filter(
    $configuredOrigins,
    fn (string $origin) => $origin !== '' && $origin !== '*'
));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'X-Requested-With', 'X-CSRF-TOKEN', 'Accept', 'Authorization'],

    'exposed_headers' => ['X-Request-Id'],

    'max_age' => 3600,

    'supports_credentials' => true,
];
