<?php

namespace App\Console\Commands;

use App\Models\SafeHaven;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ImportTransitHubs extends Command
{
    protected $signature = 'transit:import {--dry-run : Fetch and report MRT & transit hubs without saving}';

    protected $description = 'Import Dhaka Metro Rail (MRT) stations and major transit hubs from OpenStreetMap';

    public function handle(): int
    {
        $query = <<<'Q'
[out:json][timeout:90][maxsize:128000000];
(
  nwr["railway"="station"]["station"="subway"](23.6200,90.2500,23.9500,90.5500);
  nwr["railway"="station"](23.6200,90.2500,23.9500,90.5500);
  nwr["amenity"="bus_station"](23.6200,90.2500,23.9500,90.5500);
);
out center tags;
Q;

        $this->info('Querying Overpass for Dhaka MRT stations & transit hubs... Source: © OpenStreetMap contributors.');
        $res = Http::timeout(60)
            ->retry([1000, 3000], throw: false)
            ->withHeaders([
                'User-Agent' => 'NightLifeBD/1.0 (Dhaka Safety App)',
                'Accept' => 'application/json',
            ])
            ->asForm()
            ->post('https://overpass-api.de/api/interpreter', ['data' => $query]);

        if (! $res->successful()) {
            $this->error('Overpass transit import failed (HTTP '.$res->status().').');

            return self::FAILURE;
        }

        $count = 0;
        foreach ($res->json('elements') ?? [] as $el) {
            $lat = $el['lat'] ?? ($el['center']['lat'] ?? null);
            $lng = $el['lon'] ?? ($el['center']['lon'] ?? null);
            $tags = $el['tags'] ?? [];
            $name = trim((string) ($tags['name:en'] ?? $tags['name'] ?? ''));

            if ($lat === null || $lng === null || $name === '') {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line(($el['type'] ?? 'node').'/'.$el['id'].' | transit_hub | '.$name);
                $count++;

                continue;
            }

            SafeHaven::updateOrCreate(
                ['osm_id' => 'transit_'.($el['type'] ?? 'node').'/'.($el['id'] ?? uniqid())],
                [
                    'type' => 'transit_hub',
                    'name' => mb_substr($name, 0, 150),
                    'lat' => round((float) $lat, 7),
                    'lng' => round((float) $lng, 7),
                    'phone' => isset($tags['phone']) ? mb_substr((string) $tags['phone'], 0, 30) : null,
                    'source' => 'osm_transit',
                    'last_verified_at' => now(),
                ]
            );
            $count++;
        }

        if (! $this->option('dry-run')) {
            Cache::put('nightlife:sync:osm_transit_at', now()->toIso8601String(), now()->addDays(30));
        }

        $this->info(($this->option('dry-run') ? 'Would import' : 'Imported/updated')." {$count} transit hub(s).");

        return self::SUCCESS;
    }
}
