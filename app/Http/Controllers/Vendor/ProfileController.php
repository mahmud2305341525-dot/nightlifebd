<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\VendorProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $profile = $request->user()->vendorProfile()->firstOrFail();

        return view('vendor.profile.edit', [
            'user' => $request->user(),
            'profile' => $profile,
            'vendorTypes' => VendorProfile::VENDOR_TYPES,
            'areas' => array_keys(VendorProfile::DHAKA_PRESETS),
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();
        $profile = $user->vendorProfile()->firstOrFail();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'stall_name' => ['required', 'string', 'max:120'],
            'vendor_type' => ['required', Rule::in(array_keys(VendorProfile::VENDOR_TYPES))],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()-]{7,29}$/'],
            'service_area' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'safety_badges' => ['nullable', 'array'],
            'safety_badges.*' => ['string', Rule::in(array_keys(VendorProfile::SAFETY_BADGES))],
        ]);

        $user->update([
            'name' => $validated['name'],
            'phone' => $validated['phone'],
        ]);

        $profile->update([
            'stall_name' => $validated['stall_name'],
            'vendor_type' => $validated['vendor_type'],
            'phone' => $validated['phone'],
            'service_area' => $validated['service_area'],
            'description' => $validated['description'] ?? null,
            'safety_badges' => array_values($validated['safety_badges'] ?? []),
        ]);

        return back()->with('status', __('Vendor profile updated.'));
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Rules\Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        return back()->with('status', __('Password updated successfully.'));
    }
}
