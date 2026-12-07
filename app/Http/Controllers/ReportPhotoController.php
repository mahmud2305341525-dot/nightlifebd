<?php

namespace App\Http\Controllers;

use App\Models\ReportPhoto;
use App\Services\IncidentPhotoService;
use App\Support\StorageStream;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ReportPhotoController extends Controller
{
    /**
     * Serve a private incident photo or thumbnail with strict authorization and security headers.
     *
     * @param  string  $variant  'thumb' | 'full'
     */
    public function show(Request $request, ReportPhoto $photo, string $variant = 'thumb'): Response
    {
        $report = $photo->report;
        if (! $report) {
            abort(404, __('Report not found.'));
        }

        $user = $request->user();
        $isPublic = ($report->status === 'verified' && (bool) $photo->is_public);
        $isAuthorized = false;

        // 1. Public access requires BOTH report verification AND explicit moderator publication
        if ($isPublic) {
            $isAuthorized = true;
        }
        // 2. Administrators and moderators can inspect photos for any report (pending, verified, rejected)
        elseif ($user && $user->isStaff()) {
            $isAuthorized = true;
        }
        // 3. The report author can view their own attached photos at any status
        elseif ($user && $user->id === $report->user_id) {
            $isAuthorized = true;
        }

        if (! $isAuthorized) {
            abort(403, __('You are not authorized to view this photo.'));
        }

        $relPath = ($variant === 'full') ? $photo->path : $photo->thumbnail;

        return StorageStream::serve(
            primaryDisk: IncidentPhotoService::DISK,
            fallbackDisks: ['local', 'public'],
            relPath: $relPath,
            downloadPrefix: 'photo_'.$photo->id,
            isPublic: $isPublic,
        );
    }
}
