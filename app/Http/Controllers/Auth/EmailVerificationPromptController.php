<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailVerificationPromptController extends Controller
{
    /**
     * Display the email verification prompt.
     */
    public function __invoke(Request $request): RedirectResponse|View
    {
        $user = $request->user();
        $targetRoute = $user->hasRole('vendor')
            ? ($user->vendorProfile?->verification_status === 'approved' ? 'vendor.dashboard' : 'vendor.status')
            : 'dashboard';

        return $user->hasVerifiedEmail()
                    ? redirect()->intended(route($targetRoute, absolute: false))
                    : view('auth.verify-email');
    }
}
