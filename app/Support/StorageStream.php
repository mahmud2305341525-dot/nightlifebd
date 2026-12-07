<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class StorageStream
{
    /**
     * Serve an image/file from a primary disk or legacy fallback disks,
     * streaming non-local disks (e.g. S3) without calling $disk->path().
     *
     * @param  list<string>  $fallbackDisks
     */
    public static function serve(
        string $primaryDisk,
        array $fallbackDisks,
        ?string $relPath,
        string $downloadPrefix,
        bool $isPublic,
        int $publicMaxAge = 86400
    ): Response {
        if (! is_string($relPath) || $relPath === '') {
            abort(404, __('File not found on disk.'));
        }

        $resolvedDiskName = $primaryDisk;
        $disk = Storage::disk($resolvedDiskName);

        try {
            $exists = $disk->exists($relPath);
        } catch (\Throwable) {
            abort(503, __('Storage temporarily unavailable.'));
        }

        if (! $exists) {
            $foundFallback = false;
            foreach ($fallbackDisks as $fallbackName) {
                if ($fallbackName === $primaryDisk) {
                    continue;
                }
                try {
                    if (Storage::disk($fallbackName)->exists($relPath)) {
                        $resolvedDiskName = $fallbackName;
                        $disk = Storage::disk($fallbackName);
                        $foundFallback = true;
                        break;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }

            if (! $foundFallback) {
                abort(404, __('File not found on disk.'));
            }
        }

        try {
            $mime = $disk->mimeType($relPath) ?: 'image/jpeg';
        } catch (\Throwable) {
            $mime = 'image/jpeg';
        }

        $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION)) ?: 'jpg';

        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$downloadPrefix.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Pragma' => 'no-cache',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];

        $isLocalDriver = config("filesystems.disks.{$resolvedDiskName}.driver") === 'local';

        if ($isLocalDriver) {
            $fullSystemPath = $disk->path($relPath);
            try {
                $response = response()->file($fullSystemPath, $headers);
            } catch (\Throwable) {
                $temp = new \SplTempFileObject(-1);
                $temp->fwrite($disk->get($relPath));
                $temp->rewind();
                $response = new BinaryFileResponse($temp, 200, $headers);
            }
        } else {
            try {
                $stream = $disk->readStream($relPath);
            } catch (\Throwable) {
                abort(503, __('Storage temporarily unavailable.'));
            }

            if (! is_resource($stream)) {
                abort(404, __('File not found on disk.'));
            }

            $response = response()->stream(function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }, 200, $headers);
        }

        if ($isPublic) {
            $response->setPublic();
            $response->setMaxAge($publicMaxAge);
        } else {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-cache', true);
            $response->headers->addCacheControlDirective('no-store', true);
            $response->headers->addCacheControlDirective('must-revalidate', true);
        }

        return $response;
    }
}
