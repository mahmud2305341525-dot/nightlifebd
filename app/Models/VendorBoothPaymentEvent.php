<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorBoothPaymentEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payload' => 'array',
        ];
    }

    public function booth(): BelongsTo
    {
        return $this->belongsTo(EventVendorBooth::class, 'event_vendor_booth_id');
    }
}
