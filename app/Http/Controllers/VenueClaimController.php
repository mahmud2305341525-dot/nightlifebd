<?php

namespace App\Http\Controllers;

use App\Models\Venue;
use App\Models\VenueClaim;
use App\Services\IncidentPhotoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VenueClaimController extends Controller
{
    public function store(Request $request, Venue $venue, IncidentPhotoService $photoService): RedirectResponse
    {
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:190'],
            'note' => ['nullable', 'string', 'max:1000'],
            'evidence' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,pdf'],
        ]);
        abort_if(! $request->user(), 403);

        $existingActive = VenueClaim::where('venue_id', $venue->id)
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['pending', 'approved'])
            ->exists();
        abort_if($existingActive, 422, __('A pending or approved claim already exists for this venue.'));

        $file = $request->file('evidence');
        $localDisk = Storage::disk(config('filesystems.disks.private_uploads.driver') === 's3' ? 'private_uploads' : 'local');
        $detectedMime = IncidentPhotoService::detectMime($file);

        if ($detectedMime === 'application/pdf') {
            $clientExt = strtolower((string) $file->getClientOriginalExtension());
            if (in_array($clientExt, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'], true)) {
                throw ValidationException::withMessages([
                    'evidence' => [__('Uploaded file content (PDF) does not match the image file extension.')],
                ]);
            }

            $realPath = $file->getRealPath();
            $header = ($realPath && is_file($realPath)) ? file_get_contents($realPath, false, null, 0, 1024) : '';
            if (! is_string($header) || ! str_starts_with(ltrim($header), '%PDF-')) {
                throw ValidationException::withMessages([
                    'evidence' => [__('The uploaded PDF file appears corrupted or invalid.')],
                ]);
            }

            $rawPdf = file_get_contents($realPath);
            if (! is_string($rawPdf) || $rawPdf === '') {
                return back()->withErrors(['evidence' => __('Could not read uploaded evidence PDF.')]);
            }
            $path = 'venue_claims/'.Str::random(40).'.pdf';
            if (! $localDisk->put($path, $rawPdf)) {
                return back()->withErrors(['evidence' => __('Could not store uploaded evidence file.')]);
            }
        } elseif (in_array($detectedMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            try {
                $sanitized = $photoService->sanitizeSingleImage($file, 1920);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages([
                    'evidence' => collect($e->errors())->flatten()->all(),
                ]);
            }
            $path = 'venue_claims/'.Str::random(40).'.'.$sanitized['extension'];
            if (! $localDisk->put($path, $sanitized['bytes'])) {
                return back()->withErrors(['evidence' => __('Could not store evidence image safely.')]);
            }
        } else {
            throw ValidationException::withMessages([
                'evidence' => [__('Unsupported evidence file format. Only JPEG, PNG, and PDF files are accepted.')],
            ]);
        }

        $oldPath = null;
        try {
            DB::transaction(function () use ($venue, $request, $data, $path, &$oldPath) {
                $claim = VenueClaim::where('venue_id', $venue->id)
                    ->where('user_id', $request->user()->id)
                    ->whereIn('status', ['rejected', 'withdrawn'])
                    ->latest()
                    ->lockForUpdate()
                    ->first();
                if ($claim) {
                    $oldPath = $claim->evidence_path;
                    $claim->update([
                        'evidence_path' => $path,
                        'phone' => $data['phone'] ?? null,
                        'email' => $data['email'] ?? null,
                        'note' => $data['note'] ?? null,
                        'status' => 'pending',
                        'reviewed_at' => null,
                    ]);
                } else {
                    VenueClaim::create([
                        'venue_id' => $venue->id,
                        'user_id' => $request->user()->id,
                        'evidence_path' => $path,
                        'phone' => $data['phone'] ?? null,
                        'email' => $data['email'] ?? null,
                        'note' => $data['note'] ?? null,
                        'status' => 'pending',
                    ]);
                }
            });
        } catch (\Throwable $e) {
            if ($localDisk->exists($path)) {
                $localDisk->delete($path);
            }
            throw $e;
        }

        if ($oldPath && $oldPath !== $path && $localDisk->exists($oldPath)) {
            $localDisk->delete($oldPath);
        }

        return back()->with('status', __('Venue claim submitted for moderator review.'));
    }
}
