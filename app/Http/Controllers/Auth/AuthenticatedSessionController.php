<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $user = Auth::user();
        if ($user->hasRole('vendor')) {
            $user->loadMissing('vendorProfile');
            $target = $user->vendorProfile?->verification_status === 'approved'
                ? 'vendor.dashboard'
                : 'vendor.status';

            return redirect()->intended(route($target, absolute: false));
        }

        if ($user->hasRole('venue_partner')) {
            $user->loadMissing('ownerProfile');
        }

        $target = $user->hasAnyRole(['super_admin', 'safety_admin'])
            ? 'admin.dashboard'
            : (($user->hasRole('venue_partner') && $user->ownerProfile?->verification_status === 'approved') ? 'partner.dashboard' : 'dashboard');

        return redirect()->intended(route($target, absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/')->with('nl_clear_client_pii', true);
    }
}
