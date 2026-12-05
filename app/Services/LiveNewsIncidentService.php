<?php

namespace App\Services;

use App\Models\NewsIncident;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fetches Dhaka public safety advisories from configured RSS feeds,
 * extracts structured category/severity/area via Gemini (or keyword fallback),
 * and maps areas to Dhaka coordinates using a static neighborhood dictionary + Nominatim.
 */
class LiveNewsIncidentService
{
    /**
     * Static coordinates for major Dhaka neighborhoods to prevent Nominatim rate-limit hits.
     *
     * @var array<string, array{lat: float, lng: float, aliases: list<string>}>
     */
    public const DHAKA_NEIGHBORHOODS = [
        'Gulshan' => ['lat' => 23.7925, 'lng' => 90.4078, 'aliases' => ['gulshan', 'গুলশান']],
        'Banani' => ['lat' => 23.7937, 'lng' => 90.4066, 'aliases' => ['banani', 'বনানী']],
        'Dhanmondi' => ['lat' => 23.7461, 'lng' => 90.3742, 'aliases' => ['dhanmondi', 'dhanmandi', 'ধানমন্ডি']],
        'Uttara' => ['lat' => 23.8759, 'lng' => 90.3795, 'aliases' => ['uttara', 'উত্তরা']],
        'Mirpur' => ['lat' => 23.8223, 'lng' => 90.3654, 'aliases' => ['mirpur', 'মিরপুর']],
        'Mohammadpur' => ['lat' => 23.7662, 'lng' => 90.3589, 'aliases' => ['mohammadpur', 'মোহাম্মদপুর']],
        'Motijheel' => ['lat' => 23.7330, 'lng' => 90.4172, 'aliases' => ['motijheel', 'মতিঝিল']],
        'Farmgate' => ['lat' => 23.7561, 'lng' => 90.3872, 'aliases' => ['farmgate', 'ফার্মগেট']],
        'Shahbagh' => ['lat' => 23.7389, 'lng' => 90.3958, 'aliases' => ['shahbagh', 'shahbag', 'শাহবাগ']],
        'Mohakhali' => ['lat' => 23.7781, 'lng' => 90.4024, 'aliases' => ['mohakhali', 'মহাখালী']],
        'Bashundhara' => ['lat' => 23.8191, 'lng' => 90.4526, 'aliases' => ['bashundhara', 'বসুন্ধরা']],
        'Badda' => ['lat' => 23.7805, 'lng' => 90.4267, 'aliases' => ['badda', 'বাড্ডা']],
        'Rampura' => ['lat' => 23.7615, 'lng' => 90.4203, 'aliases' => ['rampura', 'রামপুরা']],
        'Old Dhaka' => ['lat' => 23.7104, 'lng' => 90.4074, 'aliases' => ['old dhaka', 'পুরান ঢাকা', 'sadarghat', 'লালবাগ', 'lalbagh', 'jatrabari', 'যাত্রাবাড়ী']],
    ];

    public function __construct(
        private GeminiService $gemini,
        private LocalAnalyzer $local,
        private GeocodingService $geocoder,
    ) {}

