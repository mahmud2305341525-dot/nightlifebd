<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureNotVendor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('vendor')) {
            return $next($request);
        }

        if (! $request->isMethodSafe() || $request->expectsJson() || $request->is('api/*')) {
            abort(403, __('Vendor accounts cannot access regular user safety or booking actions.'));
        }

        $profile = $user->vendorProfile()->first();
        $target = ($profile && $profile->verification_status === 'approved')
            ? 'vendor.dashboard'
            : 'vendor.status';

        return redirect()->route($target);
    }
}
