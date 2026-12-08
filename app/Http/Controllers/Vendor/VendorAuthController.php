<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class VendorAuthController extends Controller
{
    public function showRegister(): View
    {
        return view('vendor.auth.register', [
            'vendorTypes' => VendorProfile::VENDOR_TYPES,
            'areas' => array_keys(VendorProfile::DHAKA_PRESETS),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'stall_name' => ['required', 'string', 'max:120'],
            'vendor_type' => ['required', Rule::in(array_keys(VendorProfile::VENDOR_TYPES))],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()-]{7,29}$/'],
            'service_area' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = DB::transaction(function () use ($validated) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'password' => Hash::make($validated['password']),
            ]);

            $user->syncRoles([Role::findOrCreate('vendor')]);

            $user->vendorProfile()->create([
                'stall_name' => $validated['stall_name'],
                'vendor_type' => $validated['vendor_type'],
                'phone' => $validated['phone'],
                'service_area' => $validated['service_area'],
                'description' => $validated['description'] ?? null,
                'verification_status' => 'pending',
                'safety_badges' => [],
            ]);

            return $user;
        });

        event(new Registered($user));

        Auth::login($user);

        return redirect()
            ->route('vendor.status')
            ->with('status', __('Vendor account created. Your stall application is pending administrator verification.'));
    }

    public function showLogin(): View
    {
        return view('vendor.auth.login');
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $user = Auth::user();
        if (! $user || ! $user->hasRole('vendor')) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => __('This portal is restricted to Street & Pop-Up Vendor accounts. Please sign in at the standard /login page.'),
            ]);
        }

        $request->session()->regenerate();
        $user->loadMissing('vendorProfile');

        $target = $user->vendorProfile?->verification_status === 'approved'
            ? 'vendor.dashboard'
            : 'vendor.status';

        return redirect()->intended(route($target, absolute: false));
    }

    public function status(Request $request): View|RedirectResponse
    {
        $profile = $request->user()->vendorProfile()->first();

        if ($profile && $profile->verification_status === 'approved' && $request->user()->hasVerifiedEmail()) {
            return redirect()->route('vendor.dashboard');
        }

        return view('vendor.auth.status', [
            'user' => $request->user(),
            'profile' => $profile,
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('vendor.login')->with('nl_clear_client_pii', true);
    }
}
