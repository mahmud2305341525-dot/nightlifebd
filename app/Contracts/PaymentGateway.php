<?php

namespace App\Contracts;

use App\Models\EventBooking;
use App\Models\EventVendorBooth;
use Illuminate\Http\Request;

interface PaymentGateway
{
    public function createPending(EventBooking $booking): array;

    public function createPendingBooth(EventVendorBooth $booth): array;

    public function handleWebhook(Request $request): array;
}
