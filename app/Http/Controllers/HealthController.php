<?php

namespace App\Http\Controllers;

use App\Services\IncidentPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class HealthController extends Controller
{
    /**
     * Lightweight liveness probe for load balancers (no DB/cache/external calls).
     */
    public function live(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Inexpensive public readiness probe for orchestrators and monitoring agents.
     * Checks core internal dependencies without calling external paid APIs or exposing topology.
     */
    public function __invoke(): JsonResponse
    {
        $checks = [];
        $isHealthy = true;

        // 1. Database readiness
        try {
            DB::connection()->getPdo();
            $checks['database'] = 'ok';
        } catch (\Throwable $e) {
            $checks['database'] = 'unhealthy';
            $isHealthy = false;
            Log::error('Health probe: Database connectivity failure', [
                'exception' => class_basename($e),
            ]);
        }

        // 2. Cache store readiness
        try {
            $testKey = 'health_probe_'.time();
            Cache::put($testKey, 'ok', 5);
            $cacheVal = Cache::get($testKey);
            Cache::forget($testKey);

            $checks['cache'] = ($cacheVal === 'ok') ? 'ok' : 'unhealthy';
            if ($checks['cache'] !== 'ok') {
                $isHealthy = false;
            }
        } catch (\Throwable $e) {
            $checks['cache'] = 'unhealthy';
            $isHealthy = false;
            Log::error('Health probe: Cache store failure', [
                'exception' => class_basename($e),
            ]);
        }

        // 3. Private storage readiness
        try {
            $isDirWritable = function (string $dir): bool {
                if (is_writable($dir)) {
                    return true;
                }
                $probe = $dir.'/.write_probe_'.bin2hex(random_bytes(4));
                $ok = @file_put_contents($probe, 'ok') !== false;
                if ($ok) {
                    @unlink($probe);
                }

                return $ok;
            };

            $frameworkWritable = $isDirWritable(storage_path('framework')) && $isDirWritable(storage_path('logs'));

            $photoDisk = Storage::disk(IncidentPhotoService::DISK);
            $probeFile = '.health_probe_'.time().'_'.bin2hex(random_bytes(4));
            $probeWritten = $photoDisk->put($probeFile, 'ok');
            $probeRead = $probeWritten && ($photoDisk->get($probeFile) === 'ok');
            if ($probeWritten) {
                $photoDisk->delete($probeFile);
            }

            $storageOk = $frameworkWritable && $probeRead;
            $checks['storage'] = $storageOk ? 'ok' : 'unhealthy';
            if (! $storageOk) {
                $isHealthy = false;
                Log::error('Health probe: Storage check failure', [
                    'framework_writable' => $frameworkWritable,
                    'private_disk_probe' => $probeRead,
                ]);
            }
        } catch (\Throwable $e) {
            $checks['storage'] = 'unhealthy';
            $isHealthy = false;
            Log::error('Health probe: Storage exception', [
                'exception' => class_basename($e),
            ]);
        }

        return response()->json([
            'status' => $isHealthy ? 'ok' : 'degraded',
            'timestamp' => now()->toIso8601String(),
            'checks' => $checks,
        ], $isHealthy ? 200 : 503);
    }

    /**
     * Authorized detailed diagnostics for moderators & administrators.
     * Caches external upstream provider checks briefly so admin refreshes never spam third-party APIs.
     */
    public function details(): JsonResponse
    {
        $readiness = $this->__invoke()->getData(true);
        $checks = $readiness['checks'] ?? [];

        $checks['scheduler'] = Cache::get('nightlife:scheduler-heartbeat') ? 'ok' : 'not_reported';

        $queueConnection = config('queue.default');
        if ($queueConnection === 'sync') {
            $checks['queue'] = 'sync_mode';
        } else {
            try {
                $checks['queue'] = 'ok';
                $checks['queue_pending'] = DB::table(config('queue.connections.database.table', 'jobs'))->count();
            } catch (\Throwable) {
                $checks['queue'] = 'unknown';
            }
        }

        $upstream = Cache::remember('nightlife:admin:upstream_diagnostics', 60, function (): array {
            $out = [];

            if (! config('nightlife.ai_enabled')) {
                $out['gemini'] = 'disabled';
            } elseif (! filled(config('services.gemini.key'))) {
                $out['gemini'] = 'not_configured';
            } else {
                try {
                    $gemini = Http::timeout(4)
                        ->withHeaders(['x-goog-api-key' => config('services.gemini.key')])
                        ->post('https://generativelanguage.googleapis.com/v1beta/models/'.config('services.gemini.model').':generateContent', [
                            'contents' => [['parts' => [['text' => 'Reply OK']]]],
                            'generationConfig' => ['maxOutputTokens' => 4, 'temperature' => 0],
                        ]);
                    $out['gemini'] = $gemini->successful() ? 'ok' : 'provider_failure';
                } catch (\Throwable) {
                    $out['gemini'] = 'timeout';
                }
            }

            $routingDriver = config('nightlife.routing_driver');
            $orsDirectionsUrl = rtrim((string) config('services.ors.directions_url', 'https://api.heigit.org/openrouteservice/v2/directions'), '/');
            if ($routingDriver === 'ors' && filled(config('services.ors.key'))) {
                try {
                    $route = Http::timeout(4)
                        ->withHeaders(['Authorization' => config('services.ors.key'), 'Content-Type' => 'application/json'])
                        ->post($orsDirectionsUrl.'/driving-car/geojson', [
                            'coordinates' => [[90.4125, 23.7806], [90.4140, 23.7820]],
                        ]);
                    $out['routing'] = $route->successful() ? 'ok' : 'provider_failure';
                } catch (\Throwable) {
                    $out['routing'] = 'timeout';
                }
            } elseif ($routingDriver === 'osrm') {
                $out['routing'] = 'public_osrm_not_production_ready';
            } else {
                $out['routing'] = 'not_configured';
            }

            if (! filled(config('services.telegram.token'))) {
                $out['telegram'] = 'not_configured';
            } else {
                try {
                    $telegram = Http::timeout(4)->get('https://api.telegram.org/bot'.config('services.telegram.token').'/getMe');
                    $out['telegram'] = ($telegram->successful() && $telegram->json('ok') === true) ? 'ok' : 'provider_failure';
                } catch (\Throwable) {
                    $out['telegram'] = 'timeout';
                }
            }

            $out['mail'] = in_array(config('mail.default'), ['log', 'array'], true) ? 'local_only' : 'configured';
            $out['sms'] = filled(config('services.sms.endpoint')) && filled(config('services.sms.token')) ? 'configured' : 'not_configured';

            return $out;
        });

        return response()->json([
            'status' => $readiness['status'] ?? 'ok',
            'timestamp' => now()->toIso8601String(),
            'checks' => array_merge($checks, $upstream),
        ], ($readiness['status'] ?? 'ok') === 'ok' ? 200 : 503);
    }
}
