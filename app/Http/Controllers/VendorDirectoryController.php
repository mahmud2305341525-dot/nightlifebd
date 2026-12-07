<?php

namespace App\Http\Controllers;

use App\Models\VendorDeal;
use App\Models\VendorDealClaim;
use App\Models\VendorProfile;
use App\Models\VendorReview;
use App\Support\PortableQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class VendorDirectoryController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->only(['q', 'live', 'bangla_qr', 'vendor_type', 'area', 'max_budget', 'badge']);

        $query = VendorProfile::query()
            ->approved()
            ->with(['menuItems' => fn ($q) => $q->where('is_available', true)])
            ->withAvg('reviews as reviews_avg_hygiene_rating', 'hygiene_rating')
            ->withAvg('reviews as reviews_avg_safety_rating', 'safety_rating')
            ->withCount('reviews')
            ->withCount(['deals as active_deals_count' => fn ($q) => $q->activeNow()]);

        if (! empty($filters['live'])) {
            $query->currentlyLive();
        }

        if (! empty($filters['bangla_qr'])) {
            $query->where('accepts_bangla_qr', true);
        }

        if (! empty($filters['vendor_type']) && array_key_exists($filters['vendor_type'], VendorProfile::VENDOR_TYPES)) {
            $query->where('vendor_type', $filters['vendor_type']);
        }

        if (! empty($filters['area']) && trim((string) $filters['area']) !== '') {
            $area = trim((string) $filters['area']);
            $query->where(function ($q) use ($area) {
                $q->where('service_area', $area);
                PortableQuery::orWhereContains($q, 'live_area_label', $area);
            });
        }

        if (! empty($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = trim((string) $filters['q']);
            $query->where(function ($q) use ($term) {
                PortableQuery::whereContains($q, 'stall_name', $term);
                PortableQuery::orWhereContains($q, 'service_area', $term);
                PortableQuery::orWhereContains($q, 'description', $term);
            });
        }

        if (isset($filters['max_budget']) && is_numeric($filters['max_budget']) && (int) $filters['max_budget'] > 0) {
            $maxBudget = (int) $filters['max_budget'];
            $query->whereHas('menuItems', function ($q) use ($maxBudget) {
                $q->where('is_available', true)->where('price_bdt', '<=', $maxBudget);
            });
        }

        if (! empty($filters['badge']) && array_key_exists($filters['badge'], VendorProfile::SAFETY_BADGES)) {
            $query->whereJsonContains('safety_badges', $filters['badge']);
        }

        $vendors = $query
            ->orderByDesc('is_live')
            ->orderByDesc('reviews_avg_safety_rating')
            ->paginate(12)
            ->withQueryString();

        return view('vendors.index', [
            'vendors' => $vendors,
            'filters' => $filters,
            'vendorTypes' => VendorProfile::VENDOR_TYPES,
            'areas' => array_keys(VendorProfile::DHAKA_PRESETS),
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
        ]);
    }

    public function show(Request $request, VendorProfile $vendor): View
    {
        abort_unless($vendor->verification_status === 'approved', 404);

        $vendor->load([
            'menuItems',
            'deals' => fn ($q) => $q->activeNow()->withCount('claims'),
            'reviews' => fn ($q) => $q->with('user:id,name')->latest(),
        ]);

        $myClaims = collect();
        $myReview = null;

        if ($request->user() && ! $request->user()->hasRole('vendor')) {
            $dealIds = $vendor->deals->pluck('id');
            if ($dealIds->isNotEmpty()) {
                $myClaims = VendorDealClaim::whereIn('vendor_deal_id', $dealIds)
                    ->where('user_id', $request->user()->id)
                    ->get()
                    ->keyBy('vendor_deal_id');
            }
            $myReview = $vendor->reviews->firstWhere('user_id', $request->user()->id);
        }

        $presetCoords = VendorProfile::DHAKA_PRESETS[$vendor->service_area] ?? null;
        $routeLat = $vendor->live_lat ?? ($presetCoords['lat'] ?? null);
        $routeLng = $vendor->live_lng ?? ($presetCoords['lng'] ?? null);

        return view('vendors.show', [
            'vendor' => $vendor,
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
            'myClaims' => $myClaims,
            'myReview' => $myReview,
            'routeLat' => $routeLat,
            'routeLng' => $routeLng,
            'avgHygiene' => $vendor->averageHygieneRating(),
            'avgSafety' => $vendor->averageSafetyRating(),
        ]);
    }

    public function claimDeal(Request $request, VendorDeal $deal): RedirectResponse
    {
        $deal->loadMissing('vendorProfile');
        abort_unless($deal->vendorProfile?->verification_status === 'approved', 404);

        if (! $deal->is_active || $deal->starts_at->isFuture() || $deal->ends_at->isPast()) {
            return back()->with('error', __('This flash deal is no longer active.'));
        }

        $user = $request->user();

        $result = DB::transaction(function () use ($deal, $user) {
            $existing = VendorDealClaim::where('vendor_deal_id', $deal->id)
                ->where('user_id', $user->id)
                ->first();
            if ($existing) {
                return ['status' => 'existing', 'claim' => $existing];
            }

            $lockedDeal = VendorDeal::where('id', $deal->id)->lockForUpdate()->firstOrFail();
            if ($lockedDeal->max_claims !== null && $lockedDeal->claims()->count() >= $lockedDeal->max_claims) {
                return ['status' => 'full', 'claim' => null];
            }

            $claim = VendorDealClaim::create([
                'vendor_deal_id' => $deal->id,
                'user_id' => $user->id,
                'claim_code' => VendorDealClaim::generateUniqueCode(),
                'status' => 'claimed',
            ]);

            return ['status' => 'created', 'claim' => $claim];
        });

        if ($result['status'] === 'full') {
            return back()->with('error', __('All claim codes for this flash deal have been taken.'));
        }

        return back()->with('status', __('Your deal code is :code. Show it at the stall before expiry.', [
            'code' => $result['claim']->claim_code,
        ]));
    }

    public function storeReview(Request $request, VendorProfile $vendor): RedirectResponse
    {
        abort_unless($vendor->verification_status === 'approved', 404);

        $validated = $request->validate([
            'hygiene_rating' => ['required', 'integer', 'between:1,5'],
            'safety_rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        VendorReview::updateOrCreate(
            [
                'vendor_profile_id' => $vendor->id,
                'user_id' => $request->user()->id,
            ],
            [
                'hygiene_rating' => (int) $validated['hygiene_rating'],
                'safety_rating' => (int) $validated['safety_rating'],
                'comment' => $validated['comment'] ?? null,
            ]
        );

        return back()->with('status', __('Thank you! Your hygiene & safety rating was saved.'));
    }
}
