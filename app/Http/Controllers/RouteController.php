<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\GeocodingService;
use App\Services\LiveEnvironmentService;
use App\Services\LiveTrafficService;
use App\Services\MrtScheduleService;
use App\Services\RouteService;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class RouteController extends Controller
{
    public function index(Request $request, LiveEnvironmentService $environment, LiveTrafficService $traffic, MrtScheduleService $mrt)
    {
        $toLat = $request->input('to_lat', $request->input('dest_lat'));
        $toLng = $request->input('to_lng', $request->input('dest_lng'));
        $venueName = $request->input('venue_name', $request->input('dest_name'));
        $eventId = $request->input('event_id');
        $eventSlug = $request->input('event_slug');

        $event = null;
        if ($eventId) {
            $event = Event::with('venue')->find($eventId);
        } elseif ($eventSlug) {
            $event = Event::with('venue')->where('slug', $eventSlug)->first();
        }

        if ($event) {
            $toLat = $toLat ?: $event->lat;
            $toLng = $toLng ?: $event->lng;
            $venueName = $venueName ?: ($event->venue ? $event->venue->name : $event->title);
        }

        $prefill = array_filter([
            'from_lat' => $request->input('from_lat'),
            'from_lng' => $request->input('from_lng'),
            'to_lat' => $toLat,
            'to_lng' => $toLng,
            'venue_name' => $venueName,
            'event_id' => $event?->id ?? $eventId,
            'event_title' => $event?->title,
            'event_slug' => $event?->slug,
        ], fn ($v) => $v !== null && $v !== '');

        return view('route.index', [
            'venues' => PublicCatalogCache::routeDropdownVenues(100),
            'prefill' => $prefill,
            'buckets' => TimeBucket::labels(),
            'bucket' => TimeBucket::current(),
            'event' => $event,
            'environment' => $environment->dhakaSnapshot(),
            'mrt' => $mrt->status(),
            'trafficEnabled' => $traffic->isConfigured(),
        ]);
    }

    public function trafficTile(int $z, int $x, int $y, LiveTrafficService $traffic)
    {
        if (! $traffic->isConfigured() || $z < 0 || $z > 19 || $x < 0 || $y < 0) {
            abort(404);
        }

        $cacheKey = "tomtom_traffic_tile:{$z}:{$x}:{$y}";
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return response($cached, 200, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=180',
            ]);
        }

        try {
            $res = Http::connectTimeout(2)->timeout(4)->get(
                sprintf('https://api.tomtom.com/traffic/map/4/tile/flow/relative0/%d/%d/%d.png', $z, $x, $y),
                ['key' => config('services.tomtom.key')]
            );

            if (! $res->successful() || $res->body() === '') {
                return response('', 204);
            }

            $body = $res->body();
            Cache::put($cacheKey, $body, now()->addMinutes(2));

            return response($body, 200, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=180',
            ]);
        } catch (\Throwable) {
            return response('', 204);
        }
    }

    public function mapTile(string $layer, string $style, int $z, int $x, int $y)
    {
        $apiKey = (string) config('services.tomtom.key');
        if (
            $apiKey === ''
            || ! in_array($layer, ['basic', 'hybrid', 'labels'], true)
            || ! in_array($style, ['main', 'night'], true)
            || $z < 0 || $z > 19 || $x < 0 || $y < 0
        ) {
            abort(404);
        }

        $cacheKey = "tomtom_map_tile:{$layer}:{$style}:{$z}:{$x}:{$y}";
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return response($cached, 200, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=86400',
            ]);
        }

        $query = ['key' => $apiKey];
        if ($layer === 'basic' && $style === 'main') {
            $query['tileSize'] = 512;
        }

        try {
            $res = Http::connectTimeout(2)->timeout(4)->get(
                sprintf('https://api.tomtom.com/map/1/tile/%s/%s/%d/%d/%d.png', $layer, $style, $z, $x, $y),
                $query
            );

            if (! $res->successful() || $res->body() === '') {
                return response('', 204);
            }

            $body = $res->body();
            Cache::put($cacheKey, $body, now()->addHours(12));

            return response($body, 200, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=86400',
            ]);
        } catch (\Throwable) {
            return response('', 204);
        }
    }

    public function geocodeAssist(Request $request, GeocodingService $geocoder)
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:200'],
        ]);

        return response()->json([
            'results' => $geocoder->search($data['q']),
            'attribution' => '© OpenStreetMap contributors',
        ]);
    }

    public function compute(Request $request, RouteService $svc)
    {
        $d = $request->validate([
            'from_lat' => ['required', 'numeric', 'between:20,27'],
            'from_lng' => ['required', 'numeric', 'between:88,93'],
            'to_lat' => ['required', 'numeric', 'between:20,27'],
            'to_lng' => ['required', 'numeric', 'between:88,93'],
            'bucket' => ['nullable', 'in:day,evening,night,late'],
            'mode' => ['nullable', 'in:driving,walking'],
        ]);
        try {
            return response()->json($svc->compute(
                (float) $d['from_lat'], (float) $d['from_lng'], (float) $d['to_lat'], (float) $d['to_lng'],
                TimeBucket::normalize($d['bucket'] ?? null),
                $d['mode'] ?? 'driving'
            ));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }
    }
}
