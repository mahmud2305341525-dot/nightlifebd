<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EventVendorBooth;
use App\Models\VendorProfile;
use App\Support\PortableQuery;
use App\Support\PublicCatalogCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class VendorModerationController extends Controller
{
    public function index(Request $request): View
    {
        $vendors = VendorProfile::with(['user:id,name,email,is_banned', 'approver:id,name'])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = trim((string) $request->q);
                $query->where(function ($sub) use ($term) {
                    PortableQuery::whereContains($sub, 'stall_name', $term);
                    PortableQuery::orWhereContains($sub, 'service_area', $term);
                    $sub->orWhereHas('user', function ($u) use ($term) {
                        PortableQuery::whereContains($u, 'name', $term);
                        PortableQuery::orWhereContains($u, 'email', $term);
                    });
                });
            })
            ->when($request->filled('status'), fn ($q) => $q->where('verification_status', $request->status))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $booths = EventVendorBooth::with(['event:id,title,area,starts_at', 'vendorProfile:id,stall_name,service_area'])
            ->latest()
            ->limit(30)
            ->get();

        return view('admin.vendors.index', compact('vendors', 'booths'));
    }

    public function approve(Request $request, VendorProfile $vendor): RedirectResponse
    {
        $vendor->loadMissing('user');

        DB::transaction(function () use ($request, $vendor) {
            if ($vendor->user && ! $vendor->user->hasRole('vendor')) {
                $vendor->user->assignRole(Role::findOrCreate('vendor'));
            }

            $vendor->update([
                'verification_status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            AuditLog::record($request->user()->id, 'vendor.approved', [
                'vendor_profile_id' => $vendor->id,
                'user_id' => $vendor->user_id,
            ]);
        });

        return back()->with('status', __('Vendor stall approved.'));
    }

    public function reject(Request $request, VendorProfile $vendor): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        DB::transaction(function () use ($request, $vendor, $data) {
            $vendor->update([
                'verification_status' => 'rejected',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => $data['reason'],
                'is_live' => false,
                'live_until' => null,
            ]);

            AuditLog::record($request->user()->id, 'vendor.rejected', [
                'vendor_profile_id' => $vendor->id,
                'user_id' => $vendor->user_id,
                'reason' => $data['reason'],
            ]);
        });

        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Vendor stall rejected.'));
    }

    public function suspend(Request $request, VendorProfile $vendor): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        DB::transaction(function () use ($request, $vendor, $data) {
            $vendor->update([
                'verification_status' => 'suspended',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => $data['reason'],
                'is_live' => false,
                'live_until' => null,
            ]);

            AuditLog::record($request->user()->id, 'vendor.suspended', [
                'vendor_profile_id' => $vendor->id,
                'user_id' => $vendor->user_id,
                'reason' => $data['reason'],
            ]);
        });

        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Vendor stall suspended.'));
    }

    public function approveBooth(Request $request, EventVendorBooth $booth): RedirectResponse
    {
        $outcome = DB::transaction(function () use ($request, $booth) {
            $locked = EventVendorBooth::whereKey($booth->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return 'paid';
            }

            $locked->update(['status' => 'approved']);

            AuditLog::record($request->user()->id, 'vendor_booth.approved', [
                'booth_id' => $locked->id,
                'event_id' => $locked->event_id,
                'vendor_profile_id' => $locked->vendor_profile_id,
            ]);

            return 'ok';
        }, 3);

        if ($outcome === 'paid') {
            return back()->with('error', __('Settled booths cannot be reset to approved.'));
        }

        return back()->with('status', __('Event vendor booth approved.'));
    }

    public function rejectBooth(Request $request, EventVendorBooth $booth): RedirectResponse
    {
        $outcome = DB::transaction(function () use ($request, $booth) {
            $locked = EventVendorBooth::whereKey($booth->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return 'paid';
            }

            $locked->update(['status' => 'rejected']);

            AuditLog::record($request->user()->id, 'vendor_booth.rejected', [
                'booth_id' => $locked->id,
                'event_id' => $locked->event_id,
                'vendor_profile_id' => $locked->vendor_profile_id,
            ]);

            return 'ok';
        }, 3);

        if ($outcome === 'paid') {
            return back()->with('error', __('Settled booths cannot be rejected.'));
        }

        return back()->with('status', __('Event vendor booth rejected.'));
    }
}
