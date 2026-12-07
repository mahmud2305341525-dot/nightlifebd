<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class InternalScheduleController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('vercel.cron_secret');

        if (! is_string($secret) || $secret === '') {
            abort(404);
        }

        $providedSecret = $request->bearerToken() ?? $request->query('key');

        if (! is_string($providedSecret) || ! hash_equals($secret, $providedSecret)) {
            abort(403);
        }

        set_time_limit(280);

        $exitCode = Artisan::call('schedule:run');

        return response()->json([
            'ok' => $exitCode === 0,
            'ran_at' => now()->toIso8601String(),
            'output' => Artisan::output(),
        ]);
    }
}