    /**
     * @return array{fetched: int, saved: int, skipped_old: int, skipped_duplicate: int, failed_feeds: int}
     */
    public function fetchAndStore(int $limit = 25): array
    {
        $feeds = array_values(array_filter((array) config('nightlife.news_rss_feeds', [])));
        $cutoff = now()->subDays(7);
        $stats = [
            'fetched' => 0,
            'saved' => 0,
            'skipped_old' => 0,
            'skipped_duplicate' => 0,
            'failed_feeds' => 0,
        ];

        $processed = 0;

        foreach ($feeds as $feedUrl) {
            if ($processed >= $limit) {
                break;
            }

            $items = $this->fetchFeed($feedUrl);
            if ($items === null) {
                $stats['failed_feeds']++;

                continue;
            }

            foreach ($items as $item) {
                if ($processed >= $limit) {
                    break;
                }

                $stats['fetched']++;
                $url = Str::limit(trim($item['link']), 512, '');
                if ($url === '' || ! str_starts_with($url, 'http')) {
                    continue;
                }

                $publishedAt = $item['published_at'] ?? now();
                if ($publishedAt->lt($cutoff)) {
                    $stats['skipped_old']++;

                    continue;
                }

                if (NewsIncident::where('source_url', $url)->exists()) {
                    $stats['skipped_duplicate']++;

                    continue;
                }

                $extracted = $this->extractMetadata($item['title'], $item['description']);
                $coords = $this->resolveCoordinates($extracted['area_name'], $item['title'].' '.$item['description']);

                NewsIncident::updateOrCreate(
                    ['source_url' => $url],
                    [
                        'title' => Str::limit($item['title'], 255, ''),
                        'source_name' => Str::limit($item['source_name'] ?: __('News Advisory'), 120, ''),
                        'published_at' => $publishedAt,
                        'summary' => Str::limit($extracted['summary'], 500, ''),
                        'category' => $extracted['category'],
                        'severity' => $extracted['severity'],
                        'area_name' => $extracted['area_name'] ? Str::limit($extracted['area_name'], 80, '') : null,
                        'lat' => $coords ? $coords['lat'] : null,
                        'lng' => $coords ? $coords['lng'] : null,
                        'confidence' => 'external_rss',
                        'expires_at' => $publishedAt->copy()->addDays(7),
                    ]
                );

                $stats['saved']++;
                $processed++;
            }
        }

        // Remove expired rows beyond retention window
        NewsIncident::whereNotNull('expires_at')->where('expires_at', '<=', now())->delete();

        Cache::put('nightlife:sync:news_at', now()->toIso8601String(), now()->addDays(7));

        return $stats;
    }

    /**
     * @return list<array{title: string, link: string, source_name: string, published_at: ?Carbon, description: string}>|null
     */
    public function fetchFeed(string $feedUrl): ?array
    {
        try {
            $res = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'NightLifeBD/1.0 (+https://nightlifebd.local)'])
                ->get($feedUrl);

            if (! $res->successful()) {
                return null;
            }

            $prev = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($res->body(), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);

            if ($xml === false) {
                return null;
            }

            $items = [];
            $channelTitle = trim((string) ($xml->channel->title ?? $xml->title ?? 'Dhaka News'));

            if (isset($xml->channel->item)) {
                foreach ($xml->channel->item as $node) {
                    $title = trim(html_entity_decode(strip_tags((string) ($node->title ?? '')), ENT_QUOTES | ENT_HTML5));
                    $link = trim((string) ($node->link ?? ''));
                    $desc = trim(html_entity_decode(strip_tags((string) ($node->description ?? '')), ENT_QUOTES | ENT_HTML5));
                    $sourceName = trim((string) ($node->source ?? $channelTitle));
                    $pubRaw = trim((string) ($node->pubDate ?? ''));

                    if ($title === '' || $link === '') {
                        continue;
                    }

                    $items[] = [
                        'title' => $title,
                        'link' => $link,
                        'source_name' => $sourceName !== '' ? $sourceName : 'News RSS',
                        'published_at' => $this->parseDate($pubRaw),
                        'description' => $desc,
                    ];
                }
            } elseif (isset($xml->entry)) {
                foreach ($xml->entry as $entry) {
                    $title = trim(html_entity_decode(strip_tags((string) ($entry->title ?? '')), ENT_QUOTES | ENT_HTML5));
                    $link = trim((string) ($entry->link['href'] ?? $entry->link ?? ''));
                    $desc = trim(html_entity_decode(strip_tags((string) ($entry->summary ?? $entry->content ?? '')), ENT_QUOTES | ENT_HTML5));
                    $pubRaw = trim((string) ($entry->published ?? $entry->updated ?? ''));

                    if ($title === '' || $link === '') {
                        continue;
                    }

                    $items[] = [
                        'title' => $title,
                        'link' => $link,
                        'source_name' => $channelTitle !== '' ? $channelTitle : 'News Feed',
                        'published_at' => $this->parseDate($pubRaw),
                        'description' => $desc,
                    ];
                }
            }

