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
    private const DHAKA_AREAS = [
        'Gulshan' => [23.7925, 90.4152],
        'Banani' => [23.7937, 90.4066],
        'Dhanmondi' => [23.7461, 90.3742],
        'Uttara' => [23.8759, 90.3795],
        'Mohammadpur' => [23.7662, 90.3586],
        'Mirpur' => [23.8069, 90.3687],
        'Shahbagh / TSC' => [23.7336, 90.3955],
        'Farmgate' => [23.7561, 90.3872],
        'Old Dhaka' => [23.7104, 90.4074],
    ];

    public function index(LiveTrafficService $traffic)
    {
        return view('heatmap.index', [
            'bucket' => TimeBucket::current(),
            'trafficEnabled' => $traffic->isConfigured(),
        ]);
    }

    /** [[lat, lng, intensity 0-1], ...] + summary + area leaderboard + feed for Command Center. */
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

        $cacheKey = 'nightlife:api:heat:v'.PublicCatalogCache::heatmapVersion().':public:'.md5(json_encode([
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
            $feedItems = [];

            $includeReports = $categoryFilter !== 'traffic';
            $includeDarkSpots = in_array($categoryFilter, ['all', 'lighting'], true);

            if ($includeReports) {
                $reportQuery = Report::verified()->whereNull('duplicate_of')
                    ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'positive'))
                    ->with(['user:id,trust_score', 'venue:id,lat,lng,area']);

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
                    ->get(['id', 'venue_id', 'user_id', 'lat', 'lng', 'incident_time', 'severity', 'category', 'body'])
                    ->each(function (Report $r) use ($bucket, $timeBucket, &$points, &$incidents, &$feedItems) {
                        $c = $r->displayCoords();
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

                        $lat = (float) $c[0];
                        $lng = (float) $c[1];

                        $incidents[] = [
                            'lat' => $lat,
                            'lng' => $lng,
                            'hour' => $rHour,
                            'weight' => round($baseW, 3),
                            'category' => $r->category,
                        ];

                        $w = $baseW * $mult * 1.6;
                        $points[] = [$lat, $lng, round(min(1, $w), 2)];

                        $feedItems[] = [
                            'id' => 'rep-'.$r->id,
                            'kind' => 'report',
                            'title' => Str::limit((string) $r->body, 90),
                            'category' => $r->category ?: 'other',
                            'category_label' => Report::categoryLabel($r->category ?: 'other'),
                            'severity' => (int) ($r->severity ?: 2),
                            'lat' => $lat,
                            'lng' => $lng,
                            'time_ago' => $r->incident_time->diffForHumans(),
                            'area' => $r->venue?->area ?: $this->nearestAreaName($lat, $lng),
                            '_ts' => $r->incident_time->timestamp,
                        ];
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
                $darkQuery->limit($limit)->get(['id', 'lat', 'lng', 'note', 'created_at'])->each(function ($d) use (&$points, &$darkSpots, &$feedItems, $darkIntensity) {
                    $lat = round((float) $d->lat, 3);
                    $lng = round((float) $d->lng, 3);
                    $darkSpots[] = ['lat' => $lat, 'lng' => $lng];
                    $points[] = [$lat, $lng, $darkIntensity];

                    $feedItems[] = [
                        'id' => 'dark-'.$d->id,
                        'kind' => 'dark_spot',
                        'title' => $d->note ?: __('Unlit road or dark alley reported'),
                        'category' => 'lighting',
                        'category_label' => __('Dark spot'),
                        'severity' => 3,
                        'lat' => $lat,
                        'lng' => $lng,
                        'time_ago' => $d->created_at?->diffForHumans() ?? '',
                        'area' => $this->nearestAreaName($lat, $lng),
                        '_ts' => $d->created_at?->timestamp ?? 0,
                    ];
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
                ->map(function (NewsIncident $n) use (&$feedItems) {
                    $lat = round((float) $n->lat, 5);
                    $lng = round((float) $n->lng, 5);
                    $catLabel = NewsIncident::categoryLabel($n->category);

                    $feedItems[] = [
                        'id' => 'news-'.$n->id,
                        'kind' => 'news',
                        'title' => $n->title,
                        'category' => $n->category,
                        'category_label' => $catLabel,
                        'severity' => (int) ($n->severity ?: 3),
                        'lat' => $lat,
                        'lng' => $lng,
                        'time_ago' => $n->published_at?->diffForHumans() ?? '',
                        'area' => $n->area_name ?: $this->nearestAreaName($lat, $lng),
                        '_ts' => $n->published_at?->timestamp ?? 0,
                    ];

                    return [
                        'id' => $n->id,
                        'title' => $n->title,
                        'summary' => Str::limit((string) $n->summary, 160),
                        'category' => $n->category,
                        'category_label' => $catLabel,
                        'severity' => $n->severity,
                        'area_name' => $n->area_name,
                        'source_name' => $n->source_name,
                        'source_url' => $n->source_url,
                        'published_human' => $n->published_at?->diffForHumans() ?? '',
                        'lat' => $lat,
                        'lng' => $lng,
                    ];
                })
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

            $safeHavens = SafeHaven::query()
                ->when(isset($bounds['north'], $bounds['south'], $bounds['east'], $bounds['west']), function ($query) use ($bounds) {
                    $query->whereBetween('lat', [(float) $bounds['south'], (float) $bounds['north']])
                        ->whereBetween('lng', [(float) $bounds['west'], (float) $bounds['east']]);
                })
                ->limit(120)
                ->get(['id', 'name', 'type', 'lat', 'lng', 'phone'])
                ->map(fn (SafeHaven $h) => [
                    'id' => $h->id,
                    'name' => $h->name,
                    'type' => $h->type,
                    'lat' => round((float) $h->lat, 5),
                    'lng' => round((float) $h->lng, 5),
                    'address' => $h->phone ?: ucfirst(str_replace('_', ' ', (string) $h->type)),
                ])
                ->values()
                ->all();

            usort($feedItems, fn ($a, $b) => ($b['_ts'] <=> $a['_ts']) ?: ($b['severity'] <=> $a['severity']));
            $feed = array_map(function ($item) {
                unset($item['_ts']);

                return $item;
            }, array_slice($feedItems, 0, 25));

            $areaLeaderboard = $this->computeAreaLeaderboard();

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
                'safe_havens' => $safeHavens,
                'feed' => $feed,
                'area_leaderboard' => $areaLeaderboard,
                'summary' => [
                    'hotspot_count' => count($points),
                    'dark_spot_count' => count($darkSpots),
                    'safe_haven_count' => count($safeHavens),
                    'live_vendor_count' => count($liveVendors),
                    'news_advisory_count' => count($newsAdvisories),
                ],
            ];
        });

        return response()->json($payload, 200, ['Cache-Control' => 'public, max-age=30']);
    }

    /** Click-anywhere / GPS / Search zone safety inspection for Dhaka Command Center. */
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
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'positive'))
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
            ->get(['id', 'venue_id', 'lat', 'lng', 'severity', 'category', 'body', 'incident_time']);

        $nearbyReports = [];
        $categoryCounts = [];
        $severityPenalty = 0.0;
        $recentItems = [];

        foreach ($reports as $report) {
            $display = $report->displayCoords();
            if (! $display) {
                continue;
            }
            $displayLat = (float) $display[0];
            $displayLng = (float) $display[1];
            $dist = Geo::distance($lat, $lng, $displayLat, $displayLng);
            if ($dist <= $radiusM) {
                $nearbyReports[] = $report;
                $cat = $report->category ?: 'other';
                $categoryCounts[$cat] = ($categoryCounts[$cat] ?? 0) + 1;
                $severityPenalty += ((int) ($report->severity ?: 2)) * 3.5;

                $recentItems[] = [
                    'kind' => 'report',
                    'title' => Str::limit((string) $report->body, 80),
                    'category' => $cat,
                    'category_label' => Report::categoryLabel($cat),
                    'distance_m' => (int) round($dist),
                    'lat' => $displayLat,
                    'lng' => $displayLng,
                    'time_ago' => $report->incident_time?->diffForHumans() ?? '',
                ];
            }
        }

        $darkSpots = DarkSpot::whereBetween('lat', [$minLat, $maxLat])
            ->whereBetween('lng', [$minLng, $maxLng])
            ->get(['id', 'lat', 'lng', 'note', 'created_at']);
        $darkSpotCount = 0;
        foreach ($darkSpots as $d) {
            $displayLat = round((float) $d->lat, 3);
            $displayLng = round((float) $d->lng, 3);
            $dist = Geo::distance($lat, $lng, $displayLat, $displayLng);
            if ($dist <= $radiusM) {
                $darkSpotCount++;
                $recentItems[] = [
                    'kind' => 'dark_spot',
                    'title' => $d->note ?: __('Unlit road or dark alley reported'),
                    'category' => 'lighting',
                    'category_label' => __('Dark spot'),
                    'distance_m' => (int) round($dist),
                    'lat' => $displayLat,
                    'lng' => $displayLng,
                    'time_ago' => $d->created_at?->diffForHumans() ?? '',
                ];
            }
        }

        $newsRows = NewsIncident::active()
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereBetween('lat', [$minLat, $maxLat])
            ->whereBetween('lng', [$minLng, $maxLng])
            ->get(['id', 'title', 'category', 'lat', 'lng', 'published_at']);
        $newsCount = 0;
        foreach ($newsRows as $n) {
            $dist = Geo::distance($lat, $lng, (float) $n->lat, (float) $n->lng);
            if ($dist <= $radiusM) {
                $newsCount++;
                $recentItems[] = [
                    'kind' => 'news',
                    'title' => $n->title,
                    'category' => $n->category,
                    'category_label' => NewsIncident::categoryLabel($n->category),
                    'distance_m' => (int) round($dist),
                    'lat' => round((float) $n->lat, 5),
                    'lng' => round((float) $n->lng, 5),
                    'time_ago' => $n->published_at?->diffForHumans() ?? '',
                ];
            }
        }

        usort($recentItems, fn ($a, $b) => $a['distance_m'] <=> $b['distance_m']);
        $recentItems = array_slice($recentItems, 0, 5);

        $liveVendorsAll = VendorProfile::currentlyLive()
            ->get(['id', 'stall_name', 'live_lat', 'live_lng']);
        $vendorCount = 0;
        $nearestVendor = null;
        $nearestVendorDist = INF;
        foreach ($liveVendorsAll as $v) {
            $dist = Geo::distance($lat, $lng, (float) $v->live_lat, (float) $v->live_lng);
            if ($dist <= $radiusM) {
                $vendorCount++;
            }
            if ($dist < $nearestVendorDist) {
                $nearestVendorDist = $dist;
                $nearestVendor = [
                    'name' => $v->stall_name,
                    'distance_m' => (int) round($dist),
                    'lat' => round((float) $v->live_lat, 5),
                    'lng' => round((float) $v->live_lng, 5),
                ];
            }
        }

        $allHavens = SafeHaven::get(['id', 'name', 'type', 'lat', 'lng', 'phone']);
        $safeHavensInRadius = 0;
        $nearestHaven = null;
        $nearestHavenDist = INF;
        $nearestPolice = null;
        $nearestPoliceDist = INF;
        $nearestHospital = null;
        $nearestHospitalDist = INF;
        $nearestTransit = null;
        $nearestTransitDist = INF;

        foreach ($allHavens as $haven) {
            $dist = Geo::distance($lat, $lng, (float) $haven->lat, (float) $haven->lng);
            if ($dist <= $radiusM) {
                $safeHavensInRadius++;
            }
            $entry = [
                'name' => $haven->name,
                'distance_m' => (int) round($dist),
                'lat' => round((float) $haven->lat, 5),
                'lng' => round((float) $haven->lng, 5),
            ];
            if ($dist < $nearestHavenDist) {
                $nearestHavenDist = $dist;
                $nearestHaven = $entry + [
                    'type' => $haven->type,
                    'address' => $haven->phone ?: ucfirst(str_replace('_', ' ', (string) $haven->type)),
                ];
            }
            if ($haven->type === 'police' && $dist < $nearestPoliceDist) {
                $nearestPoliceDist = $dist;
                $nearestPolice = $entry;
            }
            if ($haven->type === 'hospital' && $dist < $nearestHospitalDist) {
                $nearestHospitalDist = $dist;
                $nearestHospital = $entry;
            }
            if ($haven->type === 'transit_hub' && $dist < $nearestTransitDist) {
                $nearestTransitDist = $dist;
                $nearestTransit = $entry;
            }
        }

        [$safetyScore, $grade, $riskLevel] = $this->scoreMetrics(
            $severityPenalty,
            $darkSpotCount,
            $newsCount,
            $safeHavensInRadius
        );

        $verdict = match ($riskLevel) {
            'safe' => __('Well-covered Dhaka corridor with nearby 24/7 help points and low hazard density.'),
            'moderate' => __('Standard nighttime alertness advised; stay along lit main roads near safe havens.'),
            'caution' => __('Multiple reported hazards or unlit stretches nearby — prefer verified routes or transit hubs.'),
            default => __('High caution advised right now; avoid dark alleys and route toward nearest police or hospital hub.'),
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
            'area_label' => $areaLabel,
            'safety_score' => $safetyScore,
            'grade' => $grade,
            'risk_level' => $riskLevel,
            'verdict' => $verdict,
            'counts' => [
                'reports' => count($nearbyReports),
                'dark_spots' => $darkSpotCount,
                'news_advisories' => $newsCount,
                'live_vendors' => $vendorCount,
                'safe_havens' => $safeHavensInRadius,
            ],
            'category_breakdown' => $categoryBreakdown,
            'nearest' => [
                'police' => $nearestPolice,
                'hospital' => $nearestHospital,
                'transit' => $nearestTransit,
                'live_vendor' => $nearestVendor,
            ],
            'nearest_haven' => $nearestHaven,
            'recent_items' => $recentItems,
        ], 200, ['Cache-Control' => 'public, max-age=30']);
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
        $cacheKey = 'nightlife:api:feed:v'.PublicCatalogCache::heatmapVersion().':public:'.md5(json_encode([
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
                ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'positive'))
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

    /**
     * Compute ranked Dhaka neighborhood safety leaderboard in a single memory pass.
     *
     * @return list<array{name:string,lat:float,lng:float,safety_score:int,grade:string,risk_level:string,reports_count:int,dark_spots_count:int,havens_count:int,live_vendors_count:int,news_count:int}>
     */
    private function computeAreaLeaderboard(): array
    {
        $reports = Report::verified()
            ->whereNull('duplicate_of')
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'positive'))
            ->with('venue:id,lat,lng')
            ->limit(400)
            ->get(['id', 'venue_id', 'lat', 'lng', 'severity']);

        $reportPoints = [];
        foreach ($reports as $r) {
            $c = $r->coords();
            if ($c) {
                $reportPoints[] = ['lat' => $c[0], 'lng' => $c[1], 'sev' => (int) ($r->severity ?: 2)];
            }
        }

        $darkPoints = DarkSpot::limit(400)->get(['lat', 'lng']);
        $havenPoints = SafeHaven::limit(250)->get(['lat', 'lng']);
        $vendorPoints = VendorProfile::currentlyLive()->limit(100)->get(['live_lat', 'live_lng']);
        $newsPoints = NewsIncident::active()->whereNotNull('lat')->whereNotNull('lng')->limit(100)->get(['lat', 'lng']);

        $radiusM = 1600.0;
        $rows = [];

        foreach (self::DHAKA_AREAS as $name => [$aLat, $aLng]) {
            $rCount = 0;
            $sevPenalty = 0.0;
            foreach ($reportPoints as $rp) {
                if (Geo::distance($aLat, $aLng, $rp['lat'], $rp['lng']) <= $radiusM) {
                    $rCount++;
                    $sevPenalty += $rp['sev'] * 3.2;
                }
            }

            $dCount = 0;
            foreach ($darkPoints as $dp) {
                if (Geo::distance($aLat, $aLng, (float) $dp->lat, (float) $dp->lng) <= $radiusM) {
                    $dCount++;
                }
            }

            $hCount = 0;
            foreach ($havenPoints as $hp) {
                if (Geo::distance($aLat, $aLng, (float) $hp->lat, (float) $hp->lng) <= $radiusM) {
                    $hCount++;
                }
            }

            $vCount = 0;
            foreach ($vendorPoints as $vp) {
                if (Geo::distance($aLat, $aLng, (float) $vp->live_lat, (float) $vp->live_lng) <= $radiusM) {
                    $vCount++;
                }
            }

            $nCount = 0;
            foreach ($newsPoints as $np) {
                if (Geo::distance($aLat, $aLng, (float) $np->lat, (float) $np->lng) <= $radiusM) {
                    $nCount++;
                }
            }

            [$score, $grade, $riskLevel] = $this->scoreMetrics($sevPenalty, $dCount, $nCount, $hCount);

            $rows[] = [
                'name' => $name,
                'lat' => $aLat,
                'lng' => $aLng,
                'safety_score' => $score,
                'grade' => $grade,
                'risk_level' => $riskLevel,
                'reports_count' => $rCount,
                'dark_spots_count' => $dCount,
                'havens_count' => $hCount,
                'live_vendors_count' => $vCount,
                'news_count' => $nCount,
            ];
        }

        usort($rows, fn ($a, $b) => ($b['safety_score'] <=> $a['safety_score']) ?: ($b['havens_count'] <=> $a['havens_count']));

        return $rows;
    }

    /** @return array{0:int,1:string,2:string} */
    private function scoreMetrics(float $severityPenalty, int $darkSpotCount, int $newsCount, int $safeHavensCount): array
    {
        $rawScore = 82.0
            + min(12.0, $safeHavensCount * 4.0)
            - min(52.0, $severityPenalty)
            - min(20.0, $darkSpotCount * 4.0)
            - min(15.0, $newsCount * 5.0);
        $score = (int) max(0, min(100, round($rawScore)));

        $grade = match (true) {
            $score >= 82 => 'A',
            $score >= 66 => 'B',
            $score >= 46 => 'C',
            default => 'D',
        };

        $riskLevel = match (true) {
            $score >= 75 => 'safe',
            $score >= 55 => 'moderate',
            $score >= 35 => 'caution',
            default => 'high_risk',
        };

        return [$score, $grade, $riskLevel];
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

        return $this->nearestAreaName($lat, $lng);
    }

    private function nearestAreaName(float $lat, float $lng): string
    {
        $bestName = 'Dhaka';
        $bestDist = INF;
        foreach (self::DHAKA_AREAS as $name => [$hLat, $hLng]) {
            $dist = Geo::distance($lat, $lng, $hLat, $hLng);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestName = $name;
            }
        }

        return $bestName;
    }
}
