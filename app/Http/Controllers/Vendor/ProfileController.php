<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Vendor\Concerns\ResolvesVendorProfile;
use App\Models\VendorProfile;
use App\Services\AccountDeletionService;
use App\Services\IncidentPhotoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    use ResolvesVendorProfile;

    public function edit(Request $request): View
    {
        $profile = $this->resolveVendorProfile($request);

        return view('vendor.profile.edit', [
            'user' => $request->user(),
            'profile' => $profile,
            'vendorTypes' => VendorProfile::VENDOR_TYPES,
            'areas' => array_keys(VendorProfile::DHAKA_PRESETS),
            'safetyBadges' => VendorProfile::SAFETY_BADGES,
        ]);
    }

    public function updateProfile(Request $request, IncidentPhotoService $photoService): RedirectResponse
    {
        $user = $request->user();
        $profile = $this->resolveVendorProfile($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'stall_name' => ['required', 'string', 'max:120'],
            'vendor_type' => ['required', Rule::in(array_keys(VendorProfile::VENDOR_TYPES))],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()-]{7,29}$/'],
            'service_area' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'safety_badges' => ['nullable', 'array'],
            'safety_badges.*' => ['string', Rule::in(array_keys(VendorProfile::SAFETY_BADGES))],
            'accepts_bangla_qr' => ['nullable', 'boolean'],
            'bangla_qr_merchant_label' => ['nullable', 'string', 'max:120'],
            'bangla_qr_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $oldQrPath = $profile->bangla_qr_image_path;
        $newQrPath = null;
        $qrDiskName = config('filesystems.disks.vendor_qr.driver') === 's3' ? 'vendor_qr' : 'public';
        $qrDisk = Storage::disk($qrDiskName);

        if ($request->hasFile('bangla_qr_image')) {
            try {
                $sanitized = $photoService->sanitizeSingleImage($request->file('bangla_qr_image'), 1200);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages([
                    'bangla_qr_image' => collect($e->errors())->flatten()->all(),
                ]);
            }

            $candidatePath = 'vendor-qr/'.Str::random(40).'.'.$sanitized['extension'];
            if (! $qrDisk->put($candidatePath, $sanitized['bytes'], 'private')) {
                return back()->withErrors([
                    'bangla_qr_image' => __('Could not store uploaded Bangla QR image. Existing image was preserved.'),
                ])->withInput();
            }
            $newQrPath = $candidatePath;
        }

        try {
            DB::transaction(function () use ($user, $profile, $validated, $newQrPath, $oldQrPath) {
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
                    'accepts_bangla_qr' => (bool) ($validated['accepts_bangla_qr'] ?? false),
                    'bangla_qr_merchant_label' => $validated['bangla_qr_merchant_label'] ?? null,
                    'bangla_qr_image_path' => $newQrPath ?? $oldQrPath,
                ]);
            }, 3);
        } catch (\Throwable $e) {
            if ($newQrPath && $qrDisk->exists($newQrPath)) {
                $qrDisk->delete($newQrPath);
            }
            throw $e;
        }

        // Only remove previous QR image after replacement succeeded and committed.
        if ($newQrPath && $oldQrPath && $oldQrPath !== $newQrPath) {
            if ($qrDisk->exists($oldQrPath)) {
                $qrDisk->delete($oldQrPath);
            } elseif (Storage::disk('public')->exists($oldQrPath)) {
                Storage::disk('public')->delete($oldQrPath);
            }
        }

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

    public function destroyAccount(Request $request, AccountDeletionService $deletionService): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $deletionService->deleteAccount($request->user(), $request);

        return redirect()->route('vendor.login')->with('nl_clear_client_pii', true);
    }
}
