<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EnsureTurnstile
{
    public function handle(Request $request, Closure $next)
    {
        $secret = config('services.turnstile.secret');
        $mustEnforce = app()->isProduction() || (bool) config('services.turnstile.enforce', false);

        if (! filled($secret)) {
            if (! $mustEnforce) {
                return $next($request);
            }

            Log::error('Security: Turnstile CAPTCHA verification blocked request due to missing secret.', [
                'route' => $request->route()?->getName(),
                'environment' => app()->environment(),
            ]);

            if ($request->expectsJson()) {
                return response()->json(['message' => __('Security verification is not configured.')], 503);
            }

            return back()->withErrors(['captcha' => __('Security verification is not configured.')])->withInput();
        }

        $token = trim((string) $request->input('cf-turnstile-response', ''));
        if ($token === '') {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('Complete the verification challenge.')], 422);
            }

            return back()->withErrors(['captcha' => __('Complete the verification challenge.')])->withInput();
        }

        try {
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->asForm()
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ]);

            if (! $response->successful() || $response->json('success') !== true) {
                Log::warning('Security: Turnstile challenge failed.', [
                    'route' => $request->route()?->getName(),
                    'http_status' => $response->status(),
                    'error_codes' => $response->json('error-codes', []),
                ]);

                if ($request->expectsJson()) {
                    return response()->json(['message' => __('Verification failed. Please try again.')], 422);
                }

                return back()->withErrors(['captcha' => __('Verification failed. Please try again.')])->withInput();
            }
        } catch (\Throwable $e) {
            Log::warning('Security: Turnstile verification request failed.', [
                'route' => $request->route()?->getName(),
                'exception' => class_basename($e),
            ]);

            if ($request->expectsJson()) {
                return response()->json(['message' => __('Verification service unavailable.')], 503);
            }

            return back()->withErrors(['captcha' => __('Verification service unavailable.')])->withInput();
        }

        return $next($request);
    }
}
