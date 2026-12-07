<?php

namespace App\Support;

final class SafeUrl
{
    /**
     * Validate external URLs strictly for http/https schemes.
     */
    public static function httpUrl(?string $url): ?string
    {
        $raw = (string) $url;
        if ($raw === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $raw) === 1) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || ! filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || empty($parts['host'])) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Sanitize phone strings for tel: and sms: URI destinations.
     */
    public static function phoneDigits(?string $phone): string
    {
        return preg_replace('/[^0-9+]/', '', (string) $phone) ?? '';
    }
}
