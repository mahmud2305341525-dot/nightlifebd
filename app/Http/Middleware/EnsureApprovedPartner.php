<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApprovedPartner
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            abort(403, __('Authentication required.'));
        }

        if ($user->is_banned) {
            abort(403, __('Your account has been suspended by a moderator.'));
        }

        if ($user->hasRole('super_admin')) {
            return $next($request);
        }

        if (! $user->hasVerifiedEmail()) {
            abort(403, __('Please verify your email address before accessing partner tools.'));
        }

        $profile = $user->ownerProfile()->first();
        if ($profile && $profile->verification_status !== 'approved') {
            abort(403, __('Your venue partner account is awaiting approval or has been restricted.'));
        }

        if ($user->hasRole('venue_partner') && ! $profile) {
            abort(403, __('An approved venue owner profile is required to access partner tools.'));
        }

        return $next($request);
    }
}
