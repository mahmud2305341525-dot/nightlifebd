<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->hasRole('vendor')) {
            $user->loadMissing('vendorProfile');
        }
        $targetRoute = $user->hasRole('vendor')
            ? ($user->vendorProfile?->verification_status === 'approved' ? 'vendor.dashboard' : 'vendor.status')
            : 'dashboard';

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended(route($targetRoute, absolute: false).'?verified=1');
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return redirect()->intended(route($targetRoute, absolute: false).'?verified=1');
    }
}
