<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\User;
use App\Models\Venue;
use App\Services\SafetyScoreService;
use App\Support\PublicCatalogCache;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class EventSeeder extends Seeder
{
    public function run(): void
    {
        $organizer = User::where('email', 'admin@nightlifebd.test')->first()
            ?? User::where('email', 'admin@test.com')->first()
            ?? User::where('email', 'admin@nightlifebd.com')->first()
            ?? User::first();

        if (! $organizer) {
            return;
        }

        $partner = User::where('email', 'partner@test.com')->first();
        $scoreService = app(SafetyScoreService::class);

        $events = [
            // ── Rock / Live Concert ─────────────────────────────────────────
            [
                'title' => 'Bijoy Concert 2026',
                'category' => 'concert',
                'area' => 'Sher-e-Bangla Nagar',
                'venue_name' => 'Manik Mia Avenue',
                'address' => 'Manik Mia Avenue, Sher-e-Bangla Nagar, Dhaka',
                'lat' => 23.7604,
                'lng' => 90.3788,
                'starts_at' => Carbon::create(2026, 12, 16, 18, 0, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 16, 23, 0, 0, 'Asia/Dhaka'),
                'description' => 'Victory Day open-air rock tribute featuring leading Bangladeshi rock bands and patriotic classics beside the Jatiya Sangsad plaza. Well-lit perimeter corridors with Dhaka Metropolitan Police patrol posts.',
                'is_featured' => true,
                'vendor_booth_slots' => 12,
                'vendor_booth_fee_bdt' => 2500,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 3], // night: 87
                'tiers' => [
                    ['name' => 'Free Community RSVP', 'price' => 0.00, 'capacity' => 1500, 'max_per_user' => 4],
                    ['name' => 'General Admission Stage Zone', 'price' => 400.00, 'capacity' => 800, 'max_per_user' => 5],
                ],
            ],
            [
                'title' => 'Army Stadium Winter Rock Live',
                'category' => 'concert',
                'area' => 'Banani',
                'venue_name' => 'Bangladesh Army Stadium',
                'address' => 'Bangladesh Army Stadium, Airport Road, Banani, Dhaka',
                'lat' => 23.8065,
                'lng' => 90.4039,
                'starts_at' => Carbon::create(2026, 12, 27, 18, 0, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 27, 23, 30, 0, 'Asia/Dhaka'),
                'description' => 'Year-end stadium rock spectacle headlined by Dhaka’s premier heavy metal and alternative groups. Features dedicated security screening gates, stadium floodlights, and verified safe egress routes.',
                'is_featured' => true,
                'vendor_booth_slots' => 15,
                'vendor_booth_fee_bdt' => 3500,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 4], // night: 91
                'tiers' => [
                    ['name' => 'General Admission', 'price' => 600.00, 'capacity' => 2500, 'max_per_user' => 5],
                    ['name' => 'VIP Front Pit Pass', 'price' => 1800.00, 'capacity' => 300, 'max_per_user' => 3],
                ],
            ],

            // ── Acoustic / Indie Gig ────────────────────────────────────────
            [
                'title' => 'Dhaka Underground & Indie Session',
                'category' => 'live_music',
                'area' => 'Banani',
                'venue_name' => 'Jatra Biroti Rooftop',
                'address' => '60 Kemal Ataturk Avenue, Banani, Dhaka',
                'lat' => 23.7937,
                'lng' => 90.4043,
                'starts_at' => Carbon::create(2026, 12, 11, 19, 0, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 11, 22, 30, 0, 'Asia/Dhaka'),
                'description' => 'Intimate rooftop acoustic showcase spotlighting emerging Dhaka folk-rock and indie songwriters. Warm stage lighting, seated café service, and elevator security check-in.',
                'is_featured' => false,
                'vendor_booth_slots' => 5,
                'vendor_booth_fee_bdt' => 1500,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 2], // night: 83
                'tiers' => [
                    ['name' => 'General Admission', 'price' => 350.00, 'capacity' => 120, 'max_per_user' => 4],
                    ['name' => 'Reserved Terrace Table', 'price' => 900.00, 'capacity' => 40, 'max_per_user' => 2],
                ],
            ],
            [
                'title' => 'Lakeside Unplugged Night',
                'category' => 'live_music',
                'area' => 'Dhanmondi',
                'venue_name' => 'Rabindra Sarobar',
                'address' => 'Rabindra Sarobar Amphitheatre, Road 8/A, Dhanmondi, Dhaka',
                'lat' => 23.7465,
                'lng' => 90.3760,
                'starts_at' => Carbon::create(2026, 12, 14, 18, 30, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 14, 22, 0, 0, 'Asia/Dhaka'),
                'description' => 'An unplugged lakeside evening of acoustic guitars, bamboo flute, and heartfelt Bangla ballads by Dhanmondi Lake. Open community atmosphere with well-lit lakeside walkways.',
                'is_featured' => true,
                'vendor_booth_slots' => 6,
                'vendor_booth_fee_bdt' => 1200,
                'safety' => ['has_cctv' => true, 'has_guard' => false, 'lighting' => 5], // night: 75
                'tiers' => [
                    ['name' => 'Free Community RSVP', 'price' => 0.00, 'capacity' => 600, 'max_per_user' => 4],
                    ['name' => 'GA Amphitheatre Pass', 'price' => 250.00, 'capacity' => 200, 'max_per_user' => 4],
                ],
            ],

            // ── Night Festival ──────────────────────────────────────────────
            [
                'title' => 'Winter in the Zone: Warmup Dhaka',
                'category' => 'festival',
                'area' => 'Kuril / Bashundhara',
                'venue_name' => 'ICCB Hall 1',
                'address' => 'International Convention City Bashundhara (ICCB Hall 1), Kuril, Dhaka',
                'lat' => 23.8206,
                'lng' => 90.4227,
                'starts_at' => Carbon::create(2026, 12, 12, 19, 0, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 12, 23, 45, 0, 'Asia/Dhaka'),
                'description' => 'Indoor winter music and visual arts festival uniting electronic sets, indie bands, and late-night craft stalls inside ICCB Hall 1. Dedicated drop-off bay and Evercare emergency corridor.',
                'is_featured' => true,
                'vendor_booth_slots' => 10,
                'vendor_booth_fee_bdt' => 3000,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 4], // night: 91
                'tiers' => [
                    ['name' => 'Early Bird Pass', 'price' => 500.00, 'capacity' => 400, 'max_per_user' => 4],
                    ['name' => 'General Admission', 'price' => 850.00, 'capacity' => 1000, 'max_per_user' => 5],
                ],
            ],
            [
                'title' => 'Hatirjheel Lakeside Folk & Sufi Fest',
                'category' => 'festival',
                'area' => 'Hatirjheel',
                'venue_name' => 'Hatirjheel Amphitheatre',
                'address' => 'Hatirjheel Open-Air Amphitheatre, Hatirjheel, Dhaka',
                'lat' => 23.7595,
                'lng' => 90.4038,
                'starts_at' => Carbon::create(2026, 12, 18, 19, 30, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 18, 23, 15, 0, 'Asia/Dhaka'),
                'description' => 'Moonlit Baul, folk, and Sufi fusion celebration beside the Hatirjheel waterfront promenade. Equipped with illuminated walkways, security marshals, and safe shuttle pickup lanes.',
                'is_featured' => false,
                'vendor_booth_slots' => 8,
                'vendor_booth_fee_bdt' => 1800,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 2], // night: 83
                'tiers' => [
                    ['name' => 'Free Community RSVP', 'price' => 0.00, 'capacity' => 500, 'max_per_user' => 4],
                    ['name' => 'General Admission', 'price' => 450.00, 'capacity' => 350, 'max_per_user' => 4],
                ],
            ],

            // ── Street Food & Night Market ──────────────────────────────────
            [
                'title' => 'Old Dhaka Midnight Food & Music Carnival',
                'category' => 'night_market',
                'area' => 'Old Dhaka',
                'venue_name' => 'Ahsan Manzil Riverfront',
                'address' => 'Ahsan Manzil Riverfront Plaza, Kumartoli, Old Dhaka',
                'lat' => 23.7086,
                'lng' => 90.4060,
                'starts_at' => Carbon::create(2026, 12, 20, 19, 0, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 20, 23, 55, 0, 'Asia/Dhaka'),
                'description' => 'Night food carnival celebrating Puran Dhaka’s heritage bakarkhani, Haji biryani, charcoal kebabs, and live street qawwali along the illuminated Buriganga promenade.',
                'is_featured' => true,
                'vendor_booth_slots' => 14,
                'vendor_booth_fee_bdt' => 1500,
                'safety' => ['has_cctv' => false, 'has_guard' => true, 'lighting' => 5], // night: 75
                'tiers' => [
                    ['name' => 'Free Community RSVP', 'price' => 0.00, 'capacity' => 1000, 'max_per_user' => 5],
                    ['name' => 'Tasting & Chai Pass', 'price' => 350.00, 'capacity' => 400, 'max_per_user' => 4],
                ],
            ],
            [
                'title' => 'Dhaka Night Market & Coffee Pop-Up',
                'category' => 'night_market',
                'area' => 'Gulshan 2',
                'venue_name' => 'Justice Shahabuddin Park Plaza',
                'address' => 'Justice Shahabuddin Ahmed Park, Road 83, Gulshan 2, Dhaka',
                'lat' => 23.7925,
                'lng' => 90.4152,
                'starts_at' => Carbon::create(2026, 12, 23, 18, 30, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 23, 22, 45, 0, 'Asia/Dhaka'),
                'description' => 'Artisan pour-over coffee stalls, late-night street bites, handmade winter crafts, and vinyl listening booths set inside brightly lit Justice Shahabuddin Park Plaza.',
                'is_featured' => false,
                'vendor_booth_slots' => 12,
                'vendor_booth_fee_bdt' => 2200,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 4], // night: 91
                'tiers' => [
                    ['name' => 'Free Community RSVP', 'price' => 0.00, 'capacity' => 800, 'max_per_user' => 4],
                    ['name' => 'Coffee & Vinyl Tasting Pass', 'price' => 500.00, 'capacity' => 200, 'max_per_user' => 3],
                ],
            ],

            // ── Cultural & Art Show ─────────────────────────────────────────
            [
                'title' => 'Maihar Parampara: Classical Night',
                'category' => 'cultural',
                'area' => 'Dhanmondi',
                'venue_name' => 'Chhayanaut Cultural Center',
                'address' => 'Chhayanaut Cultural Center, House 72, Road 15A, Dhanmondi, Dhaka',
                'lat' => 23.7458,
                'lng' => 90.3712,
                'starts_at' => Carbon::create(2026, 12, 19, 17, 30, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 19, 21, 30, 0, 'Asia/Dhaka'),
                'description' => 'An evening of North Indian classical raga recitals featuring sitar, sarod, and tabla maestros inside Chhayanaut’s main auditorium with full venue security.',
                'is_featured' => false,
                'vendor_booth_slots' => 4,
                'vendor_booth_fee_bdt' => 1500,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 4], // night: 91
                'tiers' => [
                    ['name' => 'Free Student RSVP', 'price' => 0.00, 'capacity' => 150, 'max_per_user' => 2],
                    ['name' => 'General Admission Auditorium', 'price' => 400.00, 'capacity' => 350, 'max_per_user' => 4],
                ],
            ],
            [
                'title' => 'Dhaka Winter Art & Theatre Gala',
                'category' => 'cultural',
                'area' => 'Segunbagicha',
                'venue_name' => 'Bangladesh Shilpakala Academy',
                'address' => 'National Theatre Hall, Bangladesh Shilpakala Academy, Segunbagicha, Dhaka',
                'lat' => 23.7367,
                'lng' => 90.4090,
                'starts_at' => Carbon::create(2026, 12, 25, 18, 0, 0, 'Asia/Dhaka'),
                'ends_at' => Carbon::create(2026, 12, 25, 22, 0, 0, 'Asia/Dhaka'),
                'description' => 'Curated night gallery walk, contemporary Bangla stage play, and outdoor sculpture illumination across Shilpakala Academy’s cultural complex near Metro Rail Secretariat station.',
                'is_featured' => true,
                'vendor_booth_slots' => 6,
                'vendor_booth_fee_bdt' => 1600,
                'safety' => ['has_cctv' => true, 'has_guard' => true, 'lighting' => 3], // night: 87
                'tiers' => [
                    ['name' => 'Free Gallery RSVP', 'price' => 0.00, 'capacity' => 400, 'max_per_user' => 4],
                    ['name' => 'General Admission Theatre Pass', 'price' => 300.00, 'capacity' => 450, 'max_per_user' => 4],
                ],
            ],
        ];

        foreach ($events as $item) {
            $tiers = $item['tiers'];
            $safety = $item['safety'];
            $venueName = $item['venue_name'];
            unset($item['tiers'], $item['safety'], $item['venue_name']);

            $slug = Str::slug($item['title']);

            $venue = Venue::updateOrCreate(
                ['source_id' => 'demo/dhaka-event-venue/'.$slug],
                [
                    'owner_id' => $partner?->id ?? $organizer->id,
                    'name' => $venueName,
                    'category' => 'event',
                    'area' => $item['area'],
                    'price_tier' => 2,
                    'lat' => $item['lat'],
                    'lng' => $item['lng'],
                    'opens_at' => '16:00',
                    'closes_at' => '00:00',
                    'has_cctv' => $safety['has_cctv'],
                    'has_guard' => $safety['has_guard'],
                    'lighting' => $safety['lighting'],
                    'is_restricted' => false,
                    'status' => 'approved',
                    'vibe_tags' => 'events,music,safe-corridor',
                    'description' => $item['address'].' — Verified Dhaka cultural & concert venue.',
                    'source' => 'demo',
                    'verification_level' => 'verified',
                    'imported_at' => now(),
                ]
            );
            $scoreService->recalcVenue($venue);

            $item['slug'] = $slug;
            $item['venue_id'] = $venue->id;
            $item['organizer_id'] = $organizer->id;
            $item['status'] = 'published';

            $event = Event::updateOrCreate(
                ['slug' => $slug],
                $item
            );

            foreach ($tiers as $tier) {
                $event->ticketTiers()->updateOrCreate(
                    ['name' => $tier['name']],
                    $tier
                );
            }
        }

        PublicCatalogCache::forgetVenues();
        PublicCatalogCache::forgetEvents();
    }
}
