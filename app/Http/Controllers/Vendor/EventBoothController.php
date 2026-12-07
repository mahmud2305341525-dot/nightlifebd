<?php

namespace App\Http\Controllers\Vendor;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Vendor\Concerns\ResolvesVendorProfile;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventVendorBooth;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class EventBoothController extends Controller
{
    use ResolvesVendorProfile;

    public function index(Request $request): View
    {
        $profile = $this->resolveVendorProfile($request);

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
        $profile = $this->resolveVendorProfile($request);

        if ($event->status !== 'published' || (int) $event->vendor_booth_slots <= 0) {
            return back()->with('error', __('This event is not accepting vendor booths.'));
        }

        $validated = $request->validate([
            'booth_label' => ['nullable', 'string', 'max:60'],
        ]);

        try {
            $result = DB::transaction(function () use ($event, $profile, $validated) {
                $lockedEvent = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

                if ($lockedEvent->status !== 'published' || (int) $lockedEvent->vendor_booth_slots <= 0) {
                    return ['outcome' => 'closed'];
                }

                $existing = EventVendorBooth::where('event_id', $lockedEvent->id)
                    ->where('vendor_profile_id', $profile->id)
                    ->first();
                if ($existing) {
                    return ['outcome' => 'duplicate'];
                }

                $taken = EventVendorBooth::where('event_id', $lockedEvent->id)
                    ->whereIn('status', ['pending', 'approved', 'paid'])
                    ->count();
                if ($taken >= (int) $lockedEvent->vendor_booth_slots) {
                    return ['outcome' => 'full'];
                }

                $feeBdt = (int) $lockedEvent->vendor_booth_fee_bdt;
                $booth = EventVendorBooth::create([
                    'event_id' => $lockedEvent->id,
                    'vendor_profile_id' => $profile->id,
                    'booth_label' => $validated['booth_label'] ?? $profile->stall_name,
                    'fee_bdt' => $feeBdt,
                    'currency' => strtoupper((string) config('nightlife.currency', 'BDT')),
                    'payment_status' => $feeBdt <= 0 ? 'free' : 'unpaid',
                    'status' => 'pending',
                    'pass_code' => EventVendorBooth::generateUniquePassCode(),
                ]);

                return ['outcome' => 'created', 'booth' => $booth];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return back()->with('error', __('You have already applied for a booth at this event.'));
        }

        if ($result['outcome'] === 'closed') {
            return back()->with('error', __('This event is not accepting vendor booths.'));
        }

        if ($result['outcome'] === 'duplicate') {
            return back()->with('error', __('You have already applied for a booth at this event.'));
        }

        if ($result['outcome'] === 'full') {
            return back()->with('error', __('All vendor booth slots for this event are currently full.'));
        }

        return back()->with('status', __('Booth application submitted. Pending organizer/admin approval.'));
    }

    public function pay(Request $request, EventVendorBooth $booth, PaymentGateway $gateway): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);
        abort_unless($booth->vendor_profile_id === $profile->id, 403);

        $outcome = DB::transaction(function () use ($request, $booth, $profile, $gateway) {
            $locked = EventVendorBooth::whereKey($booth->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->vendor_profile_id === $profile->id, 403);

            if ($locked->status === 'paid') {
                if ((int) $locked->fee_bdt > 0 && ! $locked->hasRealSettlement()) {
                    return [
                        'type' => 'error',
                        'message' => __('Mock or unverified booth payment references are not valid for real settlement.'),
                    ];
                }

                return ['type' => 'status', 'message' => __('Booth fee is already confirmed.')];
            }

            if ($locked->status !== 'approved') {
                return ['type' => 'error', 'message' => __('Booth confirmation is only available after moderator approval.')];
            }

            // Free vendor booths (0 BDT) settle legitimately without an external PSP.
            if ((int) $locked->fee_bdt <= 0) {
                $freeRef = 'FREE-'.$locked->pass_code;
                $locked->update([
                    'status' => 'paid',
                    'payment_status' => 'free',
                    'payment_provider' => 'free',
                    'payment_reference' => $freeRef,
                    'paid_at' => now(),
                ]);

                AuditLog::record($request->user()->id, 'vendor_booth.free_confirmed', [
                    'booth_id' => $locked->id,
                    'event_id' => $locked->event_id,
                    'fee_bdt' => 0,
                    'reference' => $freeRef,
                ]);

                return [
                    'type' => 'status',
                    'message' => __('Free vendor booth confirmed! Your QR Vendor Stall Pass is ready.'),
                ];
            }

            $driver = (string) config('nightlife.payments_driver', 'none');
            if (app()->isProduction() && in_array($driver, ['none', 'mock'], true)) {
                return [
                    'type' => 'error',
                    'message' => __('Paid vendor booth settlement is currently disabled because no live payment provider is configured.'),
                ];
            }

            $gatewayResult = $gateway->createPendingBooth($locked);
            if (($gatewayResult['status'] ?? null) !== 'pending_payment') {
                return [
                    'type' => 'error',
                    'message' => __($gatewayResult['message'] ?? 'Paid vendor booth settlement is not enabled until a verified payment provider is configured.'),
                ];
            }

            AuditLog::record($request->user()->id, 'vendor_booth.payment_initiated', [
                'booth_id' => $locked->id,
                'event_id' => $locked->event_id,
                'fee_bdt' => $locked->fee_bdt,
                'provider' => $driver,
                'reference' => $gatewayResult['provider_reference'] ?? null,
            ]);

            return [
                'type' => 'status',
                'message' => __('Booth payment initiated (:ref). Verified payment gateway confirmation is required before the booth is marked paid.', [
                    'ref' => $gatewayResult['provider_reference'] ?? '',
                ]),
            ];
        }, 3);

        return back()->with($outcome['type'], $outcome['message']);
    }

    public function pass(Request $request, EventVendorBooth $booth): View
    {
        $profile = $this->resolveVendorProfile($request);
        abort_unless($booth->vendor_profile_id === $profile->id, 403);
        abort_unless(in_array($booth->status, ['approved', 'paid'], true), 403);

        $booth->load('event');

        return view('vendor.events.pass', [
            'profile' => $profile,
            'booth' => $booth,
        ]);
    }
}
