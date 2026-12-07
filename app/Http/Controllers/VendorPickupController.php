<?php

namespace App\Http\Controllers;

use App\Models\VendorMenuItem;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VendorPickupController extends Controller
{
    public function index(Request $request): View
    {
        $orders = $request->user()
            ->pickupOrders()
            ->with('vendorProfile:id,stall_name,service_area,live_area_label')
            ->latest()
            ->paginate(20);

        return view('vendors.pickups', [
            'orders' => $orders,
        ]);
    }

    public function live(Request $request): JsonResponse
    {
        $orders = $request->user()
            ->pickupOrders()
            ->with('vendorProfile:id,stall_name,service_area,live_area_label')
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (VendorPickupOrder $order) => [
                'id' => $order->id,
                'token_code' => $order->token_code,
                'vendor_name' => $order->vendorProfile?->stall_name ?? __('Vendor'),
                'vendor_url' => route('vendors.show', $order->vendor_profile_id),
                'area_label' => $order->vendorProfile?->live_area_label ?: ($order->vendorProfile?->service_area ?? ''),
                'status' => $order->status,
                'status_label' => $order->statusLabel(),
                'estimated_minutes' => $order->estimated_minutes,
                'total_bdt' => $order->total_bdt,
                'payment_method' => $order->payment_method,
                'payment_method_label' => $order->paymentMethodLabel(),
                'items' => $order->items_json ?? [],
                'updated_at_human' => $order->updated_at?->diffForHumans() ?? '',
                'can_cancel' => $order->status === 'queued',
                'cancel_url' => route('pickups.cancel', $order),
            ])
            ->values();

        return response()->json([
            'orders' => $orders,
        ]);
    }

    public function store(Request $request, VendorProfile $vendor): RedirectResponse
    {
        abort_unless($vendor->verification_status === 'approved', 404);

        if (! $vendor->isCurrentlyLive()) {
            return back()->with('error', __('This stall is currently offline and cannot accept pickup queue tokens.'));
        }

        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['nullable', 'integer', 'min:0', 'max:20'],
            'payment_method' => ['required', Rule::in(array_keys(VendorPickupOrder::PAYMENT_METHODS))],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);

        if ($validated['payment_method'] === 'bangla_qr' && ! $vendor->accepts_bangla_qr) {
            throw ValidationException::withMessages([
                'payment_method' => __('This stall is not currently accepting Bangla QR payments.'),
            ]);
        }

        $quantities = [];
        foreach ($validated['items'] as $rawId => $rawQty) {
            $qty = (int) $rawQty;
            if ($qty > 0) {
                $quantities[(int) $rawId] = $qty;
            }
        }

        if ($quantities === []) {
            throw ValidationException::withMessages([
                'items' => __('Please select at least one available menu item for pickup.'),
            ]);
        }

        $orderOrError = DB::transaction(function () use ($vendor, $request, $quantities, $validated) {
            $lockedVendor = VendorProfile::whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            if ($lockedVendor->verification_status !== 'approved' || ! $lockedVendor->isCurrentlyLive()) {
                return ['error' => __('This stall is currently offline and cannot accept pickup queue tokens.')];
            }

            if ($validated['payment_method'] === 'bangla_qr' && ! $lockedVendor->accepts_bangla_qr) {
                throw ValidationException::withMessages([
                    'payment_method' => __('This stall is not currently accepting Bangla QR payments.'),
                ]);
            }

            $menuItems = VendorMenuItem::where('vendor_profile_id', $lockedVendor->id)
                ->whereIn('id', array_keys($quantities))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($menuItems->count() !== count($quantities)) {
                throw ValidationException::withMessages([
                    'items' => __('One or more selected items do not belong to this stall.'),
                ]);
            }

            $snapshot = [];
            $totalBdt = 0;

            foreach ($quantities as $itemId => $qty) {
                $menuItem = $menuItems->get($itemId);
                if (! $menuItem || ! $menuItem->is_available) {
                    throw ValidationException::withMessages([
                        'items' => __('One or more selected menu items are currently sold out.'),
                    ]);
                }

                $lineTotal = (int) $menuItem->price_bdt * $qty;
                $totalBdt += $lineTotal;
                $snapshot[] = [
                    'item_id' => $menuItem->id,
                    'name' => $menuItem->name,
                    'price_bdt' => (int) $menuItem->price_bdt,
                    'qty' => $qty,
                    'line_total_bdt' => $lineTotal,
                ];
            }

            $order = VendorPickupOrder::create([
                'vendor_profile_id' => $lockedVendor->id,
                'user_id' => $request->user()->id,
                'token_code' => VendorPickupOrder::generateUniqueToken(),
                'items_json' => $snapshot,
                'total_bdt' => $totalBdt,
                'payment_method' => $validated['payment_method'],
                'status' => 'queued',
                'estimated_minutes' => (int) ($lockedVendor->prep_time_minutes ?? 10),
                'notes' => $validated['notes'] ?? null,
            ]);

            return ['order' => $order];
        }, 3);

        if (isset($orderOrError['error'])) {
            return back()->with('error', $orderOrError['error']);
        }

        /** @var VendorPickupOrder $order */
        $order = $orderOrError['order'];

        return redirect()
            ->route('pickups.index')
            ->with('status', __('Pickup token :token reserved! Total: ৳:total.', [
                'token' => $order->token_code,
                'total' => number_format($order->total_bdt),
            ]));
    }

    public function cancel(Request $request, VendorPickupOrder $order): RedirectResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $updated = VendorPickupOrder::where('id', $order->id)
            ->where('status', 'queued')
            ->update(['status' => 'cancelled']);

        if ($updated === 0) {
            return back()->with('error', __('Order can only be cancelled while status is queued.'));
        }

        return back()->with('status', __('Pickup token :token cancelled.', ['token' => $order->token_code]));
    }
}
