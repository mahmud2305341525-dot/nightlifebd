<?php

namespace App\Console\Commands;

use App\Models\EventBooking;
use App\Services\PaymentStateService;
use Illuminate\Console\Command;

class ExpirePaymentBookings extends Command
{
    protected $signature = 'payments:expire';

    protected $description = 'Cancel pending payment bookings and release held seats';

    public function handle(PaymentStateService $states): int
    {
        $count = 0;
        EventBooking::where('status', 'pending_payment')
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<=', now())
            ->chunkById(100, function ($bookings) use (&$count, $states) {
                foreach ($bookings as $booking) {
                    if ($states->expirePendingBooking($booking)) {
                        $count++;
                    }
                }
            });

        $this->info("{$count} payment booking(s) expired.");

        return self::SUCCESS;
    }
}
