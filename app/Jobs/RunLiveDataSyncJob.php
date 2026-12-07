<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Support\PublicCatalogCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class RunLiveDataSyncJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 180;

    public int $maxExceptions = 2;

    public int $uniqueFor = 180;

    public function __construct(
        public string $target,
        public ?int $triggeredByUserId = null,
    ) {}

    public function uniqueId(): string
    {
        return 'live-data-sync-'.$this->target;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(): void
    {
        $exitCode = self::runArtisanTarget($this->target);

        PublicCatalogCache::forgetAll();

        if ($this->triggeredByUserId) {
            AuditLog::record($this->triggeredByUserId, 'admin.live_data_sync', [
                'target' => $this->target,
                'exit_code' => $exitCode,
                'queued' => true,
            ]);
        }

        if ($exitCode !== 0) {
            throw new \RuntimeException("Live data sync failed for target [{$this->target}] with exit code {$exitCode}.");
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('RunLiveDataSyncJob failed', [
            'target' => $this->target,
            'exception' => class_basename($e),
        ]);

        if ($this->triggeredByUserId) {
            AuditLog::record($this->triggeredByUserId, 'admin.live_data_sync_failed', [
                'target' => $this->target,
                'exception' => class_basename($e),
            ]);
        }
    }

    public static function runArtisanTarget(string $target): int
    {
        return match ($target) {
            'news' => Artisan::call('incidents:fetch-news', ['--limit' => 25]),
            'osm_venues' => Artisan::call('venues:import'),
            'osm_havens' => Artisan::call('havens:import'),
            'transit' => Artisan::call('transit:import'),
            'google_places' => Artisan::call('venues:enrich-places', ['--limit' => 15]),
            default => throw new \InvalidArgumentException("Unsupported live sync target: {$target}"),
        };
    }
}
