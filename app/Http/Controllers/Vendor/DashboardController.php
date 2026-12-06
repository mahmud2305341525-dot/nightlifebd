<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\VendorDealClaim;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Support\Geo;
use App\Support\PublicCatalogCache;
use App\Support\SimpleQrSvg;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $availableMenuCount = $profile->menuItems()->where('is_available', true)->count();
        $totalMenuCount = $profile->menuItems()->count();
        $activeDealsCount = $profile->deals()->activeNow()->count();
        $redeemedDealsCount = VendorDealClaim::whereHas('deal', fn ($q) => $q->where('vendor_profile_id', $profile->id))
            ->where('status', 'redeemed')
            ->count();
        $boothsApprovedOrPaid = $profile->booths()->whereIn('status', ['approved', 'paid'])->count();
        $activeQueueCount = $profile->pickupOrders()->whereIn('status', VendorPickupOrder::ACTIVE_STATUSES)->count();
        $avgHygiene = $profile->averageHygieneRating();
        $avgSafety = $profile->averageSafetyRating();
        $reviewCount = $profile->reviews()->count();

        $recentFeedback = $profile->reviews()->with('user:id,name')->latest()->limit(5)->get();

        return view('vendor.dashboard', [
            'profile' => $profile,
            'presets' => VendorProfile::DHAKA_PRESETS,
            'crowdLevels' => VendorProfile::CROWD_LEVELS,
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
            'kpis' => [
                'available_menu' => $availableMenuCount,
                'total_menu' => $totalMenuCount,
                'active_deals' => $activeDealsCount,
                'redeemed_deals' => $redeemedDealsCount,
                'approved_booths' => $boothsApprovedOrPaid,
                'active_queue' => $activeQueueCount,
                'avg_hygiene' => $avgHygiene,
                'avg_safety' => $avgSafety,
                'review_count' => $reviewCount,
            ],
            'recentFeedback' => $recentFeedback,
        ]);
    }

    public function live(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $presetCoords = VendorProfile::DHAKA_PRESETS[$profile->service_area] ?? null;
        $refLat = (float) ($profile->live_lat ?? ($presetCoords['lat'] ?? 23.7809));
        $refLng = (float) ($profile->live_lng ?? ($presetCoords['lng'] ?? 90.4071));

        $upcomingEvents = Event::published()
            ->upcoming()
            ->with('venue:id,name,lat,lng,area')
            ->withCount([
                'vendorBooths as taken_booths_count' => fn ($q) => $q->whereIn('status', ['pending', 'approved', 'paid']),
            ])
            ->orderBy('starts_at')
            ->get();

        $concertRadarEvents = $upcomingEvents->map(function (Event $event) use ($refLat, $refLng) {
            $lat = $event->lat ?? $event->venue?->lat;
            $lng = $event->lng ?? $event->venue?->lng;
            if ($lat === null || $lng === null) {
                return null;
            }

            $totalSlots = (int) $event->vendor_booth_slots;
            $remainingSlots = $totalSlots > 0 ? max(0, $totalSlots - (int) ($event->taken_booths_count ?? 0)) : 0;
            $distanceKm = round(Geo::distance($refLat, $refLng, (float) $lat, (float) $lng) / 1000, 1);

            return [
                'id' => $event->id,
                'title' => $event->title,
                'area' => $event->area ?: ($event->venue?->area ?? 'Dhaka'),
                'starts_at_label' => $event->starts_at?->format('D, d M · h:i A') ?? '',
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'total_slots' => $totalSlots,
                'remaining_slots' => $remainingSlots,
                'distance_km' => $distanceKm,
                'events_url' => route('vendor.events.index'),
            ];
        })->filter()->values();

        $closestConcerts = $concertRadarEvents->sortBy('distance_km')->take(4)->values();

        return view('vendor.live', [
            'profile' => $profile,
            'presets' => VendorProfile::DHAKA_PRESETS,
            'crowdLevels' => VendorProfile::CROWD_LEVELS,
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
            'concertRadarEvents' => $concertRadarEvents,
            'closestConcerts' => $closestConcerts,
        ]);
    }

    public function startLive(Request $request): RedirectResponse
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $validated = $request->validate([
            'preset_area' => ['nullable', 'string', Rule::in(array_keys(VendorProfile::DHAKA_PRESETS))],
            'live_lat' => ['nullable', 'numeric', 'between:'.VendorProfile::DHAKA_MIN_LAT.','.VendorProfile::DHAKA_MAX_LAT],
            'live_lng' => ['nullable', 'numeric', 'between:'.VendorProfile::DHAKA_MIN_LNG.','.VendorProfile::DHAKA_MAX_LNG],
            'live_area_label' => ['nullable', 'string', 'max:100'],
            'live_crowd_level' => ['required', Rule::in(array_keys(VendorProfile::CROWD_LEVELS))],
            'prep_time_minutes' => ['nullable', 'integer', 'between:1,120'],
            'live_announcement' => ['nullable', 'string', 'max:140'],
            'duration_hours' => ['required', 'integer', 'between:1,12'],
            'safety_badges' => ['nullable', 'array'],
            'safety_badges.*' => ['string', Rule::in(array_keys(VendorProfile::SAFETY_BADGES))],
        ]);

        $lat = isset($validated['live_lat']) ? (float) $validated['live_lat'] : null;
        $lng = isset($validated['live_lng']) ? (float) $validated['live_lng'] : null;
        $areaLabel = trim((string) ($validated['live_area_label'] ?? ''));

        if (($lat === null || $lng === null) && ! empty($validated['preset_area'])) {
            $preset = VendorProfile::DHAKA_PRESETS[$validated['preset_area']];
            $lat = $preset['lat'];
            $lng = $preset['lng'];
            if ($areaLabel === '') {
                $areaLabel = $validated['preset_area'];
            }
        }

        if ($lat === null || $lng === null) {
            return back()->withErrors([
                'live_lat' => __('Please capture GPS coordinates or select a Dhaka neighborhood preset within Dhaka city bounds.'),
            ])->withInput();
        }

        if ($areaLabel === '') {
            $areaLabel = $validated['preset_area'] ?? $profile->service_area;
        }

        $hours = (int) $validated['duration_hours'];
        $announcement = trim((string) ($validated['live_announcement'] ?? ''));

        $profile->update([
            'is_live' => true,
            'live_lat' => round($lat, 7),
            'live_lng' => round($lng, 7),
            'live_area_label' => $areaLabel,
            'live_crowd_level' => $validated['live_crowd_level'],
            'prep_time_minutes' => isset($validated['prep_time_minutes']) ? (int) $validated['prep_time_minutes'] : ($profile->prep_time_minutes ?? 10),
            'live_announcement' => $announcement !== '' ? $announcement : null,
            'live_started_at' => now(),
            'live_until' => now()->addHours($hours),
            'safety_badges' => array_values($validated['safety_badges'] ?? []),
        ]);

        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Stall is now LIVE until :time.', ['time' => $profile->live_until->format('h:i A, d M')]));
    }

    public function updateLiveStatus(Request $request): RedirectResponse|JsonResponse
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $validated = $request->validate([
            'prep_time_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,120'],
            'live_announcement' => ['sometimes', 'nullable', 'string', 'max:140'],
            'clear_announcement' => ['sometimes', 'boolean'],
        ]);

        $updates = [];

        if (array_key_exists('prep_time_minutes', $validated) && $validated['prep_time_minutes'] !== null) {
            $updates['prep_time_minutes'] = (int) $validated['prep_time_minutes'];
        }

        if ($request->boolean('clear_announcement')) {
            $updates['live_announcement'] = null;
        } elseif (array_key_exists('live_announcement', $validated)) {
            $trimmed = trim((string) ($validated['live_announcement'] ?? ''));
            $updates['live_announcement'] = $trimmed !== '' ? $trimmed : null;
        }

        if ($updates !== []) {
            $profile->update($updates);
            PublicCatalogCache::forgetHeatmap();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'prep_time_minutes' => $profile->prep_time_minutes ?? 10,
                'live_announcement' => $profile->live_announcement,
            ]);
        }

        return back()->with('status', __('Live stall prep time and announcement updated.'));
    }

    public function counterKit(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();
        $publicUrl = route('vendors.show', $profile);

        return view('vendor.counter-kit', [
            'profile' => $profile,
            'publicUrl' => $publicUrl,
            'menuQrSvg' => SimpleQrSvg::render($publicUrl, 220),
        ]);
    }

    public function stopLive(Request $request): RedirectResponse
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $profile->update([
            'is_live' => false,
            'live_until' => null,
        ]);

        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Stall closed. You are no longer shown as live tonight.'));
    }

    public function feedback(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $reviews = $profile->reviews()->with('user:id,name')->latest()->paginate(20);

        return view('vendor.feedback', [
            'profile' => $profile,
            'reviews' => $reviews,
            'avgHygiene' => $profile->averageHygieneRating(),
            'avgSafety' => $profile->averageSafetyRating(),
        ]);
    }
}
