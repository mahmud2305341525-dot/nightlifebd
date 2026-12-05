<?php

namespace App\Console\Commands;

use App\Services\LiveNewsIncidentService;
use Illuminate\Console\Command;

class FetchNewsIncidents extends Command
{
    protected $signature = 'incidents:fetch-news {--limit=25 : Maximum number of new RSS advisories to store per run}';

    protected $description = 'Fetch public Dhaka safety advisories from configured news RSS feeds';

    public function handle(LiveNewsIncidentService $service): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        $stats = $service->fetchAndStore($limit);

        $this->info("Fetched {$stats['fetched']} RSS item(s); saved {$stats['saved']}, skipped {$stats['skipped_duplicate']} duplicate(s), {$stats['skipped_old']} old, {$stats['skipped_irrelevant']} off-topic.");

        return self::SUCCESS;
    }
}
