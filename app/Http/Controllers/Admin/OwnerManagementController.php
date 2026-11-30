<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\VenueOwnerProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OwnerManagementController extends Controller
{
    public function index(Request $request): View
    {
        $profiles = VenueOwnerProfile::with(['user.roles', 'reviewer'])
            ->when($request->filled('q'), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', '%'.$request->q.'%')->orWhere('email', 'like', '%'.$request->q.'%')))
            ->when($request->filled('status'), fn ($q) => $q->where('verification_status', $request->status))
            ->latest()->paginate(25)->withQueryString();

        return view('admin.owners', compact('profiles'));
    }

    public function approve(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isVenueOwner(), 404);
        DB::transaction(function () use ($request, $user) {
            $user->ownerProfile()->update(['verification_status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
            AuditLog::record($request->user()->id, 'venue_owner.approved', ['user_id' => $user->id]);
        });

        return back()->with('status', __('Venue owner approved.'));
    }

    public function reject(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        abort_unless($user->isVenueOwner(), 404);
        DB::transaction(function () use ($request, $user, $data) {
            $user->ownerProfile()->update(['verification_status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => $data['reason']]);
            AuditLog::record($request->user()->id, 'venue_owner.rejected', ['user_id' => $user->id, 'reason' => $data['reason']]);
        });

        return back()->with('status', __('Venue owner rejected.'));
    }

    public function suspend(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        abort_unless($user->isVenueOwner(), 404);
        abort_if($user->admin_managed, 422);
        DB::transaction(function () use ($request, $user, $data) {
            $user->update(['is_banned' => true, 'ban_reason' => $data['reason']]);
            $user->ownerProfile()->update(['verification_status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => $data['reason']]);
            AuditLog::record($request->user()->id, 'venue_owner.suspended', ['user_id' => $user->id, 'reason' => $data['reason']]);
        });

        return back()->with('status', __('Venue owner suspended.'));
    }
}
