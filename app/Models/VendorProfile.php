<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class VendorProfile extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'stall_name',
        'vendor_type',
        'phone',
        'service_area',
        'description',
        'stall_photo_path',
        'verification_status',
        'safety_badges',
        'is_live',
        'live_lat',
        'live_lng',
        'live_area_label',
        'live_crowd_level',
        'prep_time_minutes',
        'live_announcement',
        'live_started_at',
        'live_until',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'accepts_bangla_qr',
        'bangla_qr_image_path',
        'bangla_qr_merchant_label',
    ];

    public const PREP_TIME_OPTIONS = [5, 10, 15, 25, 35];

    public const VENDOR_TYPES = [
        'street_food' => 'Street Food Cart',
        'coffee_cart' => 'Coffee & Tea Van',
        'night_grill' => 'Night Grill & Kebab',
        'juice_snack' => 'Juice & Quick Snack',
        'popup_merch' => 'Pop-Up Craft & Merch',
    ];

    public const SAFETY_BADGES = [
        'well_lit' => 'Well-Lit Area',
        'women_friendly' => 'Women/Family-Friendly',
        'seating' => 'Seating Available',
        'cctv_guard' => 'Nearby CCTV/Guard',
        'mobile_payment' => 'bKash/Nagad Accepted',
    ];

    public const CROWD_LEVELS = [
        'quiet' => 'Quiet',
        'moderate' => 'Moderate',
        'busy' => 'Busy',
    ];

    public const VERIFICATION_STATUSES = ['pending', 'approved', 'rejected', 'suspended'];

    /** Approximate Dhaka Metro bounding box for stall GPS validation. */
    public const DHAKA_MIN_LAT = 23.60;

    public const DHAKA_MAX_LAT = 23.98;

    public const DHAKA_MIN_LNG = 90.20;

    public const DHAKA_MAX_LNG = 90.58;

    /** @var array<string, array{lat: float, lng: float}> */
    public const DHAKA_PRESETS = [
        'Dhanmondi' => ['lat' => 23.7461, 'lng' => 90.3742],
        'Mohammadpur' => ['lat' => 23.7662, 'lng' => 90.3589],
        'Mirpur' => ['lat' => 23.8223, 'lng' => 90.3654],
        'Gulshan' => ['lat' => 23.7925, 'lng' => 90.4078],
        'Banani' => ['lat' => 23.7937, 'lng' => 90.4066],
        'Uttara' => ['lat' => 23.8759, 'lng' => 90.3795],
        'Old Dhaka' => ['lat' => 23.7104, 'lng' => 90.4074],
        'Farmgate' => ['lat' => 23.7561, 'lng' => 90.3872],
        'Badda' => ['lat' => 23.7805, 'lng' => 90.4267],
        'Bashundhara' => ['lat' => 23.8191, 'lng' => 90.4526],
        'Shahbagh' => ['lat' => 23.7389, 'lng' => 90.3958],
    ];

    protected function casts(): array
    {
        return [
            'safety_badges' => 'array',
            'accepts_bangla_qr' => 'boolean',
            'is_live' => 'boolean',
            'live_lat' => 'float',
            'live_lng' => 'float',
            'prep_time_minutes' => 'integer',
            'live_started_at' => 'datetime',
            'live_until' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(VendorMenuItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(VendorReview::class);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(VendorDeal::class);
    }

    public function booths(): HasMany
    {
        return $this->hasMany(EventVendorBooth::class);
    }

    public function pickupOrders(): HasMany
    {
        return $this->hasMany(VendorPickupOrder::class);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('verification_status', 'approved');
    }

    public function scopeCurrentlyLive(Builder $query): Builder
    {
        return $query
            ->approved()
            ->where('is_live', true)
            ->whereNotNull('live_lat')
            ->whereNotNull('live_lng')
            ->where('live_until', '>', now());
    }

    public function isCurrentlyLive(): bool
    {
        return $this->verification_status === 'approved'
            && $this->is_live
            && $this->live_lat !== null
            && $this->live_lng !== null
            && $this->live_until !== null
            && $this->live_until->isFuture();
    }

    public function typeLabel(): string
    {
        return __(self::VENDOR_TYPES[$this->vendor_type] ?? ucfirst(str_replace('_', ' ', (string) $this->vendor_type)));
    }

    public function averageHygieneRating(): ?float
    {
        if (array_key_exists('reviews_avg_hygiene_rating', $this->attributes)) {
            $avg = $this->attributes['reviews_avg_hygiene_rating'];

            return $avg !== null ? round((float) $avg, 1) : null;
        }

        $avg = $this->reviews()->avg('hygiene_rating');

        return $avg !== null ? round((float) $avg, 1) : null;
    }

    public function averageSafetyRating(): ?float
    {
        if (array_key_exists('reviews_avg_safety_rating', $this->attributes)) {
            $avg = $this->attributes['reviews_avg_safety_rating'];

            return $avg !== null ? round((float) $avg, 1) : null;
        }

        $avg = $this->reviews()->avg('safety_rating');

        return $avg !== null ? round((float) $avg, 1) : null;
    }
}
