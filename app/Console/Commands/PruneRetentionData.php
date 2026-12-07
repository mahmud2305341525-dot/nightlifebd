<?php

namespace App\Console\Commands;

use App\Models\AlertDelivery;
use App\Models\AuditLog;
use App\Models\EventNotification;
use App\Models\ReportPhoto;
use App\Models\SosRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PruneRetentionData extends Command
{
    protected $signature = 'nightlife:prune-retention {--dry-run : Report records eligible for pruning without deleting them}';

    protected $description = 'Prune expired operational privacy data while preserving financial and audit logs';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $sosHours = max(1, (int) config('nightlife.retention.sos_requests_hours', 24));
        $deliveryDays = max(1, (int) config('nightlife.retention.alert_deliveries_days', 90));
        $notificationDays = max(1, (int) config('nightlife.retention.event_notifications_days', 60));
        $rejectedPhotoDays = max(1, (int) config('nightlife.retention.rejected_report_photos_days', 30));
        $tempExportMinutes = max(1, (int) config('nightlife.retention.temp_exports_minutes', 60));

        $sosQuery = SosRequest::query()->where('expires_at', '<', now()->subHours($sosHours));
        $deliveryQuery = AlertDelivery::query()->where('created_at', '<', now()->subDays($deliveryDays));
        $notificationCutoff = now()->subDays($notificationDays);
        $notificationQuery = EventNotification::query()
            ->where('created_at', '<', $notificationCutoff)
            ->where(function ($q) use ($notificationCutoff) {
                $q->where('is_read', true)
                    ->orWhereHas('event', fn ($e) => $e->where('ends_at', '<', $notificationCutoff));
            });

        $rejectedPhotoCutoff = now()->subDays($rejectedPhotoDays);
        $rejectedPhotoQuery = ReportPhoto::query()
            ->where('is_public', false)
            ->where(function ($q) use ($rejectedPhotoCutoff) {
                $q->where('created_at', '<', $rejectedPhotoCutoff)
                    ->orWhereNull('created_at');
            })
            ->whereHas('report', function ($q) use ($rejectedPhotoCutoff) {
                $q->where('status', 'rejected')
                    ->where('updated_at', '<', $rejectedPhotoCutoff)
                    ->whereDoesntHave('appeals', function ($a) use ($rejectedPhotoCutoff) {
                        $a->where('status', 'pending')
                            ->orWhere('updated_at', '>=', $rejectedPhotoCutoff);
                    });
            });

        $localDisk = Storage::disk(config('filesystems.disks.private_uploads.driver') === 's3' ? 'private_uploads' : 'local');
        $exportCutoff = now()->subMinutes($tempExportMinutes)->getTimestamp();
        $staleExportFiles = collect($localDisk->allFiles('private_exports'))
            ->filter(function (string $path) use ($localDisk, $exportCutoff) {
                try {
                    return $localDisk->lastModified($path) < $exportCutoff;
                } catch (\Throwable) {
                    return false;
                }
            })
            ->values();

        if ($dryRun) {
            $counts = [
                'sos_requests' => $sosQuery->count(),
                'alert_deliveries' => $deliveryQuery->count(),
                'event_notifications' => $notificationQuery->count(),
                'rejected_report_photos' => $rejectedPhotoQuery->count(),
                'temp_exports' => $staleExportFiles->count(),
            ];

            $this->info('Dry-run eligible counts: '.json_encode($counts));

            return self::SUCCESS;
        }

        $deletedSos = $sosQuery->delete();
        $deletedDeliveries = $deliveryQuery->delete();
        $deletedNotifications = $notificationQuery->delete();

        $deletedPhotos = 0;
        $photoFailures = 0;
        $rejectedPhotoQuery->chunkById(50, function ($photos) use (&$deletedPhotos, &$photoFailures) {
            foreach ($photos as $photo) {
                try {
                    // ReportPhoto::deleting hook returns false if disk deletion fails, preventing inconsistent DB state
                    if ($photo->delete()) {
                        $deletedPhotos++;
                    } else {
                        $photoFailures++;
                    }
                } catch (\Throwable $e) {
                    $photoFailures++;
                    Log::warning('Retention cleanup failed to remove rejected photo', [
                        'report_photo_id' => $photo->id,
                        'exception' => class_basename($e),
                    ]);
                }
            }
        });

        $deletedTempExports = 0;
        foreach ($staleExportFiles as $file) {
            try {
                if ($localDisk->delete($file)) {
                    $deletedTempExports++;
                }
            } catch (\Throwable $e) {
                Log::warning('Retention cleanup failed to delete temp export', [
                    'exception' => class_basename($e),
                ]);
            }
        }

        // Remove empty per-user temporary export directories without removing non-empty active ones
        foreach ($localDisk->directories('private_exports') as $dir) {
            try {
                if (empty($localDisk->allFiles($dir))) {
                    $localDisk->deleteDirectory($dir);
                }
            } catch (\Throwable) {
                // Ignore empty-directory cleanup failures
            }
        }

        $counts = [
            'sos_requests' => $deletedSos,
            'alert_deliveries' => $deletedDeliveries,
            'event_notifications' => $deletedNotifications,
            'rejected_report_photos' => $deletedPhotos,
            'temp_exports' => $deletedTempExports,
            'photo_failures' => $photoFailures,
        ];

        if (($deletedSos + $deletedDeliveries + $deletedNotifications + $deletedPhotos + $deletedTempExports) > 0) {
            AuditLog::record(null, 'retention.pruned', $counts);
        }

        $this->info('Pruned retention data: '.json_encode($counts));

        return self::SUCCESS;
    }
}
