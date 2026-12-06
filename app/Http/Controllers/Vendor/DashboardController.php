<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\VendorDealClaim;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Support\PublicCatalogCache;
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

        return view('vendor.live', [
            'profile' => $profile,
            'presets' => VendorProfile::DHAKA_PRESETS,
            'crowdLevels' => VendorProfile::CROWD_LEVELS,
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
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

        $profile->update([
            'is_live' => true,
            'live_lat' => round($lat, 7),
            'live_lng' => round($lng, 7),
            'live_area_label' => $areaLabel,
            'live_crowd_level' => $validated['live_crowd_level'],
            'live_started_at' => now(),
            'live_until' => now()->addHours($hours),
            'safety_badges' => array_values($validated['safety_badges'] ?? []),
        ]);

        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Stall is now LIVE until :time.', ['time' => $profile->live_until->format('h:i A, d M')]));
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
