<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApprovedVendor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('vendor')) {
            abort(403, __('Vendor portal access is restricted to registered vendor accounts.'));
        }

        if ($user->is_banned) {
            abort(403, __('Your vendor account has been suspended by a moderator.'));
        }

        $profile = $user->relationLoaded('vendorProfile')
            ? $user->getRelation('vendorProfile')
            : $user->vendorProfile()->first();
        if (! $profile || $profile->verification_status !== 'approved') {
            if ($request->expectsJson() || $request->is('api/*')) {
                abort(403, __('Your vendor stall profile is awaiting approval or has been restricted.'));
            }

            return redirect()->route('vendor.status');
        }

        $user->setRelation('vendorProfile', $profile);

        if (! $user->hasVerifiedEmail()) {
            return $request->expectsJson()
                ? abort(403, __('Please verify your email address before accessing vendor tools.'))
                : redirect()->route('verification.notice');
        }

        return $next($request);
    }
}
