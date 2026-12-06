<?php

namespace App\Http\Controllers;

use App\Models\DarkSpot;
use App\Models\NewsIncident;
use App\Models\Report;
use App\Models\SafeHaven;
use App\Models\VendorProfile;
use App\Models\Venue;
use App\Services\LiveTrafficService;
use App\Support\Geo;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
            'time_bucket' => ['nullable', Rule::in(['all', 'evening', 'late_night', 'after_midnight'])],
            'category' => ['nullable', Rule::in(['all', 'lighting', 'harassment', 'theft', 'traffic'])],
        ]);
        $limit = (int) ($bounds['limit'] ?? 500);
        $timeBucket = $bounds['time_bucket'] ?? null;
        $categoryFilter = $bounds['category'] ?? 'all';

        $cacheKey = 'nightlife:api:heat:v'.PublicCatalogCache::heatmapVersion().':'.md5(json_encode([
            $bucket,
            $hour,
            $timeBucket,
            $categoryFilter,
            $bounds['north'] ?? null,
            $bounds['south'] ?? null,
            $bounds['east'] ?? null,
            $bounds['west'] ?? null,
            $bounds['since'] ?? null,
            $limit,
        ]));

        $payload = Cache::remember($cacheKey, 30, function () use ($bucket, $hour, $timeBucket, $categoryFilter, $bounds, $limit) {
            $points = [];
            $incidents = [];

            $includeReports = $categoryFilter !== 'traffic';
            $includeDarkSpots = in_array($categoryFilter, ['all', 'lighting'], true);

            if ($includeReports) {
                $reportQuery = Report::verified()->whereNull('duplicate_of')->where('category', '!=', 'positive')
                    ->with(['user:id,trust_score', 'venue:id,lat,lng']);

                if ($categoryFilter === 'lighting') {
                    $reportQuery->where('category', 'dark_road');
                } elseif (in_array($categoryFilter, ['harassment', 'theft'], true)) {
                    $reportQuery->where('category', $categoryFilter);
                }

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
                    ->each(function (Report $r) use ($bucket, $timeBucket, &$points, &$incidents) {
                        $c = $r->coords();
                        if (! $c) {
                            return;
                        }
                        $rHour = (int) $r->incident_time->format('G');
                        $baseW = ((int) $r->severity / 5) * (float) ($r->user->trust_score ?? 0.5);

                        if ($timeBucket !== null && $timeBucket !== 'all' && ! $this->hourMatchesTimeBucket($rHour, $timeBucket)) {
                            $mult = 0.2;
                        } elseif ($timeBucket === 'all') {
                            $mult = 1.0;
                        } else {
                            $mult = $r->bucket() === $bucket ? 1.0 : 0.25;
                        }

                        $incidents[] = [
                            'lat' => round($c[0], 5),
                            'lng' => round($c[1], 5),
                            'hour' => $rHour,
                            'weight' => round($baseW, 3),
                            'category' => $r->category,
                        ];

                        $w = $baseW * $mult * 1.6;
                        $points[] = [round($c[0], 5), round($c[1], 5), round(min(1, $w), 2)];
                    });
            }

            $darkSpots = [];
            if ($includeDarkSpots) {
                $darkQuery = DarkSpot::query();
                if (isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west'])) {
                    $darkQuery->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                        ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
                }
                $darkIntensity = match ($timeBucket) {
                    'after_midnight' => 0.75,
                    'late_night' => 0.65,
                    default => 0.5,
                };
                $darkQuery->limit($limit)->get(['lat', 'lng'])->each(function ($d) use (&$points, &$darkSpots, $darkIntensity) {
                    $darkSpots[] = ['lat' => round($d->lat, 5), 'lng' => round($d->lng, 5)];
                    $points[] = [round($d->lat, 5), round($d->lng, 5), $darkIntensity];
                });
            }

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

            if ($categoryFilter === 'traffic') {
                foreach ($newsAdvisories as $adv) {
                    $points[] = [$adv['lat'], $adv['lng'], min(1.0, max(0.35, ((int) ($adv['severity'] ?? 3)) / 5))];
                }
            }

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

            $safeHavenCount = SafeHaven::query()
                ->when(isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west']), function ($query) use ($bounds) {
                    $query->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                        ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
                })
                ->count();

            return [
                'bucket' => $bucket,
                'hour' => $hour,
                'time_bucket' => $timeBucket,
                'category' => $categoryFilter,
                'points' => $points,
                'incidents' => $incidents,
                'dark_spots' => $darkSpots,
                'news_advisories' => $newsAdvisories,
                'live_vendors' => $liveVendors,
                'summary' => [
                    'hotspot_count' => count($points),
                    'dark_spot_count' => count($darkSpots),
                    'safe_haven_count' => $safeHavenCount,
                    'live_vendor_count' => count($liveVendors),
                    'news_advisory_count' => count($newsAdvisories),
                ],
            ];
        });

        return response()->json($payload, 200, ['Cache-Control' => 'public, max-age=30']);
    }

    /** Click-anywhere zone safety inspection for Dhaka Command Map. */
    public function inspect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:23.5,24.1'],
            'lng' => ['required', 'numeric', 'between:90.1,90.7'],
            'radius_km' => ['nullable', 'numeric', 'between:0.3,3.0'],
        ]);

        $lat = (float) $data['lat'];
        $lng = (float) $data['lng'];
        $radiusKm = (float) ($data['radius_km'] ?? 1.2);
        $radiusM = $radiusKm * 1000.0;

        $latDelta = $radiusKm / 111.0;
        $lngDelta = $radiusKm / (111.0 * max(0.3, cos(deg2rad($lat))));
        $minLat = $lat - $latDelta;
        $maxLat = $lat + $latDelta;
        $minLng = $lng - $lngDelta;
        $maxLng = $lng + $lngDelta;

        $reports = Report::verified()
            ->whereNull('duplicate_of')
            ->where('category', '!=', 'positive')
            ->with('venue:id,lat,lng,area')
            ->where(function ($query) use ($minLat, $maxLat, $minLng, $maxLng) {
                $query->where(function ($q) use ($minLat, $maxLat, $minLng, $maxLng) {
                    $q->whereBetween('lat', [$minLat, $maxLat])
                        ->whereBetween('lng', [$minLng, $maxLng]);
                })->orWhere(function ($q) use ($minLat, $maxLat, $minLng, $maxLng) {
                    $q->where(function ($n) {
                        $n->whereNull('lat')->orWhereNull('lng');
                    })->whereHas('venue', function ($vq) use ($minLat, $maxLat, $minLng, $maxLng) {
                        $vq->whereBetween('lat', [$minLat, $maxLat])
                            ->whereBetween('lng', [$minLng, $maxLng]);
                    });
                });
            })
            ->limit(250)
            ->get(['id', 'venue_id', 'lat', 'lng', 'severity', 'category']);

        $nearbyReports = [];
        $categoryCounts = [];
        $severityPenalty = 0.0;
        foreach ($reports as $report) {
            $coords = $report->coords();
            if (! $coords) {
                continue;
            }
            if (Geo::distance($lat, $lng, $coords[0], $coords[1]) <= $radiusM) {
                $nearbyReports[] = $report;
                $cat = $report->category ?: 'other';
                $categoryCounts[$cat] = ($categoryCounts[$cat] ?? 0) + 1;
                $severityPenalty += ((int) ($report->severity ?: 2)) * 3.5;
            }
        }

        $darkSpotCount = DarkSpot::whereBetween('lat', [$minLat, $maxLat])
            ->whereBetween('lng', [$minLng, $maxLng])
            ->get(['lat', 'lng'])
            ->filter(fn (DarkSpot $d) => Geo::distance($lat, $lng, (float) $d->lat, (float) $d->lng) <= $radiusM)
            ->count();

        $newsCount = NewsIncident::active()
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereBetween('lat', [$minLat, $maxLat])
            ->whereBetween('lng', [$minLng, $maxLng])
            ->get(['lat', 'lng'])
            ->filter(fn (NewsIncident $n) => Geo::distance($lat, $lng, (float) $n->lat, (float) $n->lng) <= $radiusM)
            ->count();

        $vendorCount = VendorProfile::currentlyLive()
            ->whereBetween('live_lat', [$minLat, $maxLat])
            ->whereBetween('live_lng', [$minLng, $maxLng])
            ->get(['live_lat', 'live_lng'])
            ->filter(fn (VendorProfile $v) => Geo::distance($lat, $lng, (float) $v->live_lat, (float) $v->live_lng) <= $radiusM)
            ->count();

        $allHavens = SafeHaven::get(['id', 'name', 'type', 'lat', 'lng', 'phone']);
        $safeHavensInRadius = 0;
        $nearestHaven = null;
        $nearestHavenDist = INF;

        foreach ($allHavens as $haven) {
            $dist = Geo::distance($lat, $lng, (float) $haven->lat, (float) $haven->lng);
            if ($dist <= $radiusM) {
                $safeHavensInRadius++;
            }
            if ($dist < $nearestHavenDist) {
                $nearestHavenDist = $dist;
                $nearestHaven = [
                    'name' => $haven->name,
                    'type' => $haven->type,
                    'distance_m' => (int) round($dist),
                    'lat' => round((float) $haven->lat, 5),
                    'lng' => round((float) $haven->lng, 5),
                    'address' => $haven->phone ?: ucfirst(str_replace('_', ' ', (string) $haven->type)),
                ];
            }
        }

        $rawScore = 82.0
            + min(12.0, $safeHavensInRadius * 4.0)
            - min(52.0, $severityPenalty)
            - min(20.0, $darkSpotCount * 4.0)
            - min(15.0, $newsCount * 5.0);
        $safetyScore = (int) max(0, min(100, round($rawScore)));

        $riskLevel = match (true) {
            $safetyScore >= 75 => 'safe',
            $safetyScore >= 55 => 'moderate',
            $safetyScore >= 35 => 'caution',
            default => 'high_risk',
        };

        arsort($categoryCounts);
        $categoryBreakdown = [];
        foreach (array_slice($categoryCounts, 0, 5, true) as $cat => $cnt) {
            $categoryBreakdown[] = [
                'category' => $cat,
                'label' => Report::categoryLabel($cat),
                'count' => $cnt,
            ];
        }

        $areaLabel = $this->inferDhakaArea($lat, $lng);

        return response()->json([
            'lat' => round($lat, 5),
            'lng' => round($lng, 5),
            'radius_km' => $radiusKm,
            'safety_score' => $safetyScore,
            'risk_level' => $riskLevel,
            'counts' => [
                'reports' => count($nearbyReports),
                'dark_spots' => $darkSpotCount,
                'news_advisories' => $newsCount,
                'live_vendors' => $vendorCount,
                'safe_havens' => $safeHavensInRadius,
            ],
            'category_breakdown' => $categoryBreakdown,
            'nearest_haven' => $nearestHaven,
            'area_label' => $areaLabel,
        ]);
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

    private function hourMatchesTimeBucket(int $hour, string $timeBucket): bool
    {
        return match ($timeBucket) {
            'evening' => $hour >= 18 && $hour < 21,
            'late_night' => $hour >= 21 && $hour <= 23,
            'after_midnight' => $hour >= 0 && $hour < 4,
            default => true,
        };
    }

    private function inferDhakaArea(float $lat, float $lng): string
    {
        $nearbyVenue = Venue::approved()
            ->whereBetween('lat', [$lat - 0.015, $lat + 0.015])
            ->whereBetween('lng', [$lng - 0.015, $lng + 0.015])
            ->whereNotNull('area')
            ->where('area', '!=', '')
            ->get(['area', 'lat', 'lng'])
            ->sortBy(fn (Venue $v) => Geo::distance($lat, $lng, (float) $v->lat, (float) $v->lng))
            ->first();

        if ($nearbyVenue && Geo::distance($lat, $lng, (float) $nearbyVenue->lat, (float) $nearbyVenue->lng) <= 1500) {
            return (string) $nearbyVenue->area;
        }

        $hubs = [
            'Dhanmondi' => [23.7461, 90.3742],
            'Banani' => [23.7937, 90.4066],
            'Gulshan' => [23.7925, 90.4152],
            'Uttara' => [23.8759, 90.3795],
            'Mohammadpur' => [23.7662, 90.3586],
            'Old Dhaka' => [23.7104, 90.4074],
            'Mirpur' => [23.8069, 90.3687],
            'Shahbagh / TSC' => [23.7336, 90.3955],
            'Bashundhara' => [23.8150, 90.4280],
            'Motijheel' => [23.7330, 90.4172],
        ];

        $bestName = 'Dhaka';
        $bestDist = INF;
        foreach ($hubs as $name => [$hLat, $hLng]) {
            $dist = Geo::distance($lat, $lng, $hLat, $hLng);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestName = $name;
            }
        }

        return $bestName;
    }
}
