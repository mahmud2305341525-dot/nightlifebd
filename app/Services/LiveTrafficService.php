<?php

namespace App\Services;

use App\Support\Geo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Integrates TomTom Traffic Incidents & Flow Segment APIs (gated by TOMTOM_API_KEY)
 * for live road alerts and traffic-adjusted ETAs with clean fallback when offline/unconfigured.
 */
class LiveTrafficService
{
    public function isConfigured(): bool
    {
        return (bool) config('nightlife.live_traffic_enabled', true) && filled(config('services.tomtom.key'));
    }

    /**
     * Fetch active traffic incidents inside a Dhaka bounding box [minLat, maxLat, minLng, maxLng].
     *
     * @return list<array{id: string, category: string, delay_s: int, description: string, lat: float, lng: float}>
     */
    public function incidents(array $bbox = [23.68, 23.90, 90.33, 90.47]): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        [$minLat, $maxLat, $minLng, $maxLng] = $bbox;
        $cacheKey = sprintf('nightlife:traffic:inc:%.2f:%.2f:%.2f:%.2f', $minLat, $maxLat, $minLng, $maxLng);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $res = Http::timeout(4)->get('https://api.tomtom.com/traffic/services/5/incidentDetails', [
                'key' => config('services.tomtom.key'),
                'bbox' => sprintf('%.4f,%.4f,%.4f,%.4f', $minLng, $minLat, $maxLng, $maxLat),
                'fields' => '{incidents{type,geometry{type,coordinates},properties{id,iconCategory,magnitudeOfDelay,delay,events{description},from,to}}}',
                'language' => 'en-GB',
                'timeValidityFilter' => 'present',
            ]);

            if (! $res->successful()) {
                return [];
            }

            $list = [];
            foreach ((array) ($res->json('incidents') ?? []) as $inc) {
                $props = $inc['properties'] ?? [];
                $coords = $inc['geometry']['coordinates'] ?? null;
                $point = $this->firstLatLng($coords);
                if (! $point) {
                    continue;
                }

                $desc = trim((string) ($props['events'][0]['description'] ?? ''));
                if ($desc === '') {
                    $desc = trim((string) (($props['from'] ?? '').' → '.($props['to'] ?? '')), ' →');
                }

                $list[] = [
                    'id' => (string) ($props['id'] ?? md5(json_encode($point))),
                    'category' => $this->iconCategoryLabel((int) ($props['iconCategory'] ?? 0)),
                    'delay_s' => (int) ($props['delay'] ?? 0),
                    'description' => $desc !== '' ? $desc : __('Traffic congestion reported'),
                    'lat' => $point['lat'],
                    'lng' => $point['lng'],
                ];
            }

            $ttl = (int) config('nightlife.live_traffic_cache_minutes', 5);
            Cache::put($cacheKey, $list, now()->addMinutes($ttl));
            Cache::put('nightlife:sync:traffic_at', now()->toIso8601String(), now()->addDays(7));

