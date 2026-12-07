<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\User;
use App\Models\VendorDeal;
use App\Models\VendorMenuItem;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class VendorDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Vendor demo seeding is forbidden in the production environment.');
        }

        if (! config('nightlife.demo_enabled')) {
            $this->command?->error('Vendor demo seeding is disabled. Set NIGHTLIFE_DEMO_ENABLED=true to enable it explicitly.');

            return;
        }

        $vendorRole = Role::findOrCreate('vendor');

        $demoSpecs = [
            [
                'email' => 'vendor@nightlifebd.test',
                'name' => 'Karim Uddin',
                'stall_name' => 'Mohammadpur Bihari Kebab Cart',
                'vendor_type' => 'night_grill',
                'phone' => '+8801711001122',
                'service_area' => 'Mohammadpur',
                'description' => 'Charcoal beef bihari kebab, luchi, and smoky boti served fresh near Town Hall.',
                'safety_badges' => ['well_lit', 'women_friendly', 'mobile_payment'],
                'accepts_bangla_qr' => true,
                'bangla_qr_merchant_label' => 'Bihari Kebab — Bangla QR',
                'live_lat' => 23.7662,
                'live_lng' => 90.3589,
                'live_area_label' => 'Mohammadpur Town Hall Corner',
                'live_crowd_level' => 'busy',
                'menu' => [
                    ['name' => 'Beef Bihari Kebab Plate', 'category' => 'Grill', 'price_bdt' => 220, 'is_featured' => true],
                    ['name' => 'Chicken Boti & Luchi Combo', 'category' => 'Grill', 'price_bdt' => 170, 'is_featured' => false],
                    ['name' => 'Mint Borhani Cup', 'category' => 'Drinks', 'price_bdt' => 45, 'is_featured' => false],
                ],
                'deal' => [
                    'title' => 'Midnight Kebab & Luchi Duo',
                    'description' => 'Free Mint Borhani with any Beef Bihari Kebab plate after 9 PM.',
                    'discount_label' => 'Free Borhani',
                ],
            ],
            [
                'email' => 'tandooritea@nightlifebd.test',
                'name' => 'Farhana Yasmin',
                'stall_name' => 'Dhanmondi Tandoori Tea & Tong',
                'vendor_type' => 'coffee_cart',
                'phone' => '+8801711002233',
                'service_area' => 'Dhanmondi',
                'description' => 'Clay-pot tandoori masala cha, Bun Maska, and warm evening lighting along Lake Road.',
                'safety_badges' => ['well_lit', 'women_friendly', 'seating', 'mobile_payment'],
                'accepts_bangla_qr' => true,
                'bangla_qr_merchant_label' => 'Dhanmondi Tandoori Tea — Bangla QR',
                'live_lat' => 23.7461,
                'live_lng' => 90.3742,
                'live_area_label' => 'Dhanmondi Lake Road 8/A',
                'live_crowd_level' => 'moderate',
                'menu' => [
                    ['name' => 'Matka Tandoori Masala Tea', 'category' => 'Hot Drinks', 'price_bdt' => 60, 'is_featured' => true],
                    ['name' => 'Butter Bun Maska', 'category' => 'Snacks', 'price_bdt' => 70, 'is_featured' => false],
                ],
            ],
            [
                'email' => 'bananivan@nightlifebd.test',
                'name' => 'Tanvir Ahmed',
                'stall_name' => 'Banani Night Coffee Van',
                'vendor_type' => 'coffee_cart',
                'phone' => '+8801711003344',
                'service_area' => 'Banani',
                'description' => 'Specialty iced latte, espresso, and grilled chicken panini outside Road 11.',
                'safety_badges' => ['well_lit', 'cctv_guard', 'mobile_payment'],
                'live_lat' => 23.7937,
                'live_lng' => 90.4066,
                'live_area_label' => 'Banani Road 11 Bridge',
                'live_crowd_level' => 'moderate',
                'menu' => [
                    ['name' => 'Iced Spanish Latte', 'category' => 'Coffee', 'price_bdt' => 190, 'is_featured' => true],
                    ['name' => 'Smoked Chicken Panini', 'category' => 'Savory', 'price_bdt' => 240, 'is_featured' => false],
                ],
            ],
            [
                'email' => 'olddhakachaap@nightlifebd.test',
                'name' => 'Haji Salam',
                'stall_name' => 'Old Dhaka Bakarkhani & Chaap',
                'vendor_type' => 'street_food',
                'phone' => '+8801711004455',
                'service_area' => 'Old Dhaka',
                'description' => 'Crispy Old Dhaka bakarkhani, spicy beef chaap, and chilled badam sharbat.',
                'safety_badges' => ['well_lit', 'seating'],
                'live_lat' => 23.7104,
                'live_lng' => 90.4074,
                'live_area_label' => 'Nazira Bazar Night Strip',
                'live_crowd_level' => 'busy',
                'menu' => [
                    ['name' => 'Crispy Bakarkhani + Beef Chaap', 'category' => 'Combo', 'price_bdt' => 210, 'is_featured' => true],
                    ['name' => 'Badam Sharbat Glass', 'category' => 'Drinks', 'price_bdt' => 80, 'is_featured' => false],
                ],
            ],
        ];

        $passwordHash = Hash::make('Vendor@2026!');

        foreach ($demoSpecs as $spec) {
            $user = User::updateOrCreate(
                ['email' => $spec['email']],
                [
                    'name' => $spec['name'],
                    'phone' => $spec['phone'],
                    'password' => $passwordHash,
                    'email_verified_at' => now(),
                    'is_banned' => false,
                ]
            );
            $user->syncRoles([$vendorRole]);

            $profile = VendorProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'stall_name' => $spec['stall_name'],
                    'vendor_type' => $spec['vendor_type'],
                    'phone' => $spec['phone'],
                    'service_area' => $spec['service_area'],
                    'description' => $spec['description'],
                    'verification_status' => 'approved',
                    'safety_badges' => $spec['safety_badges'],
                    'accepts_bangla_qr' => (bool) ($spec['accepts_bangla_qr'] ?? false),
                    'bangla_qr_merchant_label' => $spec['bangla_qr_merchant_label'] ?? null,
                    'is_live' => true,
                    'live_lat' => $spec['live_lat'],
                    'live_lng' => $spec['live_lng'],
                    'live_area_label' => $spec['live_area_label'],
                    'live_crowd_level' => $spec['live_crowd_level'],
                    'live_started_at' => now(),
                    'live_until' => now()->addHours(8),
                    'approved_at' => now(),
                    'rejection_reason' => null,
                ]
            );

            foreach ($spec['menu'] as $idx => $item) {
                VendorMenuItem::updateOrCreate(
                    ['vendor_profile_id' => $profile->id, 'name' => $item['name']],
                    [
                        'category' => $item['category'],
                        'price_bdt' => $item['price_bdt'],
                        'is_available' => true,
                        'is_featured' => $item['is_featured'],
                        'sort_order' => $idx + 1,
                    ]
                );
            }

            if (! empty($spec['deal'])) {
                VendorDeal::updateOrCreate(
                    ['vendor_profile_id' => $profile->id, 'title' => $spec['deal']['title']],
                    [
                        'description' => $spec['deal']['description'],
                        'discount_label' => $spec['deal']['discount_label'],
                        'starts_at' => now()->subHour(),
                        'ends_at' => now()->addHours(12),
                        'max_claims' => 100,
                        'is_active' => true,
                    ]
                );
            }
        }

        // Open booth slots on any upcoming published event if none configured yet
        $upcomingEvent = Event::published()->upcoming()->orderBy('starts_at')->first();
        if ($upcomingEvent && (int) $upcomingEvent->vendor_booth_slots === 0) {
            $upcomingEvent->update([
                'vendor_booth_slots' => 12,
                'vendor_booth_fee_bdt' => 1500,
            ]);
        }

        // Seed 1 sample active pickup token on vendor@nightlifebd.test for immediate demo visibility
        $primaryVendor = User::where('email', 'vendor@nightlifebd.test')->first()?->vendorProfile;
        if ($primaryVendor) {
            $firstMenu = $primaryVendor->menuItems()->where('is_available', true)->first();
            $sampleCustomer = User::where('email', 'user@test.com')->first()
                ?? User::firstOrCreate(
                    ['email' => 'customer@nightlifebd.test'],
                    [
                        'name' => 'Demo Night Diner',
                        'password' => $passwordHash,
                        'email_verified_at' => now(),
                        'is_adult_confirmed' => true,
                    ]
                );
            if (! $sampleCustomer->hasRole('user') && ! $sampleCustomer->hasRole('vendor')) {
                $sampleCustomer->assignRole(Role::findOrCreate('user'));
            }

            if ($firstMenu) {
                VendorPickupOrder::firstOrCreate(
                    ['token_code' => 'PKP-1001'],
                    [
                        'vendor_profile_id' => $primaryVendor->id,
                        'user_id' => $sampleCustomer->id,
                        'items_json' => [[
                            'item_id' => $firstMenu->id,
                            'name' => $firstMenu->name,
                            'price_bdt' => $firstMenu->price_bdt,
                            'qty' => 2,
                            'line_total_bdt' => $firstMenu->price_bdt * 2,
                        ]],
                        'total_bdt' => $firstMenu->price_bdt * 2,
                        'payment_method' => 'bangla_qr',
                        'status' => 'queued',
                        'estimated_minutes' => 12,
                        'notes' => 'Extra onion and green chutney',
                    ]
                );
            }
        }
    }
}
