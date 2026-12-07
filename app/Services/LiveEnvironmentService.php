<?php

namespace App\Services;

use App\Support\LogRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fetches live Dhaka weather & air quality from Open-Meteo (no API key required)
 * with coordinate-grid caching and graceful offline degradation.
 */
class LiveEnvironmentService
{
    public const DHAKA_LAT = 23.8103;

    public const DHAKA_LNG = 90.4125;

    /**
     * @return array{
     *     available: bool,
     *     fetched_at: ?string,
     *     weather: array{
     *         temperature_c: ?float,
     *         apparent_c: ?float,
     *         precip_prob_pct: ?int,
     *         next_6h_precip_prob_pct: ?int,
     *         rain_mm: ?float,
     *         next_6h_rain_mm: ?float,
     *         weather_code: ?int,
     *         condition_label: string,
     *         visibility_m: ?int,
     *         wind_kmh: ?float
     *     },
     *     air_quality: array{
     *         us_aqi: ?int,
     *         pm2_5: ?float,
     *         pm10: ?float,
     *         category_label: string
     *     },
     *     advisory: array{
     *         level: string,
     *         label: string,
     *         recommendation: string,
     *         indoor_recommended: bool,
     *         color: string
     *     }
     * }
     */
    public function current(float $lat = self::DHAKA_LAT, float $lng = self::DHAKA_LNG): array
    {
        return $this->dhakaSnapshot($lat, $lng);
    }

    public function dhakaSnapshot(float $lat = self::DHAKA_LAT, float $lng = self::DHAKA_LNG): array
    {
        if (! config('nightlife.live_environment_enabled', true)) {
            return $this->unavailableSnapshot();
        }

        $grid = sprintf('%.2f:%.2f', $lat, $lng);
        $cacheKey = 'nightlife:env:v1:'.$grid;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $weather = $this->fetchWeather($lat, $lng);
        $aqi = $this->fetchAirQuality($lat, $lng);

        if ($weather === null && $aqi === null) {
            return $this->unavailableSnapshot();
        }

        $w = $weather ?? [
            'temperature_c' => null,
            'apparent_c' => null,
            'precip_prob_pct' => null,
            'next_6h_precip_prob_pct' => null,
            'rain_mm' => null,
            'next_6h_rain_mm' => null,
            'weather_code' => null,
            'condition_label' => __('Unavailable'),
            'visibility_m' => null,
            'wind_kmh' => null,
        ];

        $aq = $aqi ?? [
            'us_aqi' => null,
            'pm2_5' => null,
            'pm10' => null,
            'category_label' => __('Unavailable'),
        ];

        $advisory = $this->computeAdvisory($w, $aq);

        $snapshot = [
            'available' => true,
            'fetched_at' => now()->toIso8601String(),
            'weather' => $w,
            'air_quality' => $aq,
            'advisory' => $advisory,
        ];

        $ttl = (int) config('nightlife.live_env_cache_minutes', 20);
        Cache::put($cacheKey, $snapshot, now()->addMinutes($ttl));
        Cache::put('nightlife:sync:env_at', $snapshot['fetched_at'], now()->addDays(7));

        return $snapshot;
    }

    private function fetchWeather(float $lat, float $lng): ?array
    {
        try {
            $res = Http::connectTimeout(2)->timeout(4)->get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => round($lat, 4),
                'longitude' => round($lng, 4),
                'current' => 'temperature_2m,apparent_temperature,precipitation_probability,rain,weather_code,visibility,wind_speed_10m',
                'hourly' => 'precipitation_probability,rain,weather_code,visibility',
                'forecast_hours' => 6,
                'timezone' => 'Asia/Dhaka',
            ]);

            if (! $res->successful()) {
                return null;
            }

            $cur = $res->json('current') ?? [];
            $hourly = $res->json('hourly') ?? [];

            $hourlyPrecip = array_values(array_filter((array) ($hourly['precipitation_probability'] ?? []), fn ($v) => is_numeric($v)));
            $hourlyRain = array_values(array_filter((array) ($hourly['rain'] ?? []), fn ($v) => is_numeric($v)));
            $hourlyVis = array_values(array_filter((array) ($hourly['visibility'] ?? []), fn ($v) => is_numeric($v)));

            $weatherCode = isset($cur['weather_code']) ? (int) $cur['weather_code'] : null;
            $curVis = isset($cur['visibility']) ? (int) round((float) $cur['visibility']) : null;
            $minVis = $hourlyVis ? min($curVis ?? (int) $hourlyVis[0], (int) min($hourlyVis)) : $curVis;