            return $list;
        } catch (\Throwable $e) {
            Log::info('TomTom traffic incidents unavailable: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Query live flow speed vs free-flow speed around a coordinate point.
     *
     * @return array{current_speed_kmh: float, free_flow_kmh: float, congestion_factor: float}|null
     */
    public function flowSegment(float $lat, float $lng): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $cacheKey = sprintf('nightlife:traffic:flow:%.3f:%.3f', $lat, $lng);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $res = Http::timeout(4)->get('https://api.tomtom.com/traffic/services/4/flowSegmentData/absolute/10/json', [
                'key' => config('services.tomtom.key'),
                'point' => sprintf('%.5f,%.5f', $lat, $lng),
                'unit' => 'KMPH',
            ]);

            if (! $res->successful()) {
                return null;
            }

            $flow = $res->json('flowSegmentData');
            if (! is_array($flow) || ! isset($flow['currentSpeed'], $flow['freeFlowSpeed'])) {
                return null;
            }

            $current = max(5.0, (float) $flow['currentSpeed']);
            $freeFlow = max($current, (float) $flow['freeFlowSpeed']);
            $factor = round(min(3.0, max(1.0, $freeFlow / $current)), 2);

            $data = [
                'current_speed_kmh' => round($current, 1),
                'free_flow_kmh' => round($freeFlow, 1),
                'congestion_factor' => $factor,
            ];

            $ttl = (int) config('nightlife.live_traffic_cache_minutes', 5);
            Cache::put($cacheKey, $data, now()->addMinutes($ttl));
            Cache::put('nightlife:sync:traffic_at', now()->toIso8601String(), now()->addDays(7));

            return $data;
        } catch (\Throwable $e) {
            Log::info('TomTom flow segment unavailable: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Adjust a route's estimated driving duration using live TomTom flow & nearby road incidents.
     * Falls back cleanly to static duration when TOMTOM_API_KEY is missing or unreachable.
     *
     * @param  list<array{0: float, 1: float}>  $coords  [[lng, lat], ...]
     * @return array{duration_s: int, traffic_adjusted: bool, congestion_factor: float, warnings: list<string>}
     */
    public function adjustRouteDuration(float $distanceM, int $baseDurationS, array $coords): array
    {
        if (! $this->isConfigured() || count($coords) === 0) {
            return [
                'duration_s' => $baseDurationS,
                'traffic_adjusted' => false,
                'congestion_factor' => 1.0,
                'warnings' => [],
            ];
        }

        $mid = $coords[(int) floor(count($coords) / 2)];
        $flow = $this->flowSegment((float) $mid[1], (float) $mid[0]);
        $bbox = Geo::bbox($coords);
        $incidents = $this->incidents($bbox);

        $samplePts = Geo::sample($coords, 150);
        $warnings = [];
        $incidentDelay = 0;

        foreach ($incidents as $inc) {
            if (Geo::minDistance($inc['lat'], $inc['lng'], $samplePts) <= 250) {
                $incidentDelay += min(900, max(0, $inc['delay_s']));
                $warnings[] = $inc['category'].': '.$inc['description'];
            }
        }

        if ($flow === null && empty($warnings)) {
            return [
                'duration_s' => $baseDurationS,
                'traffic_adjusted' => false,
                'congestion_factor' => 1.0,
                'warnings' => [],
            ];
        }

        $factor = $flow['congestion_factor'] ?? 1.0;
        $flowDuration = $flow && $distanceM > 0
            ? (int) round(($distanceM / 1000) / max(5.0, $flow['current_speed_kmh']) * 3600)
            : (int) round($baseDurationS * $factor);

        $adjusted = max($baseDurationS, (int) round(($baseDurationS * $factor + $flowDuration) / 2) + $incidentDelay);

        return [
            'duration_s' => $adjusted,
            'traffic_adjusted' => true,
            'congestion_factor' => $factor,
            'warnings' => array_values(array_unique(array_slice($warnings, 0, 3))),
        ];
    }

    private function firstLatLng(mixed $coords): ?array
    {
        if (! is_array($coords) || empty($coords)) {
            return null;
        }
        if (isset($coords[0], $coords[1]) && is_numeric($coords[0]) && is_numeric($coords[1])) {
            return ['lng' => (float) $coords[0], 'lat' => (float) $coords[1]];
        }
        if (isset($coords[0]) && is_array($coords[0])) {
            return $this->firstLatLng($coords[0]);
        }

        return null;
    }

    private function iconCategoryLabel(int $code): string
    {
        return match ($code) {
            1 => __('Accident'),
            6 => __('Traffic Jam'),
            7 => __('Lane Closed'),
            8 => __('Road Closed'),
            9 => __('Road Works'),
            14 => __('Broken Down Vehicle'),
            default => __('Traffic Alert'),
        };
    }
}
