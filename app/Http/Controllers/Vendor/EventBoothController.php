<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventVendorBooth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class EventBoothController extends Controller
{
    public function index(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $events = Event::published()
            ->upcoming()
            ->where('vendor_booth_slots', '>', 0)
            ->withCount([
                'vendorBooths as taken_booths_count' => fn ($q) => $q->whereIn('status', ['pending', 'approved', 'paid']),
            ])
            ->orderBy('starts_at')
            ->get();

        $myBooths = $profile->booths()
            ->with('event')
            ->latest()
            ->get()
            ->keyBy('event_id');

        return view('vendor.events.index', [
            'profile' => $profile,
            'events' => $events,
            'myBooths' => $myBooths,
        ]);
    }

    public function apply(Request $request, Event $event): RedirectResponse
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        if ($event->status !== 'published' || (int) $event->vendor_booth_slots <= 0) {
            return back()->with('error', __('This event is not accepting vendor booths.'));
        }

        $validated = $request->validate([
            'booth_label' => ['nullable', 'string', 'max:60'],
        ]);

        $created = DB::transaction(function () use ($event, $profile, $validated) {
            $existing = EventVendorBooth::where('event_id', $event->id)
                ->where('vendor_profile_id', $profile->id)
                ->first();
            if ($existing) {
                return null;
            }

            $taken = EventVendorBooth::where('event_id', $event->id)
                ->whereIn('status', ['pending', 'approved', 'paid'])
                ->count();
            if ($taken >= (int) $event->vendor_booth_slots) {
                return false;
            }

            return EventVendorBooth::create([
                'event_id' => $event->id,
                'vendor_profile_id' => $profile->id,
                'booth_label' => $validated['booth_label'] ?? $profile->stall_name,
                'fee_bdt' => (int) $event->vendor_booth_fee_bdt,
                'status' => 'pending',
                'pass_code' => EventVendorBooth::generateUniquePassCode(),
            ]);
        });

        if ($created === null) {
            return back()->with('error', __('You have already applied for a booth at this event.'));
        }

        if ($created === false) {
            return back()->with('error', __('All vendor booth slots for this event are currently full.'));
        }

        return back()->with('status', __('Booth application submitted. Pending organizer/admin approval.'));
    }

    public function pay(Request $request, EventVendorBooth $booth): RedirectResponse
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();
        abort_unless($booth->vendor_profile_id === $profile->id, 403);

        if ($booth->status === 'paid') {
            return back()->with('status', __('Booth fee is already paid.'));
        }

        if ($booth->status !== 'approved') {
            return back()->with('error', __('Booth payment is only available after moderator approval.'));
        }

        $ref = 'VPAY-'.strtoupper(Str::random(8));
        $booth->update([
            'status' => 'paid',
            'payment_reference' => $ref,
            'paid_at' => now(),
        ]);

        AuditLog::record($request->user()->id, 'vendor_booth.paid', [
            'booth_id' => $booth->id,
            'event_id' => $booth->event_id,
            'fee_bdt' => $booth->fee_bdt,
            'reference' => $ref,
        ]);

        return back()->with('status', __('Booth fee confirmed! Your QR Vendor Stall Pass is ready.'));
    }

    public function pass(Request $request, EventVendorBooth $booth): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();
        abort_unless($booth->vendor_profile_id === $profile->id, 403);
        abort_unless(in_array($booth->status, ['approved', 'paid'], true), 403);

        $booth->load('event');

        return view('vendor.events.pass', [
            'profile' => $profile,
            'booth' => $booth,
        ]);
    }
}
