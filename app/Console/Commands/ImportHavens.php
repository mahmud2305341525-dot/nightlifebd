<?php

namespace App\Console\Commands;

use App\Models\SafeHaven;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ImportHavens extends Command
{
    protected $signature = 'havens:import {--city=Dhaka : City name as written in OpenStreetMap (name:en)} {--dry-run : Fetch and report rows without saving}';

    protected $description = 'Import police stations, hospitals and 24/7 pharmacies from OpenStreetMap (Overpass API)';

    public function handle(): int
    {
        $city = trim((string) $this->option('city'));
        $cityEscape = str_replace(['"', '\\'], ['', ''], $city);
        $query = <<<'Q'
[out:json][timeout:90][maxsize:128000000];
(
  nwr["amenity"="police"](23.6200,90.2500,23.9500,90.5500);
  nwr["amenity"~"^(hospital|clinic)$"](23.6200,90.2500,23.9500,90.5500);
  nwr["amenity"="fire_station"](23.6200,90.2500,23.9500,90.5500);
  nwr["amenity"="pharmacy"]["opening_hours"~"24/7|24 hours|all day"](23.6200,90.2500,23.9500,90.5500);
);
out center;
Q;
        $this->info("Querying Overpass for {$city} ... Source: © OpenStreetMap contributors.");
        $res = Http::timeout(120)
            ->retry([1000, 3000], throw: false)
            ->withHeaders([
                'User-Agent' => 'NightLifeBD/1.0 (Dhaka Safety App)',
                'Accept' => 'application/json',
            ])
            ->asForm()
            ->post('https://overpass-api.de/api/interpreter', ['data' => $query]);
        if (! $res->successful()) {
            $this->error('Overpass request failed (HTTP '.$res->status().'). Try again in a minute.');

            return self::FAILURE;
        }

        $n = 0;
        foreach ($res->json('elements') ?? [] as $el) {
            $lat = $el['lat'] ?? ($el['center']['lat'] ?? null);
            $lng = $el['lon'] ?? ($el['center']['lon'] ?? null);
            $tags = $el['tags'] ?? [];
            if ($lat === null || $lng === null) {
                continue;
            }
            $type = match ($tags['amenity'] ?? null) {
                'hospital', 'clinic' => 'hospital',
                'fire_station' => 'fire_station',
                'pharmacy' => 'pharmacy',
                default => 'police',
            };
            if ($this->option('dry-run')) {
                $this->line(($el['type'] ?? 'node').'/'.$el['id'].' | '.$type.' | '.($tags['name:en'] ?? $tags['name'] ?? ucfirst($type)));
                $n++;

                continue;
            }
            SafeHaven::updateOrCreate(
                ['osm_id' => $el['type'].'/'.$el['id']],
                [
                    'type' => $type,
                    'name' => mb_substr($tags['name:en'] ?? $tags['name'] ?? ucfirst($type), 0, 150),
                    'lat' => $lat,
                    'lng' => $lng,
                    'phone' => isset($tags['phone']) ? mb_substr($tags['phone'], 0, 30) : null,
                    'source' => 'osm',
                    'last_verified_at' => now(),
                ]
            );
            $n++;
        }
        if (! $this->option('dry-run')) {
            Cache::put('nightlife:sync:osm_havens_at', now()->toIso8601String(), now()->addDays(30));
        }
        $this->info("Imported/updated {$n} help points.");

        return self::SUCCESS;
    }
}
