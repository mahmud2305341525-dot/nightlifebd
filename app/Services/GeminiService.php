<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Thin wrapper around the Google Gemini free-tier REST API.
 * Every method returns null on failure so callers can fall back gracefully.
 */
class GeminiService
{
    private const BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function enabled(): bool
    {
        return (bool) config('nightlife.ai_enabled', true) && filled(config('services.gemini.key'));
    }

    /** Ask the model for a JSON answer and decode it. */
    public function json(string $prompt): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $models = array_values(array_unique([
            (string) config('services.gemini.model'),
            (string) config('services.gemini.fallback_model'),
        ]));

        foreach ($models as $model) {
            if (! filled($model)) {
                continue;
            }
            try {
                $res = Http::timeout(20)
                    ->withHeaders(['x-goog-api-key' => config('services.gemini.key')])
                    ->post(self::BASE.$model.':generateContent', [
                        'contents' => [['parts' => [['text' => $prompt]]]],
                        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.2],
                    ]);
                if ($res->successful()) {
                    $decoded = $this->decode($res->json('candidates.0.content.parts.0.text'));
                    if ($decoded !== null) {
                        return $decoded;
                    }
                } else {
                    Log::warning('Gemini generateContent failed', [
                        'model' => $model,
                        'status' => $res->status(),
                        'error' => $this->sanitizeLogError($res->json('error.message') ?? $res->body()),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('Gemini generateContent exception', [
                    'model' => $model,
                    'exception' => class_basename($e),
                    'error' => $this->sanitizeLogError($e->getMessage()),
                ]);
            }
        }

        return null;
    }

    public function visionJson(string $prompt, string $base64, string $mimeType): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            $res = Http::timeout(30)
                ->withHeaders(['x-goog-api-key' => config('services.gemini.key')])
                ->post(self::BASE.config('services.gemini.model').':generateContent', [
                    'contents' => [[
                        'parts' => [
                            ['text' => $prompt],
                            ['inlineData' => ['mimeType' => $mimeType, 'data' => $base64]],
                        ],
                    ]],
                    'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.1],
                ]);

            if (! $res->successful()) {
                Log::warning('Gemini vision failed', [
                    'model' => config('services.gemini.model'),
                    'status' => $res->status(),
                    'error' => $this->sanitizeLogError($res->json('error.message') ?? $res->body()),
                ]);
            }

            return $res->successful()
                ? $this->decode($res->json('candidates.0.content.parts.0.text'))
                : null;
        } catch (\Throwable $e) {
            Log::warning('Gemini vision exception', [
                'model' => config('services.gemini.model'),
                'exception' => class_basename($e),
                'error' => $this->sanitizeLogError($e->getMessage()),
            ]);

            return null;
        }
    }

    /** Text embedding (256 dimensions). */
    public function embed(string $text): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            $res = Http::timeout(20)
                ->withHeaders(['x-goog-api-key' => config('services.gemini.key')])
                ->post(self::BASE.config('services.gemini.embed_model').':embedContent', [
                    'content' => ['parts' => [['text' => $text]]],
                    'outputDimensionality' => 256,
                ]);
            if (! $res->successful()) {
                Log::warning('Gemini embed failed', [
                    'model' => config('services.gemini.embed_model'),
                    'status' => $res->status(),
                    'error' => $this->sanitizeLogError($res->json('error.message') ?? $res->body()),
                ]);
            }
            $values = $res->successful() ? $res->json('embedding.values') : null;

            return is_array($values) && count($values) > 0 ? array_map('floatval', $values) : null;
        } catch (\Throwable $e) {
            Log::warning('Gemini embed exception', [
                'model' => config('services.gemini.embed_model'),
                'exception' => class_basename($e),
                'error' => $this->sanitizeLogError($e->getMessage()),
            ]);

            return null;
        }
    }

    private function sanitizeLogError(mixed $message): string
    {
        $text = is_string($message) ? trim($message) : '';
        if ($text === '') {
            return 'unknown_error';
        }

        // Scrub API keys, bearer tokens, bot tokens, or URL query parameters before writing logs.
        $text = preg_replace([
            '/\b((?:api_?key|key|token|secret)=)[^&\s,;]+/i',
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

    public function decode(?string $text): ?array
    {
        if (! $text) {
            return null;
        }
        $text = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)));
        $data = json_decode($text, true);

        return is_array($data) ? $data : null;
    }
}
