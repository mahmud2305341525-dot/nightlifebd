<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Vendor\Concerns\ResolvesVendorProfile;
use App\Models\VendorPickupOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PickupOrderController extends Controller
{
    use ResolvesVendorProfile;

    public function index(Request $request): View
    {
        $profile = $this->resolveVendorProfile($request);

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

    public function live(Request $request): JsonResponse
    {
        $profile = $this->resolveVendorProfile($request);

        $activeCount = $profile->pickupOrders()
            ->whereIn('status', ['queued', 'preparing', 'ready'])
            ->count();

        $orders = $profile->pickupOrders()
            ->with('user:id,name')
            ->orderByRaw("CASE status WHEN 'queued' THEN 1 WHEN 'preparing' THEN 2 WHEN 'ready' THEN 3 WHEN 'picked_up' THEN 4 ELSE 5 END")
            ->latest()
            ->limit(25)
            ->get()
            ->map(fn (VendorPickupOrder $order) => [
                'id' => $order->id,
                'token_code' => $order->token_code,
                'customer_name' => $order->user?->name ?? __('Customer'),
                'items' => $order->items_json ?? [],
                'total_bdt' => $order->total_bdt,
                'payment_method' => $order->payment_method,
                'payment_method_label' => $order->paymentMethodLabel(),
                'status' => $order->status,
                'status_label' => $order->statusLabel(),
                'estimated_minutes' => $order->estimated_minutes,
                'notes' => $order->notes,
                'created_at_human' => $order->created_at?->diffForHumans() ?? '',
                'status_url' => route('vendor.orders.status', $order),
            ])
            ->values();

        return response()->json([
            'active_count' => $activeCount,
            'orders' => $orders,
        ]);
    }

    public function updateStatus(Request $request, VendorPickupOrder $order): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);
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
