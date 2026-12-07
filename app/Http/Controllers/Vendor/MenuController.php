<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Vendor\Concerns\ResolvesVendorProfile;
use App\Models\VendorMenuItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MenuController extends Controller
{
    use ResolvesVendorProfile;

    public function index(Request $request): View
    {
        $profile = $this->resolveVendorProfile($request);
        $items = $profile->menuItems()->get();

        return view('vendor.menu.index', [
            'profile' => $profile,
            'items' => $items,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:60'],
            'price_bdt' => ['required', 'integer', 'min:1', 'max:100000'],
            'is_featured' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $profile->menuItems()->create([
            'name' => $validated['name'],
            'category' => $validated['category'] ?? null,
            'price_bdt' => (int) $validated['price_bdt'],
            'is_available' => true,
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
        ]);

        return back()->with('status', __('Menu item added.'));
    }

    public function update(Request $request, VendorMenuItem $item): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);
        abort_unless($item->vendor_profile_id === $profile->id, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:60'],
            'price_bdt' => ['required', 'integer', 'min:1', 'max:100000'],
            'is_featured' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $item->update([
            'name' => $validated['name'],
            'category' => $validated['category'] ?? null,
            'price_bdt' => (int) $validated['price_bdt'],
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'sort_order' => (int) ($validated['sort_order'] ?? $item->sort_order),
        ]);

        return back()->with('status', __('Menu item updated.'));
    }

    public function toggle(Request $request, VendorMenuItem $item): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);
        abort_unless($item->vendor_profile_id === $profile->id, 403);

        $item->update(['is_available' => ! $item->is_available]);

        return back()->with('status', $item->is_available ? __('Item marked In-Stock.') : __('Item marked Sold Out.'));
    }

    public function destroy(Request $request, VendorMenuItem $item): RedirectResponse
    {
        $profile = $this->resolveVendorProfile($request);
        abort_unless($item->vendor_profile_id === $profile->id, 403);

        $item->delete();

        return back()->with('status', __('Menu item removed.'));
    }
}
