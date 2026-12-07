<?php

namespace App\Http\Controllers\Vendor\Concerns;

use App\Models\VendorProfile;
use Illuminate\Http\Request;

trait ResolvesVendorProfile
{
    protected function resolveVendorProfile(Request $request): VendorProfile
    {
        $user = $request->user();
        if ($user && $user->relationLoaded('vendorProfile')) {
            $loaded = $user->getRelation('vendorProfile');
            if ($loaded instanceof VendorProfile) {
                return $loaded;
            }
        }

        $profile = $user->vendorProfile()->firstOrFail();
        $user->setRelation('vendorProfile', $profile);

        return $profile;
    }
}
