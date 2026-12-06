<?php

namespace App\Console\Commands;

use App\Models\VendorProfile;
use App\Support\PublicCatalogCache;
use Illuminate\Console\Command;

class ExpireLiveVendors extends Command
{
    protected $signature = 'vendors:expire-live';

    protected $description = 'Automatically mark expired live street vendor shifts as offline.';

    public function handle(): int
    {
        $expiredCount = VendorProfile::where('is_live', true)
            ->where(function ($query) {
                $query->whereNull('live_until')
                    ->orWhere('live_until', '<=', now());
            })
            ->update(['is_live' => false]);

        if ($expiredCount > 0) {
            PublicCatalogCache::forgetHeatmap();
        }

        $this->info("Expired {$expiredCount} vendor live shift(s).");

        return self::SUCCESS;
    }
}
