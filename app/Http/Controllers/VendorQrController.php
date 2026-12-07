<?php

namespace App\Http\Controllers;

use App\Models\VendorProfile;
use App\Support\StorageStream;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VendorQrController extends Controller
{
    /**
     * Stream a vendor's Bangla QR image with authorization checks.
     */
    public function show(Request $request, VendorProfile $vendor): Response
    {
        $user = $request->user();
        $isApproved = $vendor->verification_status === 'approved';
        $isOwner = $user && (int) $user->id === (int) $vendor->user_id;
        $isStaff = $user && $user->isStaff();

        if (! $isApproved && ! $isOwner && ! $isStaff) {
            abort(403, __('You are not authorized to view this QR image.'));
        }

        $primaryDisk = config('filesystems.disks.vendor_qr.driver') === 's3' ? 'vendor_qr' : 'public';

        return StorageStream::serve(
            primaryDisk: $primaryDisk,
            fallbackDisks: ['public'],
            relPath: $vendor->bangla_qr_image_path,
            downloadPrefix: 'vendor_qr_'.$vendor->id,
            isPublic: $isApproved,
        );
    }
}
