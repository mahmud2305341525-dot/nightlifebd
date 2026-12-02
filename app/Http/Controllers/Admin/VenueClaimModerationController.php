<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\VenueClaim;
use App\Models\VenueOwnerProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class VenueClaimModerationController extends Controller
{
    public function index(): View
    {
        return view('admin.venue-claims', [
            'claims' => VenueClaim::with(['venue', 'user'])->where('status', 'pending')->latest()->paginate(20),
        ]);
    }

    public function approve(Request $request, VenueClaim $claim): RedirectResponse
    {
        DB::transaction(function () use ($request, $claim) {
            $lockedClaim = VenueClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedClaim->status === 'pending', 422, __('Only pending venue claims can be approved.'));

            $lockedClaim->update(['status' => 'approved', 'reviewed_at' => now()]);
            $user = $lockedClaim->user;
            abort_if(! $user || $user->is_banned, 422, __('Cannot approve venue claim for a banned or deleted account.'));

            $lockedClaim->venue->update([
                'owner_id' => $lockedClaim->user_id,
                'verification_level' => 'owner_verified',
            ]);
            $lockedClaim->venue->claims()->where('status', 'pending')->update(['status' => 'withdrawn', 'reviewed_at' => now()]);
            if (! $user->hasRole('venue_partner')) {
                $user->assignRole('venue_partner');
            }
            $profile = VenueOwnerProfile::firstOrCreate(
                ['user_id' => $user->id],
                ['business_name' => $lockedClaim->venue->name, 'phone' => $lockedClaim->phone ?: '', 'verification_status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]
            );
            $profile->update(['verification_status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
            AuditLog::record($request->user()->id, 'venue_claim.approved', [
                'claim_id' => $lockedClaim->id,
                'venue_id' => $lockedClaim->venue_id,
            ]);
        }, 3);

        return back()->with('status', __('Venue claim approved.'));
    }

    public function reject(Request $request, VenueClaim $claim): RedirectResponse
    {
        DB::transaction(function () use ($request, $claim) {
            $lockedClaim = VenueClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedClaim->status === 'pending', 422, __('Only pending venue claims can be rejected.'));

            $lockedClaim->update(['status' => 'rejected', 'reviewed_at' => now()]);
            AuditLog::record($request->user()->id, 'venue_claim.rejected', [
                'claim_id' => $lockedClaim->id,
                'venue_id' => $lockedClaim->venue_id,
            ]);
        }, 3);

        return back()->with('status', __('Venue claim rejected.'));
    }
}
