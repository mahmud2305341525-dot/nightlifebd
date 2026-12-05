<?php

namespace App\Http\Controllers;

use App\Models\DarkSpot;
use App\Models\NewsIncident;
use App\Models\Report;
use App\Models\VendorProfile;
use App\Services\LiveTrafficService;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class HeatmapController extends Controller
{
    public function index(LiveTrafficService $traffic)
    {
        return view('heatmap.index', [
            'bucket' => TimeBucket::current(),
            'trafficEnabled' => $traffic->isConfigured(),
        ]);
    }

    /** [[lat, lng, intensity 0-1], ...] for Leaflet.heat */
    public function data(Request $request)
    {
        $hour = $request->has('hour') ? (int) $request->input('hour') : null;
        $bucket = $hour !== null ? TimeBucket::fromHour($hour) : TimeBucket::normalize($request->input('bucket'));
        $bounds = $request->validate([
            'north' => ['nullable', 'numeric', 'between:-90,90'],
            'south' => ['nullable', 'numeric', 'between:-90,90'],
            'east' => ['nullable', 'numeric', 'between:-180,180'],
            'west' => ['nullable', 'numeric', 'between:-180,180'],
            'since' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'between:1,1000'],
        ]);
        $limit = (int) ($bounds['limit'] ?? 500);
        $cacheKey = 'nightlife:api:heat:v'.PublicCatalogCache::heatmapVersion().':'.md5(json_encode([
            $bucket,
            $hour,
            $bounds['north'] ?? null,
            $bounds['south'] ?? null,
            $bounds['east'] ?? null,
            $bounds['west'] ?? null,
            $bounds['since'] ?? null,
            $limit,
        ]));

        $payload = Cache::remember($cacheKey, 30, function () use ($bucket, $hour, $bounds, $limit) {
            $points = [];
            $incidents = [];

            $reportQuery = Report::verified()->whereNull('duplicate_of')->where('category', '!=', 'positive')
                ->with(['user:id,trust_score', 'venue:id,lat,lng']);
            if (isset($bounds['since'])) {
                $reportQuery->where('incident_time', '>=', now()->parse($bounds['since']));
            }
            if (isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west'])) {
                $reportQuery->where(function ($query) use ($bounds) {
                    $query->where(function ($q) use ($bounds) {
                        $q->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                            ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
                    })->orWhere(function ($q) use ($bounds) {
                        $q->where(function ($nullCoords) {
                            $nullCoords->whereNull('lat')->orWhereNull('lng');
                        })->whereHas('venue', function ($vq) use ($bounds) {
                            $vq->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                                ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
                        });
                    });
                });
            }
            $reportQuery->limit($limit)
                ->get(['id', 'venue_id', 'user_id', 'lat', 'lng', 'incident_time', 'severity', 'category'])
                ->each(function (Report $r) use ($bucket, &$points, &$incidents) {
                    $c = $r->coords();
                    if (! $c) {
                        return;
                    }
                    $rHour = (int) $r->incident_time->format('G');
                    $baseW = ((int) $r->severity / 5) * (float) ($r->user->trust_score ?? 0.5);

                    $incidents[] = [
                        'lat' => round($c[0], 5),
                        'lng' => round($c[1], 5),
                        'hour' => $rHour,
                        'weight' => round($baseW, 3),
                        'category' => $r->category,
                    ];

                    $w = $baseW * ($r->bucket() === $bucket ? 1.0 : 0.25) * 1.6;
                    $points[] = [round($c[0], 5), round($c[1], 5), round(min(1, $w), 2)];
                });

            $darkSpots = [];
            $darkQuery = DarkSpot::query();
            if (isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west'])) {
                $darkQuery->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                    ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
            }
            $darkQuery->limit($limit)->get(['lat', 'lng'])->each(function ($d) use (&$points, &$darkSpots) {
                $darkSpots[] = ['lat' => round($d->lat, 5), 'lng' => round($d->lng, 5)];
                $points[] = [round($d->lat, 5), round($d->lng, 5), 0.5];
            });

            $newsAdvisories = NewsIncident::active()
                ->whereNotNull('lat')
                ->whereNotNull('lng')
                ->when(isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west']), function ($query) use ($bounds) {
                    $query->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                        ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
                })
                ->latest('published_at')
                ->limit(50)
                ->get(['id', 'title', 'summary', 'category', 'severity', 'area_name', 'source_name', 'source_url', 'published_at', 'lat', 'lng'])
                ->map(fn (NewsIncident $n) => [
                    'id' => $n->id,
                    'title' => $n->title,
                    'summary' => Str::limit((string) $n->summary, 160),
                    'category' => $n->category,
                    'category_label' => NewsIncident::categoryLabel($n->category),
                    'severity' => $n->severity,
                    'area_name' => $n->area_name,
                    'source_name' => $n->source_name,
                    'source_url' => $n->source_url,
                    'published_human' => $n->published_at?->diffForHumans() ?? '',
                    'lat' => round((float) $n->lat, 5),
                    'lng' => round((float) $n->lng, 5),
                ])
                ->values()
                ->all();

            $liveVendors = VendorProfile::currentlyLive()
                ->when(isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west']), function ($query) use ($bounds) {
                    $query->whereBetween('live_lat', [(float) $bounds['south'], (float) $bounds['north']])
                        ->whereBetween('live_lng', [(float) $bounds['west'], (float) $bounds['east']]);
                })
                ->limit(80)
                ->get(['id', 'stall_name', 'vendor_type', 'service_area', 'live_area_label', 'live_crowd_level', 'live_lat', 'live_lng', 'live_until', 'safety_badges'])
                ->map(fn (VendorProfile $v) => [
                    'id' => $v->id,
                    'stall_name' => $v->stall_name,
                    'vendor_type' => $v->vendor_type,
                    'type_label' => $v->typeLabel(),
                    'area_label' => $v->live_area_label ?: $v->service_area,
                    'crowd_level' => $v->live_crowd_level ? __(ucfirst($v->live_crowd_level)) : null,
                    'live_until_human' => $v->live_until?->format('h:i A') ?? '',
                    'safety_badges' => $v->safety_badges ?? [],
                    'lat' => round((float) $v->live_lat, 5),
                    'lng' => round((float) $v->live_lng, 5),
                    'url' => route('vendors.show', $v->id),
                ])
                ->values()
                ->all();

            return [
                'bucket' => $bucket,
                'hour' => $hour,
                'points' => $points,
                'incidents' => $incidents,
                'dark_spots' => $darkSpots,
                'news_advisories' => $newsAdvisories,
                'live_vendors' => $liveVendors,
            ];
        });

        return response()->json($payload, 200, ['Cache-Control' => 'public, max-age=30']);
    }

    /** Live incident feed — verified reports for dashboard & clients. */
    public function feed(Request $request)
    {
        $data = $request->validate([
            'north' => ['nullable', 'numeric', 'between:-90,90'],
            'south' => ['nullable', 'numeric', 'between:-90,90'],
            'east' => ['nullable', 'numeric', 'between:-180,180'],
            'west' => ['nullable', 'numeric', 'between:-180,180'],
            'hours' => ['nullable', 'integer', 'between:1,168'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $hours = (int) ($data['hours'] ?? 2);
        $limit = (int) ($data['limit'] ?? 20);
        $cacheKey = 'nightlife:api:feed:v'.PublicCatalogCache::heatmapVersion().':'.md5(json_encode([
            $data['north'] ?? null,
            $data['south'] ?? null,
            $data['east'] ?? null,
            $data['west'] ?? null,
            $hours,
            $limit,
        ]));

        $items = Cache::remember($cacheKey, 30, function () use ($data, $hours, $limit) {
            $since = now()->subHours($hours);

            $reports = Report::verified()
                ->whereNull('duplicate_of')
                ->where('category', '!=', 'positive')
                ->where('incident_time', '>=', $since)
                ->with(['venue:id,name,area'])
                ->when(isset($data['north'], $data['south'], $data['east'], $data['west']), function ($query) use ($data) {
                    $query->where(function ($where) use ($data) {
                        $where->where(function ($q) use ($data) {
                            $q->whereBetween('lat', [(float) $data['south'], (float) $data['north']])
                                ->whereBetween('lng', [(float) $data['west'], (float) $data['east']]);
                        })->orWhere(function ($q) use ($data) {
                            $q->where(function ($nullCoords) {
                                $nullCoords->whereNull('lat')->orWhereNull('lng');
                            })->whereHas('venue', function ($vq) use ($data) {
                                $vq->whereBetween('lat', [(float) $data['south'], (float) $data['north']])
                                    ->whereBetween('lng', [(float) $data['west'], (float) $data['east']]);
                            });
                        });
                    });
                })
                ->orderByDesc('incident_time')
                ->limit($limit)
                ->get(['id', 'venue_id', 'category', 'severity', 'body', 'incident_time']);

            return $reports->map(fn (Report $r) => [
                'id' => $r->id,
                'category' => $r->category,
                'category_label' => Report::categoryLabel($r->category),
                'severity' => $r->severity,
                'body' => Str::limit($r->body, 120),
                'area' => $r->venue?->area ?? null,
                'venue_name' => $r->venue?->name ?? null,
                'time_ago' => $r->incident_time->diffForHumans(),
            ])->values()->all();
        });

        return response()->json($items, 200, ['Cache-Control' => 'public, max-age=30']);
    }
}
