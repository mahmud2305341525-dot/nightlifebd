<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\VendorPickupOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PickupOrderController extends Controller
{
    public function index(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        $orders = $profile->pickupOrders()
            ->with('user:id,name')
            ->orderByRaw("CASE status WHEN 'queued' THEN 1 WHEN 'preparing' THEN 2 WHEN 'ready' THEN 3 WHEN 'picked_up' THEN 4 ELSE 5 END")
            ->latest()
            ->paginate(25);

        return view('vendor.orders.index', [
            'profile' => $profile,
            'orders' => $orders,
        ]);
    }

    public function updateStatus(Request $request, VendorPickupOrder $order): RedirectResponse
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();
        abort_unless($order->vendor_profile_id === $profile->id, 403);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['preparing', 'ready', 'picked_up', 'cancelled'])],
            'estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        if (in_array($order->status, ['picked_up', 'cancelled'], true)) {
            return back()->with('error', __('Completed or cancelled pickup orders cannot be updated.'));
        }

        $nextStatus = $validated['status'];
        $payload = ['status' => $nextStatus];

        if (isset($validated['estimated_minutes'])) {
            $payload['estimated_minutes'] = (int) $validated['estimated_minutes'];
        }
        if ($nextStatus === 'ready' && $order->ready_at === null) {
            $payload['ready_at'] = now();
        }
        if ($nextStatus === 'picked_up' && $order->picked_up_at === null) {
            $payload['picked_up_at'] = now();
        }

        $order->update($payload);

        return back()->with('status', __('Token :token updated to :status.', [
            'token' => $order->token_code,
            'status' => $order->fresh()->statusLabel(),
        ]));
    }
}
