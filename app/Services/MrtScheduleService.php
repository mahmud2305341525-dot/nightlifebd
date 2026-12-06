<?php

namespace App\Services;

use App\Support\Geo;
use App\Support\PublicCatalogCache;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class MrtScheduleService
{
    public const TIMEZONE = 'Asia/Dhaka';

    public const CLOSING_SOON_MINUTES = 45;

    /**
     * Compute real-time Dhaka MRT Line 6 operating status and countdowns.
     *
     * Saturday–Thursday: Uttara North -> Motijheel 07:10–21:50, Motijheel -> Uttara North 07:50–22:30.
     * Friday:            Uttara North -> Motijheel 15:00–21:50, Motijheel -> Uttara North 15:20–22:30.
     *
     * @return array{
     *     status: string,
     *     status_label: string,
     *     checked_at_label: string,
     *     is_friday: bool,
     *     directions: array<string, array{
     *         key: string,
     *         label: string,
     *         first_train: string,
     *         last_train: string,
     *         is_open: bool,
     *         is_closing_soon: bool,
     *         minutes_left: int
     *     }>,
     *     next_opening_at: ?string,
     *     next_opening_label: ?string,
     *     nearest_station: ?array{name: string, lat: float, lng: float, distance_m: int},
     *     recommend_road_route: bool
     * }
     */
    public function status(?CarbonInterface $now = null, ?float $lat = null, ?float $lng = null): array
    {
        $dhakaNow = ($now ? Carbon::instance($now) : now())->copy()->setTimezone(self::TIMEZONE);
        $isFriday = $dhakaNow->isFriday();

        $schedule = [
            'uttara_to_motijheel' => [
                'label' => __('Uttara North → Motijheel'),
                'open' => $isFriday ? '15:00' : '07:10',
                'close' => '21:50',
            ],
            'motijheel_to_uttara' => [
                'label' => __('Motijheel → Uttara North'),
                'open' => $isFriday ? '15:20' : '07:50',
                'close' => '22:30',
            ],
        ];

        $directions = [];
        $activeMinutes = [];

        foreach ($schedule as $key => $window) {
            $openAt = $dhakaNow->copy()->setTimeFromTimeString($window['open'].':00');
            $closeAt = $dhakaNow->copy()->setTimeFromTimeString($window['close'].':00');

            $isOpen = $dhakaNow->greaterThanOrEqualTo($openAt) && $dhakaNow->lessThan($closeAt);
            $minutesLeft = $isOpen ? (int) max(1, (int) ceil($dhakaNow->diffInSeconds($closeAt) / 60)) : 0;
            if ($isOpen) {
                $activeMinutes[] = $minutesLeft;
            }

            $directions[$key] = [
                'key' => $key,
                'label' => $window['label'],
                'first_train' => $window['open'],
                'last_train' => $window['close'],
                'is_open' => $isOpen,
                'is_closing_soon' => $isOpen && $minutesLeft <= self::CLOSING_SOON_MINUTES,
                'minutes_left' => $minutesLeft,
            ];
        }

        if ($activeMinutes === []) {
            $overallStatus = 'closed';
            $statusLabel = __('Closed');
            $nextOpening = $this->computeNextOpening($dhakaNow);
        } elseif (min($activeMinutes) <= self::CLOSING_SOON_MINUTES) {
            $overallStatus = 'closing_soon';
            $statusLabel = __('Closing Soon');
            $nextOpening = null;
        } else {
            $overallStatus = 'running';
            $statusLabel = __('Running');
            $nextOpening = null;
        }

        $nearestStation = null;
        if ($lat !== null && $lng !== null) {
            $nearestStation = PublicCatalogCache::safeHavens()
                ->where('type', 'transit_hub')
                ->map(fn ($h) => [
                    'name' => $h->name,
                    'lat' => (float) $h->lat,
                    'lng' => (float) $h->lng,
                    'distance_m' => (int) round(Geo::distance($lat, $lng, (float) $h->lat, (float) $h->lng)),
                ])
                ->sortBy('distance_m')
                ->first();
        }

        return [
            'status' => $overallStatus,
            'status_label' => $statusLabel,
            'checked_at_label' => $dhakaNow->format('D, h:i A'),
            'is_friday' => $isFriday,
            'directions' => $directions,
            'next_opening_at' => $nextOpening?->toIso8601String(),
            'next_opening_label' => $nextOpening?->format('D, h:i A'),
            'nearest_station' => $nearestStation,
            'recommend_road_route' => in_array($overallStatus, ['closing_soon', 'closed'], true),
        ];
    }

    private function computeNextOpening(Carbon $dhakaNow): Carbon
    {
        $todayOpenStr = $dhakaNow->isFriday() ? '15:00:00' : '07:10:00';
        $todayOpen = $dhakaNow->copy()->setTimeFromTimeString($todayOpenStr);

        if ($dhakaNow->lessThan($todayOpen)) {
            return $todayOpen;
        }

        $tomorrow = $dhakaNow->copy()->addDay();
        $tomorrowOpenStr = $tomorrow->isFriday() ? '15:00:00' : '07:10:00';

        return $tomorrow->setTimeFromTimeString($tomorrowOpenStr);
    }
}
