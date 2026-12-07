<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\VenueOwnerProfile;
use App\Services\StaffAuthorizationService;
use App\Support\PortableQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class OwnerManagementController extends Controller
{
    public function index(Request $request): View
    {
        $profiles = VenueOwnerProfile::with(['user.roles', 'reviewer'])
            ->when($request->filled('q'), fn ($q) => $q->whereHas('user', function ($u) use ($request) {
                $term = trim((string) $request->q);
                PortableQuery::whereContains($u, 'name', $term);
                PortableQuery::orWhereContains($u, 'email', $term);
            }))
            ->when($request->filled('status'), fn ($q) => $q->where('verification_status', $request->status))
            ->latest()->paginate(25)->withQueryString();

        return view('admin.owners', compact('profiles'));
    }

    public function approve(Request $request, User $user, StaffAuthorizationService $staffAuth): RedirectResponse
    {
        abort_unless($user->isVenueOwner() || $user->ownerProfile()->exists(), 404);
        $staffAuth->assertCanReviewOwner($request->user(), $user, requireNotBanned: true);

        DB::transaction(function () use ($request, $user) {
            if (! $user->hasRole('venue_partner')) {
                $user->assignRole(Role::findOrCreate('venue_partner'));
            }
            $user->ownerProfile()->update(['verification_status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
            AuditLog::record($request->user()->id, 'venue_owner.approved', ['user_id' => $user->id]);
        });

        return back()->with('status', __('Venue owner approved.'));
    }

    public function reject(Request $request, User $user, StaffAuthorizationService $staffAuth): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        abort_unless($user->isVenueOwner() || $user->ownerProfile()->exists(), 404);
        $staffAuth->assertCanReviewOwner($request->user(), $user);

        DB::transaction(function () use ($request, $user, $data) {
            if ($user->hasRole('venue_partner')) {
                $user->removeRole('venue_partner');
            }
            $user->ownerProfile()->update(['verification_status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => $data['reason']]);
            AuditLog::record($request->user()->id, 'venue_owner.rejected', ['user_id' => $user->id, 'reason' => $data['reason']]);
        });

        return back()->with('status', __('Venue owner rejected.'));
    }

    public function suspend(Request $request, User $user, StaffAuthorizationService $staffAuth): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        abort_unless($user->isVenueOwner() || $user->ownerProfile()->exists(), 404);
        $staffAuth->assertCanBanOrSuspend($request->user(), $user);

        DB::transaction(function () use ($request, $user, $data, $staffAuth) {
            if ($user->hasRole('venue_partner')) {
                $user->removeRole('venue_partner');
            }
            $user->forceFill(['is_banned' => true, 'ban_reason' => $data['reason']])->save();
            $staffAuth->revokeSessions($user);
            $user->ownerProfile()->update(['verification_status' => 'suspended', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => $data['reason']]);
            AuditLog::record($request->user()->id, 'venue_owner.suspended', ['user_id' => $user->id, 'reason' => $data['reason']]);
        }, 3);

        return back()->with('status', __('Venue owner suspended.'));
    }
}