            return $items;
        } catch (\Throwable $e) {
            Log::info('RSS feed fetch skipped: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @return array{category: string, severity: int, area_name: ?string, summary: string}
     */
    public function extractMetadata(string $title, string $description): array
    {
        $combined = trim($title.' — '.$description);

        if ($this->gemini->enabled()) {
            $json = $this->gemini->json(<<<PROMPT
Analyze this Dhaka news headline and excerpt as a safety advisory. Return ONLY JSON:
{"category":"mugging|harassment|road_accident|traffic_block|fire|protest|other","severity":1,"area_name":"Dhaka neighborhood name or null","summary":"Concise 1-sentence factual safety advisory."}
Headline/Text: """{$combined}"""
PROMPT);
            if (is_array($json) && isset($json['category'])) {
                $cat = in_array($json['category'], NewsIncident::CATEGORIES, true) ? $json['category'] : 'other';
                $sev = max(1, min(5, (int) ($json['severity'] ?? 3)));
                $area = isset($json['area_name']) && is_string($json['area_name']) && trim($json['area_name']) !== ''
                    ? trim($json['area_name'])
                    : $this->detectNeighborhoodName($combined);
                $summary = trim((string) ($json['summary'] ?? $description ?: $title));

                return [
                    'category' => $cat,
                    'severity' => $sev,
                    'area_name' => $area,
                    'summary' => $summary !== '' ? $summary : $title,
                ];
            }
        }

        // Deterministic offline fallback
        $lower = mb_strtolower($combined);
        $category = $this->classifyKeywordCategory($lower);
        $severity = match ($category) {
            'fire', 'mugging' => 4,
            'road_accident', 'harassment' => 3,
            'protest', 'traffic_block' => 3,
            default => max(2, min(5, (int) ($this->local->analyze($combined)['severity'] ?? 2))),
        };

        $area = $this->detectNeighborhoodName($combined);
        $summary = $description !== '' ? Str::limit($description, 220) : $title;

        return [
            'category' => $category,
            'severity' => $severity,
            'area_name' => $area,
            'summary' => $summary,
        ];
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public function resolveCoordinates(?string $areaName, string $context = ''): ?array
    {
        $candidate = $areaName ?: $this->detectNeighborhoodName($context);
        if (! $candidate) {
            return null;
        }

        $lower = mb_strtolower($candidate);
        foreach (self::DHAKA_NEIGHBORHOODS as $name => $info) {
            if ($lower === mb_strtolower($name)) {
                return ['lat' => $info['lat'], 'lng' => $info['lng']];
            }
            foreach ($info['aliases'] as $alias) {
                if (mb_strpos($lower, mb_strtolower($alias)) !== false) {
                    return ['lat' => $info['lat'], 'lng' => $info['lng']];
                }
            }
        }

        $results = $this->geocoder->search($candidate);
        if (! empty($results[0]['lat']) && ! empty($results[0]['lng'])) {
            return [
                'lat' => round((float) $results[0]['lat'], 7),
                'lng' => round((float) $results[0]['lng'], 7),
            ];
        }

        return null;
    }

    private function detectNeighborhoodName(string $text): ?string
    {
        $lower = mb_strtolower($text);
        foreach (self::DHAKA_NEIGHBORHOODS as $name => $info) {
            foreach ($info['aliases'] as $alias) {
                if (mb_strpos($lower, mb_strtolower($alias)) !== false) {
                    return $name;
                }
            }
        }

        return null;
    }

    private function classifyKeywordCategory(string $lower): string
    {
        $map = [
            'mugging' => ['mugger', 'mugging', 'snatch', 'robber', 'theft', 'ছিনতাই', 'ডাকাতি', 'চুরি'],
            'harassment' => ['harass', 'eve-teas', 'eve teas', 'assault', 'molest', 'হয়রানি', 'ইভটিজিং', 'হামলা'],
            'road_accident' => ['accident', 'crash', 'collision', 'run over', 'injured', 'দুর্ঘটনা', 'সড়ক'],
            'traffic_block' => ['roadblock', 'road block', 'traffic jam', 'gridlock', 'blockade', 'অবরোধ', 'যানজট', 'সড়ক বন্ধ'],
            'fire' => ['fire', 'blaze', 'engulfed', 'flames', 'অগ্নিকাণ্ড', 'আগুন'],
            'protest' => ['protest', 'demonstrat', 'rally', 'clash', 'strike', 'hartal', 'মিছিল', 'বিক্ষোভ', 'সংঘর্ষ'],
        ];

        foreach ($map as $cat => $keywords) {
            foreach ($keywords as $kw) {
                if (mb_strpos($lower, $kw) !== false) {
                    return $cat;
                }
            }
        }

        return 'other';
    }

    private function parseDate(string $raw): Carbon
    {
        if ($raw === '') {
            return now();
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return now();
        }
    }
}
