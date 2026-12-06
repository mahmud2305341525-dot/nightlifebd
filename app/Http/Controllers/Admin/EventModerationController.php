<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventVendorBooth;
use App\Models\Venue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class EventModerationController extends Controller
{
    public function approve(Request $request, Event $event): RedirectResponse
    {
        $event->update(['status' => 'published', 'submission_status' => 'approved']);
        AuditLog::record($request->user()->id, 'event.approved', ['event_id' => $event->id]);

        return back()->with('status', __('Event approved and published.'));
    }

    public function reject(Request $request, Event $event): RedirectResponse
    {
        $event->update(['status' => 'cancelled', 'submission_status' => 'rejected']);
        AuditLog::record($request->user()->id, 'event.rejected', ['event_id' => $event->id]);

        return back()->with('status', __('Event submission rejected.'));
    }

    public function index(): View
    {
        $events = Event::with(['venue', 'organizer', 'ticketTiers'])
            ->withCount('bookings')
            ->latest('starts_at')
            ->paginate(15);

        return view('admin.events.index', [
            'events' => $events,
        ]);
    }

    public function create(): View
    {
        $venues = Venue::orderBy('name')->get(['id', 'name', 'area', 'lat', 'lng']);
        $categories = Event::CATEGORIES;

        return view('admin.events.create', [
            'venues' => $venues,
            'categories' => $categories,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'in:'.implode(',', array_keys(Event::CATEGORIES))],
            'venue_id' => ['nullable', 'exists:venues,id'],
            'area' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'description' => ['required', 'string', 'max:5000'],
            'is_featured' => ['nullable', 'boolean'],
            'vendor_booth_slots' => ['nullable', 'integer', 'min:0', 'max:500'],
            'vendor_booth_fee_bdt' => ['nullable', 'integer', 'min:0', 'max:500000'],
            'tiers' => ['required', 'array', 'min:1'],
            'tiers.*.name' => ['required', 'string', 'max:100'],
            'tiers.*.price' => ['required', 'numeric', 'min:0'],
            'tiers.*.capacity' => ['required', 'integer', 'min:1'],
            'tiers.*.max_per_user' => ['required', 'integer', 'min:1', 'max:10'],
        ]);

        $venue = ! empty($validated['venue_id']) ? Venue::find($validated['venue_id']) : null;

        $event = Event::create([
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']).'-'.Str::random(5),
            'category' => $validated['category'],
            'venue_id' => $validated['venue_id'] ?? null,
            'organizer_id' => auth()->id(),
            'area' => $validated['area'],
            'address' => $validated['address'],
            'lat' => $venue?->lat,
            'lng' => $venue?->lng,
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'description' => $validated['description'],
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'vendor_booth_slots' => (int) ($validated['vendor_booth_slots'] ?? 0),
            'vendor_booth_fee_bdt' => (int) ($validated['vendor_booth_fee_bdt'] ?? 0),
            'status' => 'published',
        ]);

        foreach ($validated['tiers'] as $tierData) {
            $event->ticketTiers()->create([
                'name' => $tierData['name'],
                'price' => (float) $tierData['price'],
                'capacity' => (int) $tierData['capacity'],
                'max_per_user' => (int) $tierData['max_per_user'],
            ]);
        }

        return redirect()
            ->route('admin.events.index')
            ->with('status', __('Concert/Event published successfully!'));
    }

    public function updateBoothSettings(Request $request, Event $event): RedirectResponse
    {
        $validated = $request->validate([
            'vendor_booth_slots' => ['required', 'integer', 'min:0', 'max:500'],
            'vendor_booth_fee_bdt' => ['required', 'integer', 'min:0', 'max:500000'],
        ]);

        $event->update([
            'vendor_booth_slots' => (int) $validated['vendor_booth_slots'],
            'vendor_booth_fee_bdt' => (int) $validated['vendor_booth_fee_bdt'],
        ]);

        AuditLog::record($request->user()->id, 'event.vendor_booth_settings_updated', [
            'event_id' => $event->id,
            'vendor_booth_slots' => $event->vendor_booth_slots,
            'vendor_booth_fee_bdt' => $event->vendor_booth_fee_bdt,
        ]);

        return back()->with('status', __('Event vendor booth settings updated.'));
    }

    public function scanner(): View
    {
        return view('admin.events.scanner');
    }

    public function verifyCheckIn(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
        ]);

        $code = trim($request->input('code'));

        if (str_starts_with(strtoupper($code), 'VBOOTH-')) {
            return $this->verifyVendorBoothCheckIn($request, strtoupper($code));
        }

        $booking = EventBooking::where('qr_token', $code)
            ->orWhere('booking_reference', $code)
            ->with(['event', 'ticketTier', 'user'])
            ->first();

        if (! $booking) {
            return response()->json([
                'success' => false,
                'message' => __('Invalid ticket! No booking found with this QR or code.'),
            ], 404);
        }
        if (in_array($booking->payment_status, ['pending', 'expired', 'refunded', 'refund_pending', 'cancelled'], true)) {
            return response()->json([
                'success' => false,
                'message' => __('Payment not confirmed or ticket refunded. Entry denied.'),
            ], 422);
        }

        if ($booking->isCancelled()) {
            return response()->json([
                'success' => false,
                'message' => __('Ticket is CANCELLED! Entry denied.'),
                'booking' => [
                    'reference' => $booking->booking_reference,
                    'status' => 'cancelled',
                ],
            ], 422);
        }

        if ($booking->isCheckedIn()) {
            return response()->json([
                'success' => false,
                'message' => __('Already Checked In at :time by :officer', [
                    'time' => $booking->checked_in_at?->format('h:i A, d M Y'),
                    'officer' => $booking->checkedInByUser?->name ?? 'Staff',
                ]),
                'booking' => [
                    'reference' => $booking->booking_reference,
                    'status' => 'checked_in',
                    'checked_in_at' => $booking->checked_in_at?->toIso8601String(),
                ],
            ], 409);
        }

        $officer = auth()->user();
        $updated = EventBooking::where('id', $booking->id)
            ->where('status', 'confirmed')
            ->update([
                'status' => 'checked_in',
                'checked_in_at' => now(),
                'checked_in_by' => $officer->id,
            ]);

        if ($updated === 0) {
            $freshBooking = $booking->fresh();
            if ($freshBooking->isCheckedIn()) {
                return response()->json([
                    'success' => false,
                    'message' => __('Already Checked In at :time by :officer', [
                        'time' => $freshBooking->checked_in_at?->format('h:i A, d M Y'),
                        'officer' => $freshBooking->checkedInByUser?->name ?? 'Staff',
                    ]),
                    'booking' => [
                        'reference' => $freshBooking->booking_reference,
                        'status' => 'checked_in',
                        'checked_in_at' => $freshBooking->checked_in_at?->toIso8601String(),
                    ],
                ], 409);
            }

            return response()->json([
                'success' => false,
                'message' => __('Ticket status changed or invalid. Entry denied.'),
            ], 422);
        }

        $booking->refresh();

        return response()->json([
            'success' => true,
            'message' => __('Access Granted! Welcome :name to :event', [
                'name' => $booking->user?->name ?? __('Guest'),
                'event' => $booking->event->title,
            ]),
            'booking' => [
                'reference' => $booking->booking_reference,
                'attendee_name' => $booking->user?->name ?? __('Guest'),
                'event_title' => $booking->event->title,
                'tier_name' => $booking->ticketTier->name,
                'quantity' => $booking->quantity,
                'checked_in_at' => $booking->checked_in_at?->format('h:i A, d M Y'),
            ],
        ]);
    }

    private function verifyVendorBoothCheckIn(Request $request, string $passCode): JsonResponse
    {
        $booth = EventVendorBooth::where('pass_code', $passCode)
            ->with(['event', 'vendorProfile'])
            ->first();

        if (! $booth) {
            return response()->json([
                'success' => false,
                'message' => __('Invalid vendor stall pass! No booth found with this code.'),
            ], 404);
        }

        if (in_array($booth->status, ['pending', 'rejected', 'cancelled'], true) || ($booth->status === 'approved' && $booth->fee_bdt > 0)) {
            return response()->json([
                'success' => false,
                'message' => __('Booth fee not settled or booth application not approved.'),
            ], 422);
        }

        if ($booth->checked_in_at !== null) {
            return response()->json([
                'success' => false,
                'message' => __('Vendor booth already checked in at :time', [
                    'time' => $booth->checked_in_at->format('h:i A, d M Y'),
                ]),
            ], 409);
        }

        $updated = EventVendorBooth::where('id', $booth->id)
            ->whereNull('checked_in_at')
            ->update(['checked_in_at' => now()]);

        if ($updated === 0) {
            return response()->json([
                'success' => false,
                'message' => __('Vendor booth already checked in.'),
            ], 409);
        }

        $booth->refresh();

        AuditLog::record($request->user()->id, 'vendor_booth.checked_in', [
            'booth_id' => $booth->id,
            'event_id' => $booth->event_id,
            'pass_code' => $booth->pass_code,
        ]);

        return response()->json([
            'success' => true,
            'message' => __('Vendor Booth Checked In! Welcome :stall to :event', [
                'stall' => $booth->vendorProfile?->stall_name ?? __('Vendor'),
                'event' => $booth->event->title,
            ]),
            'booth' => [
                'pass_code' => $booth->pass_code,
                'stall_name' => $booth->vendorProfile?->stall_name,
                'checked_in_at' => $booth->checked_in_at?->format('h:i A, d M Y'),
            ],
            'booking' => [
                'reference' => $booth->pass_code,
                'attendee_name' => $booth->vendorProfile?->stall_name ?? __('Vendor'),
                'event_title' => $booth->event->title,
                'tier_name' => __('Vendor Stall Booth'),
                'quantity' => 1,
                'checked_in_at' => $booth->checked_in_at?->format('h:i A, d M Y'),
            ],
        ]);
    }
}
