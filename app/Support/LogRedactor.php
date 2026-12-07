<?php

namespace App\Support;

use Illuminate\Support\Str;

class LogRedactor
{
    /**
     * Scrub API keys, tokens, secrets, and query-string credentials from exception/log messages.
     */
    public static function sanitize(mixed $message): string
    {
        $text = is_string($message) ? trim($message) : '';
        if ($text === '') {
            return 'unknown_error';
        }

        $text = preg_replace([
            '/\b((?:api_?key|key|token|secret|access_token|signature)=)[^&\s,;]+/i',
            '/\bAIza[0-9A-Za-z\-_]{10,}\b/',
            '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i',
            '/bot\d+:[A-Za-z0-9\-_]+/i',
        ], [
            '$1[REDACTED]',
            '[REDACTED_KEY]',
            'Bearer [REDACTED]',
            'bot[REDACTED]',
        ], $text) ?? $text;

        return Str::limit(preg_replace('/\s+/', ' ', $text) ?? $text, 180);
    }
}