            return [
                'temperature_c' => isset($cur['temperature_2m']) ? round((float) $cur['temperature_2m'], 1) : null,
                'apparent_c' => isset($cur['apparent_temperature']) ? round((float) $cur['apparent_temperature'], 1) : null,
                'precip_prob_pct' => isset($cur['precipitation_probability']) ? (int) $cur['precipitation_probability'] : null,
                'next_6h_precip_prob_pct' => $hourlyPrecip ? (int) max($hourlyPrecip) : (isset($cur['precipitation_probability']) ? (int) $cur['precipitation_probability'] : null),
                'rain_mm' => isset($cur['rain']) ? round((float) $cur['rain'], 1) : null,
                'next_6h_rain_mm' => $hourlyRain ? round((float) max($hourlyRain), 1) : (isset($cur['rain']) ? round((float) $cur['rain'], 1) : null),
                'weather_code' => $weatherCode,
                'condition_label' => $this->weatherCodeLabel($weatherCode),
                'visibility_m' => $minVis,
                'wind_kmh' => isset($cur['wind_speed_10m']) ? round((float) $cur['wind_speed_10m'], 1) : null,
            ];
        } catch (\Throwable $e) {
            Log::info('Open-Meteo forecast unavailable: '.LogRedactor::sanitize($e->getMessage()));

            return null;
        }
    }

    private function fetchAirQuality(float $lat, float $lng): ?array
    {
        try {
            $res = Http::connectTimeout(2)->timeout(4)->get('https://air-quality-api.open-meteo.com/v1/air-quality', [
                'latitude' => round($lat, 4),
                'longitude' => round($lng, 4),
                'current' => 'us_aqi,pm2_5,pm10',
                'timezone' => 'Asia/Dhaka',
            ]);

            if (! $res->successful()) {
                return null;
            }

            $cur = $res->json('current') ?? [];
            $aqi = isset($cur['us_aqi']) ? (int) round((float) $cur['us_aqi']) : null;

            return [
                'us_aqi' => $aqi,
                'pm2_5' => isset($cur['pm2_5']) ? round((float) $cur['pm2_5'], 1) : null,
                'pm10' => isset($cur['pm10']) ? round((float) $cur['pm10'], 1) : null,
                'category_label' => $this->aqiLabel($aqi),
            ];
        } catch (\Throwable $e) {
            Log::info('Open-Meteo air-quality unavailable: '.LogRedactor::sanitize($e->getMessage()));

            return null;
        }
    }

    private function computeAdvisory(array $w, array $aq): array
    {
        $rainNow = (float) ($w['rain_mm'] ?? 0);
        $rainMax = (float) ($w['next_6h_rain_mm'] ?? 0);
        $precipMax = (int) ($w['next_6h_precip_prob_pct'] ?? ($w['precip_prob_pct'] ?? 0));
        $code = (int) ($w['weather_code'] ?? 0);
        $vis = $w['visibility_m'];
        $aqi = $aq['us_aqi'];

        $stormyCodes = [63, 65, 66, 67, 81, 82, 95, 96, 99];

        if ($rainNow >= 2.0 || $rainMax >= 2.5 || $precipMax >= 65 || in_array($code, $stormyCodes, true)) {
            return [
                'level' => 'rain',
                'label' => __('Heavy Rain Risk'),
                'recommendation' => __('Rain expected in the next 6 hours. Carry rain gear and prefer indoor venues over rooftops.'),
                'indoor_recommended' => true,
                'color' => 'amber',
            ];
        }

        if ($vis !== null && $vis < 1500) {
            return [
                'level' => 'visibility',
                'label' => __('Low Visibility'),
                'recommendation' => __('Reduced night visibility. Stick to well-lit main roads and verified transit hubs.'),
                'indoor_recommended' => false,
                'color' => 'amber',
            ];
        }

        if ($aqi !== null && $aqi >= 151) {
            return [
                'level' => 'aqi',
                'label' => __('Poor Air Quality — Indoor Venue Recommended'),
                'recommendation' => __('Elevated air pollution (US AQI :aqi). Indoor cafes and restaurants are safer than open-air spots.', ['aqi' => $aqi]),
                'indoor_recommended' => true,
                'color' => 'rose',
            ];
        }

        if ($rainNow > 0 || $precipMax >= 35) {
            return [
                'level' => 'rain_watch',
                'label' => __('Light Rain Possible'),
                'recommendation' => __('Possible light showers tonight; have an indoor backup stop ready.'),
                'indoor_recommended' => false,
                'color' => 'amber',
            ];
        }

        return [
            'level' => 'clear',
            'label' => __('Clear'),
            'recommendation' => __('Weather and air conditions look clear for evening travel in Dhaka.'),
            'indoor_recommended' => false,
            'color' => 'emerald',
        ];
    }

    private function weatherCodeLabel(?int $code): string
    {
        return match (true) {
            $code === null => __('Unavailable'),
            $code === 0 => __('Clear sky'),
            in_array($code, [1, 2, 3], true) => __('Partly cloudy'),
            in_array($code, [45, 48], true) => __('Fog / Mist'),
            in_array($code, [51, 53, 55, 56, 57], true) => __('Drizzle'),
            in_array($code, [61, 63, 65, 80, 81, 82], true) => __('Rain'),
            in_array($code, [95, 96, 99], true) => __('Thunderstorm'),
            default => __('Cloudy'),
        };
    }

    private function aqiLabel(?int $aqi): string
    {
        return match (true) {
            $aqi === null => __('Unavailable'),
            $aqi <= 50 => __('Good'),
            $aqi <= 100 => __('Moderate'),
            $aqi <= 150 => __('Unhealthy for Sensitive Groups'),
            $aqi <= 200 => __('Unhealthy'),
            $aqi <= 300 => __('Very Unhealthy'),
            default => __('Hazardous'),
        };
    }

    private function unavailableSnapshot(): array
    {
        return [
            'available' => false,
            'fetched_at' => null,
            'weather' => [
                'temperature_c' => null,
                'apparent_c' => null,
                'precip_prob_pct' => null,
                'next_6h_precip_prob_pct' => null,
                'rain_mm' => null,
                'next_6h_rain_mm' => null,
                'weather_code' => null,
                'condition_label' => __('Unavailable'),
                'visibility_m' => null,
                'wind_kmh' => null,
            ],
            'air_quality' => [
                'us_aqi' => null,
                'pm2_5' => null,
                'pm10' => null,
                'category_label' => __('Unavailable'),
            ],
            'advisory' => [
                'level' => 'unavailable',
                'label' => __('Live Data Offline'),
                'recommendation' => __('Live weather and AQI updates are currently unavailable.'),
                'indoor_recommended' => false,
                'color' => 'slate',
            ],
        ];
    }
}
