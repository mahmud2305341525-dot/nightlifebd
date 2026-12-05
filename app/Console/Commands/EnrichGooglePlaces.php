<?php

namespace App\Console\Commands;

use App\Services\GooglePlacesEnricherService;
use Illuminate\Console\Command;

class EnrichGooglePlaces extends Command
{
    protected $signature = 'venues:enrich-places {--limit=25 : Maximum number of venues to enrich in one run}';

    protected $description = 'Enrich approved venues with Google Places (New) ratings, opening hours, and price level';

    public function handle(GooglePlacesEnricherService $enricher): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        $result = $enricher->enrichBatch($limit);

        if ($result['status'] === 'skipped_no_key') {
            $this->info('Skipped: GOOGLE_PLACES_API_KEY is not configured.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'daily_cap_reached') {
            $this->warn('Daily Google Places enrichment cap reached for today.');

            return self::SUCCESS;
        }

        $this->info("Processed {$result['processed']} venue(s), updated {$result['updated']}. Remaining daily quota: {$result['remaining_daily_quota']}.");

        return self::SUCCESS;
    }
}
