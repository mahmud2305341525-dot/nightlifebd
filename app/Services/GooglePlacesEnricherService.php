<?php

namespace App\Services;

use App\Models\Venue;
use App\Support\LogRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Optional Google Places API (New) metadata enricher.
 * Strictly gated by GOOGLE_PLACES_API_KEY and a configurable daily cap.
 */
class GooglePlacesEnricherService
{
    public function isConfigured(): bool
    {
        return filled(config('services.google_places.key'));
    }

    /**
     * @return array{status: string, processed: int, updated: int, remaining_daily_quota: int}
     */
    public function enrichBatch(int $limit = 25): array
    {
        if (! $this->isConfigured()) {
            return [
                'status' => 'skipped_no_key',
                'processed' => 0,
                'updated' => 0,
                'remaining_daily_quota' => 0,
            ];
        }

        $dailyCap = (int) config('nightlife.google_places_daily_limit', 100);
        $usageKey = 'nightlife:google_places_usage:'.now()->toDateString();
        $usedToday = (int) Cache::get($usageKey, 0);
        $remaining = max(0, $dailyCap - $usedToday);

        if ($remaining === 0) {
            return [
                'status' => 'daily_cap_reached',
                'processed' => 0,
                'updated' => 0,
                'remaining_daily_quota' => 0,
            ];
        }

        $effectiveLimit = min(max(1, $limit), $remaining);

        $venues = Venue::approved()
            ->where(function ($q) {
                $q->whereNull('external_source_synced_at')
                    ->orWhere('external_source_synced_at', '<', now()->subDays(14));
            })
            ->orderByRaw('CASE WHEN external_source_synced_at IS NULL THEN 0 ELSE 1 END')
            ->limit($effectiveLimit)
            ->get();

        $processed = 0;
        $updated = 0;

        foreach ($venues as $venue) {
            $processed++;
            $usedToday++;
            Cache::put($usageKey, $usedToday, now()->endOfDay());

            $place = $this->searchPlace($venue);
            if (! $place) {
                continue;
            }

            $updates = [
                'google_place_id' => $place['id'] ?? $venue->google_place_id,
                'external_source_synced_at' => now(),
            ];

            if (isset($place['priceLevel'])) {
                $mappedTier = $this->mapPriceLevel((string) $place['priceLevel']);
                if ($mappedTier !== null) {
                    $updates['price_tier'] = $mappedTier;
                }
            }

            if (isset($place['priceRange']) && is_array($place['priceRange'])) {
                $avg = $this->extractAvgBdt($place['priceRange']);
                if ($avg !== null) {
                    $updates['avg_cost_bdt'] = $avg;
                }
            }

            if (isset($place['rating']) && is_numeric($place['rating'])) {
                $updates['external_rating'] = round((float) $place['rating'], 2);
            }

            if (isset($place['userRatingCount']) && is_numeric($place['userRatingCount'])) {
                $updates['external_rating_count'] = (int) $place['userRatingCount'];
            }

            $hours = $place['regularOpeningHours']['weekdayDescriptions'] ?? null;
            if (is_array($hours) && count($hours) > 0) {
                $updates['opening_hours'] = mb_substr(implode(' | ', array_slice($hours, 0, 2)), 0, 160);
            }

            $venue->update($updates);
            $updated++;
        }

        Cache::put('nightlife:sync:google_places_at', now()->toIso8601String(), now()->addDays(30));

        return [
            'status' => 'completed',
            'processed' => $processed,
            'updated' => $updated,
            'remaining_daily_quota' => max(0, $dailyCap - $usedToday),
        ];
    }

    private function searchPlace(Venue $venue): ?array
    {
        try {
            $res = Http::timeout(8)
                ->withHeaders([
                    'X-Goog-Api-Key' => config('services.google_places.key'),
                    'X-Goog-FieldMask' => 'places.id,places.displayName,places.priceLevel,places.priceRange,places.rating,places.userRatingCount,places.regularOpeningHours',
                ])
                ->post('https://places.googleapis.com/v1/places:searchText', [
                    'textQuery' => trim($venue->name.' '.$venue->area.' Dhaka'),
                    'maxResultCount' => 1,
                    'locationBias' => [
                        'circle' => [
                            'center' => ['latitude' => $venue->lat, 'longitude' => $venue->lng],
                            'radius' => 1500.0,
                        ],
                    ],
                ]);

            if (! $res->successful()) {
                return null;
            }

            $places = $res->json('places');

            return is_array($places) && isset($places[0]) && is_array($places[0]) ? $places[0] : null;
        } catch (\Throwable $e) {
            Log::info('Google Places enricher request skipped: '.LogRedactor::sanitize($e->getMessage()));

            return null;
        }
    }

    private function mapPriceLevel(string $level): ?int
    {
        return match ($level) {
            'PRICE_LEVEL_FREE', 'PRICE_LEVEL_INEXPENSIVE' => 1,
            'PRICE_LEVEL_MODERATE' => 2,
            'PRICE_LEVEL_EXPENSIVE' => 3,
            'PRICE_LEVEL_VERY_EXPENSIVE' => 4,
            default => null,
        };
    }

    private function extractAvgBdt(array $range): ?int
    {
        $start = $range['startPrice']['units'] ?? null;
        $end = $range['endPrice']['units'] ?? null;
        $currency = strtoupper((string) ($range['startPrice']['currencyCode'] ?? $range['endPrice']['currencyCode'] ?? ''));

        if ($currency !== '' && $currency !== 'BDT') {
            return null;
        }

        $nums = array_values(array_filter([$start, $end], fn ($v) => is_numeric($v) && (int) $v > 0));
        if (! $nums) {
            return null;
        }

        return (int) round(array_sum(array_map('intval', $nums)) / count($nums));
    }
}
