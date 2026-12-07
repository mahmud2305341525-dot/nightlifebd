<?php

namespace App\Support;

use App\Models\Event;
use App\Models\Report;
use App\Models\SafeHaven;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Driver-agnostic public & catalog read cache with explicit mutation invalidation.
 * Never caches user-specific data, location tracking, auth decisions, or ticket counts.
 */
final class PublicCatalogCache
{
    public const WELCOME_STATS_KEY = 'nightlife:catalog:welcome_stats';

    public const VENUE_AREAS_KEY = 'nightlife:catalog:venue_areas';

    public const EVENT_AREAS_KEY = 'nightlife:catalog:event_areas';

    public const PUBLIC_VENUES_KEY = 'nightlife:catalog:approved_public_venues';

    public const ROUTE_DROPDOWN_VENUES_KEY = 'nightlife:catalog:route_dropdown_venues';

    public const REPORTING_VENUES_KEY = 'nightlife:catalog:approved_reporting_venues';

    public const SAFE_HAVENS_KEY = 'nightlife:catalog:safe_havens';

    public const HEATMAP_VERSION_KEY = 'nightlife:catalog:heatmap_version';

    public static function ttlSeconds(): int
    {
        return max(30, (int) config('nightlife.catalog_cache_ttl', 300));
    }

    /** @return array{reports:int,venues:int,users:int} */
    public static function welcomeStats(): array
    {
        return Cache::remember(self::WELCOME_STATS_KEY, self::ttlSeconds(), fn () => [
            'reports' => Report::verified()->count(),
            'venues' => Venue::approved()->count(),
            'users' => User::count(),
        ]);
    }

    /** @return Collection<int, string> */
    public static function venueAreas(): Collection
    {
        return Cache::remember(
            self::VENUE_AREAS_KEY,
            self::ttlSeconds(),
            fn () => Venue::approved()->distinct()->orderBy('area')->pluck('area')->values()
        );
    }

    /** @return Collection<int, string> */
    public static function eventAreas(): Collection
    {
        return Cache::remember(
            self::EVENT_AREAS_KEY,
            self::ttlSeconds(),
            fn () => Event::published()->upcoming()->distinct()->pluck('area')->sort()->values()
        );
    }

    /** @return Collection<int, Venue> */
    public static function approvedPublicVenues(): Collection
    {
        return Cache::remember(
            self::PUBLIC_VENUES_KEY,
            self::ttlSeconds(),
            fn () => Venue::approved()->where('is_restricted', false)->orderBy('name')->get(['id', 'name', 'lat', 'lng'])
        );
    }

    /** @return Collection<int, Venue> */
    public static function routeDropdownVenues(int $limit = 100): Collection
    {
        return Cache::remember(
            self::ROUTE_DROPDOWN_VENUES_KEY.':'.$limit,
            self::ttlSeconds(),
            fn () => Venue::approved()
                ->where('is_restricted', false)
                ->orderByRaw("CASE WHEN verification_level IN ('verified', 'owner_verified') THEN 0 ELSE 1 END")
                ->orderByDesc('external_rating')
                ->orderByDesc('safety_score')
                ->orderBy('name')
                ->limit($limit)
                ->get(['id', 'name', 'area', 'lat', 'lng'])
        );
    }

    /** @return Collection<int, Venue> */
    public static function approvedVenuesForReporting(): Collection
    {
        return Cache::remember(
            self::REPORTING_VENUES_KEY,
            self::ttlSeconds(),
            fn () => Venue::approved()->orderBy('name')->get(['id', 'name', 'area', 'lat', 'lng'])
        );
    }

    /** @return Collection<int, Venue> */
    public static function cautionVenues(string $bucket): Collection
    {
        return Cache::remember(
            self::cautionKey($bucket),
            min(180, self::ttlSeconds()),
            fn () => Venue::approved()
                ->where('is_restricted', false)
                ->whereHas('scores', fn ($q) => $q->where('bucket', $bucket)->where('badge', 'caution'))
                ->with(['scores' => fn ($q) => $q->where('bucket', $bucket)])
                ->orderBy('safety_score')
                ->limit(4)
                ->get(['id', 'name', 'area', 'safety_score'])
        );
    }

    /** @return Collection<int, SafeHaven> */
    public static function safeHavens(): Collection
    {
        return Cache::remember(
            self::SAFE_HAVENS_KEY,
            self::ttlSeconds(),
            fn () => SafeHaven::query()->get(['id', 'type', 'name', 'lat', 'lng', 'phone'])
        );
    }

    public static function forgetVenues(): void
    {
        Cache::forget(self::WELCOME_STATS_KEY);
        Cache::forget(self::VENUE_AREAS_KEY);
        Cache::forget(self::PUBLIC_VENUES_KEY);
        Cache::forget(self::ROUTE_DROPDOWN_VENUES_KEY.':100');
        Cache::forget(self::REPORTING_VENUES_KEY);
        foreach (TimeBucket::ALL as $bucket) {
            Cache::forget(self::cautionKey($bucket));
        }
    }

    public static function forgetEvents(): void
    {
        Cache::forget(self::EVENT_AREAS_KEY);
    }

    public static function heatmapVersion(): string
    {
        return (string) Cache::rememberForever(self::HEATMAP_VERSION_KEY, fn () => '1');
    }

    public static function forgetHeatmap(): void
    {
        Cache::put(self::HEATMAP_VERSION_KEY, (string) ((int) Cache::get(self::HEATMAP_VERSION_KEY, 1) + 1), now()->addDay());
    }

    public static function forgetReports(): void
    {
        Cache::forget(self::WELCOME_STATS_KEY);
        self::forgetHeatmap();
        foreach (TimeBucket::ALL as $bucket) {
            Cache::forget(self::cautionKey($bucket));
        }
    }

    public static function forgetHavens(): void
    {
        Cache::forget(self::SAFE_HAVENS_KEY);
    }

    public static function forgetAll(): void
    {
        Cache::forget(self::WELCOME_STATS_KEY);
        Cache::forget(self::VENUE_AREAS_KEY);
        Cache::forget(self::EVENT_AREAS_KEY);
        Cache::forget(self::PUBLIC_VENUES_KEY);
        Cache::forget(self::ROUTE_DROPDOWN_VENUES_KEY.':100');
        Cache::forget(self::REPORTING_VENUES_KEY);
        Cache::forget(self::SAFE_HAVENS_KEY);
        foreach (TimeBucket::ALL as $bucket) {
            Cache::forget(self::cautionKey($bucket));
        }
        self::forgetHeatmap();
    }

    private static function cautionKey(string $bucket): string
    {
        return 'nightlife:catalog:caution_venues:'.$bucket;
    }
}
