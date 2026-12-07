<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Vendor\Concerns\ResolvesVendorProfile;
use App\Models\VendorDeal;
use App\Models\VendorDealClaim;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DealController extends Controller
{
    use ResolvesVendorProfile;

    public function index(Request $request): View
    {
        $profile = $this->resolveVendorProfile($request);

        $deals = $profile->deals()
            ->withCount([
                'claims',
                'claims as redeemed_count' => fn ($q) => $q->where('status', 'redeemed'),
            ])
            ->latest()
            ->get();

        $recentClaims = VendorDealClaim::whereHas('deal', fn ($q) => $q->where('vendor_profile_id', $profile->id))
            ->with(['deal:id,title,discount_label', 'user:id,name'])
            ->latest()
            ->limit(15)
            ->get();

        return view('vendor.deals.index', [
            'profile' => $profile,
            'deals' => $deals,
            'recentClaims' => $recentClaims,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'discount_label' => ['required', 'string', 'max:60'],
            'duration_hours' => ['required', 'integer', 'between:1,72'],
            'max_claims' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $startsAt = now();
        $endsAt = now()->addHours((int) $validated['duration_hours']);

        $profile->deals()->create([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'discount_label' => $validated['discount_label'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'max_claims' => $validated['max_claims'] ?? null,
            'is_active' => true,
        ]);

        return back()->with('status', __('Flash deal created and active now.'));
    }

    public function toggle(Request $request, VendorDeal $deal): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);
        abort_unless($deal->vendor_profile_id === $profile->id, 403);

        $deal->update(['is_active' => ! $deal->is_active]);

        return back()->with('status', $deal->is_active ? __('Flash deal activated.') : __('Flash deal paused.'));
    }

    public function redeem(Request $request): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);

        $validated = $request->validate([
            'claim_code' => ['required', 'string', 'max:24'],
        ]);

        $code = strtoupper(trim($validated['claim_code']));

        $claim = VendorDealClaim::where('claim_code', $code)
            ->whereHas('deal', fn ($q) => $q->where('vendor_profile_id', $profile->id))
            ->with(['deal', 'user:id,name'])
            ->first();

        if (! $claim) {
            return back()->withErrors(['claim_code' => __('Deal claim code not found for your stall.')]);
        }

        if ($claim->status === 'redeemed') {
            return back()->withErrors(['claim_code' => __('This deal code was already redeemed.')]);
        }

        if ($claim->deal->ends_at->isPast()) {
            $claim->update(['status' => 'expired']);

            return back()->withErrors(['claim_code' => __('This flash deal has expired.')]);
        }

        DB::transaction(function () use ($claim) {
            $updated = VendorDealClaim::where('id', $claim->id)
                ->where('status', 'claimed')
                ->update([
                    'status' => 'redeemed',
                    'redeemed_at' => now(),
                ]);

            if ($updated === 0) {
                abort(409, __('Deal code already redeemed.'));
            }
        });

        return back()->with('status', __('Redeemed :code (:title) for :customer!', [
            'code' => $claim->claim_code,
            'title' => $claim->deal->title,
            'customer' => $claim->user?->name ?? __('Customer'),
        ]));
    }
}
