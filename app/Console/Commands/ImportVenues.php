<?php

namespace App\Console\Commands;

use App\Models\Venue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class ImportVenues extends Command
{
    protected $signature = 'venues:import {--area= : Area name for display and filtering} {--dry-run : Fetch and report rows without saving} {--transit : Also import Dhaka Metro Rail and transit hubs into safe havens}';

    protected $description = 'Import Dhaka public venues from OpenStreetMap via Overpass';

    public function handle(): int
    {
        $area = trim((string) ($this->option('area') ?: 'Dhaka Metropolitan'));
        $areaEscape = str_replace(['"', '\\'], ['', ''], $area);
        $query = <<<Q
[out:json][timeout:60][maxsize:128000000];
area["name:en"="{$areaEscape}"]["boundary"="administrative"]->.a;
(
  nwr["amenity"~"^(cafe|restaurant|fast_food|food_court)$"](area.a);
  nwr["amenity"="bar"](area.a);
  nwr["tourism"="viewpoint"](area.a);
);
out center tags;
Q;

        $this->info('Querying Overpass; source attribution: © OpenStreetMap contributors.');
        $response = Http::timeout(90)
            ->retry([1000, 3000], throw: false)
            ->withHeaders([
                'User-Agent' => 'NightLifeBD/1.0 (Dhaka Safety App)',
                'Accept' => 'application/json',
            ])
            ->asForm()
            ->post('https://overpass-api.de/api/interpreter', ['data' => $query]);

        if (! $response->successful()) {
            $this->error('Overpass import failed (HTTP '.$response->status().').');

            return self::FAILURE;
        }

        $imported = 0;
        $elements = $response->json('elements') ?? [];
        foreach ($elements as $element) {
            $lat = $element['lat'] ?? ($element['center']['lat'] ?? null);
            $lng = $element['lon'] ?? ($element['center']['lon'] ?? null);
            $tags = $element['tags'] ?? [];
            $name = trim((string) ($tags['name:en'] ?? $tags['name'] ?? ''));
            if ($lat === null || $lng === null || $name === '') {
                continue;
            }

            $validator = Validator::make([
                'lat' => $lat,
                'lng' => $lng,
            ], [
                'lat' => ['numeric', 'between:20,27'],
                'lng' => ['numeric', 'between:88,93'],
            ]);
            if ($validator->fails()) {
                continue;
            }

            $amenity = $tags['amenity'] ?? null;
            $category = match ($amenity) {
                'cafe' => 'cafe',
                'bar' => 'lounge',
                'restaurant', 'fast_food', 'food_court' => 'restaurant',
                default => 'eatery',
            };
            $areaName = trim((string) ($tags['addr:suburb'] ?? $tags['addr:district'] ?? $area));
            $sourceId = ($element['type'] ?? 'node').'/'.($element['id'] ?? uniqid());
            $sourceUrl = 'https://www.openstreetmap.org/'.($element['type'] ?? 'node').'/'.($element['id'] ?? '');
            $description = trim((string) ($tags['description:en'] ?? $tags['description'] ?? ''));
            $openingHours = trim((string) ($tags['opening_hours'] ?? ''));
            $phone = trim((string) ($tags['phone'] ?? $tags['contact:phone'] ?? ''));
            $website = trim((string) ($tags['website'] ?? $tags['contact:website'] ?? ''));
            $cuisine = trim((string) ($tags['cuisine'] ?? ''));
            $priceTier = $this->inferPriceTier($tags, $category);

            if ($this->option('dry-run')) {
                $this->line("{$sourceId} | {$name} | {$category} | {$areaName}");
                $imported++;

                continue;
            }

            Venue::updateOrCreate(
                ['source' => 'osm', 'source_id' => $sourceId],
                [
                    'name' => mb_substr($name, 0, 100),
                    'category' => $category,
                    'area' => mb_substr($areaName, 0, 60),
                    'price_tier' => $priceTier,
                    'lat' => round((float) $lat, 7),
                    'lng' => round((float) $lng, 7),
                    'opens_at' => null,
                    'closes_at' => null,
                    'opening_hours' => $openingHours !== '' ? mb_substr($openingHours, 0, 160) : null,
                    'phone' => $phone !== '' ? mb_substr($phone, 0, 40) : null,
                    'website' => ($website !== '' && str_starts_with($website, 'http')) ? mb_substr($website, 0, 255) : null,
                    'cuisine' => $cuisine !== '' ? mb_substr(str_replace(';', ', ', $cuisine), 0, 160) : null,
                    'is_restricted' => $category === 'lounge',
                    'has_cctv' => null,
                    'has_guard' => null,
                    'lighting' => null,
                    'status' => 'approved',
                    'verification_level' => 'unverified',
                    'source_url' => $sourceUrl,
                    'imported_at' => now(),
                    'external_source_synced_at' => now(),
                    'description' => mb_substr($description, 0, 1000),
                    'vibe_tags' => $this->deriveVibeTags($tags),
                ]
            );
            $imported++;
        }

        if (! $this->option('dry-run')) {
            Cache::put('nightlife:sync:osm_venues_at', now()->toIso8601String(), now()->addDays(30));
        }

        $this->info(($this->option('dry-run') ? 'Would import' : 'Imported')." {$imported} OSM venues.");

        if ($this->option('transit')) {
            $this->call('transit:import', ['--dry-run' => (bool) $this->option('dry-run')]);
        }

        return self::SUCCESS;
    }

    private function inferPriceTier(array $tags, string $category): int
    {
        $raw = mb_strtolower((string) ($tags['price_range'] ?? $tags['charge'] ?? ''));
        if ($raw !== '') {
            if (preg_match('/^(?:\$|৳){4}/u', $raw) || str_contains($raw, 'luxury')) {
                return 4;
            }
            if (preg_match('/^(?:\$|৳){3}/u', $raw) || str_contains($raw, 'expensive')) {
                return 3;
            }
            if (preg_match('/^(?:\$|৳){1}$/u', $raw) || str_contains($raw, 'cheap') || str_contains($raw, 'budget')) {
                return 1;
            }
        }

        if (($tags['amenity'] ?? '') === 'fast_food') {
            return 1;
        }
        if ($category === 'lounge') {
            return 3;
        }

        return 2;
    }

    private function deriveVibeTags(array $tags): string
    {
        $values = [];
        foreach (['cafe' => 'coffee', 'restaurant' => 'family', 'bar' => 'music'] as $tag => $vibe) {
            if (isset($tags[$tag])) {
                $values[] = $vibe;
            }
        }

        return implode(',', array_values(array_unique($values)));
    }
}
