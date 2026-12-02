<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Trip;
use App\Services\AlertService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckStaleTrips extends Command
{
    protected $signature = 'trips:check-stale';

    protected $description = 'Alert emergency contacts when an active live trip has had no location updates for 15+ minutes or has stalled past its expected duration';

    public function handle(AlertService $alerts): int
    {
        $cutoff = now()->subMinutes(15);
        $count = 0;

        Trip::with('user.emergencyContacts')
            ->whereNull('ended_at')
            ->whereNull('stale_alerted_at')
            ->where(function ($q) use ($cutoff) {
                $q->where(function ($sub) use ($cutoff) {
                    $sub->whereNotNull('last_ping_at')->where('last_ping_at', '<=', $cutoff);
                })->orWhere(function ($sub) use ($cutoff) {
                    $sub->whereNull('last_ping_at')->where('created_at', '<=', $cutoff);
                })->orWhere('expires_at', '<=', now());
            })
            ->chunkById(100, function ($staleTrips) use ($alerts, &$count) {
                foreach ($staleTrips as $trip) {
                    $user = $trip->user;
                    if (! $user || $user->emergencyContacts->isEmpty()) {
                        continue;
                    }

                    // Atomic claim prevents duplicate alerts under concurrent/overlapping scheduler runs.
                    $claimed = Trip::whereKey($trip->id)
                        ->whereNull('ended_at')
                        ->whereNull('stale_alerted_at')
                        ->update(['stale_alerted_at' => now(), 'low_confidence' => true]);

                    if ($claimed !== 1) {
                        continue;
                    }

                    try {
                        $trackLink = route('track.show', $trip->token);
                        $lastCoords = ($trip->last_lat && $trip->last_lng)
                            ? "near {$trip->last_lat}, {$trip->last_lng}"
                            : 'initial departure point';

                        $msg = "NightLifeBD Safety Alert: {$user->name}'s active live trip"
                            .($trip->destination ? " to {$trip->destination}" : '')
                            ." has stopped sending location updates for over 15 minutes (last seen {$lastCoords})."
                            ." View live tracking: {$trackLink}."
                            .' Please call them to ensure their safety. In an emergency dial 999.';

                        $sent = $alerts->notifyContacts($user, 'NightLifeBD live trip safety alert', $msg);

                        $delivery = $sent['delivery'] ?? [];
                        $failed = (int) (($delivery['telegram']['failed'] ?? 0) + ($delivery['email']['failed'] ?? 0) + ($delivery['sms']['failed'] ?? 0));
                        $confirmed = (int) (($delivery['telegram']['confirmed'] ?? 0) + ($delivery['email']['confirmed'] ?? 0) + ($delivery['sms']['confirmed'] ?? 0));

                        if ($failed > 0 && $confirmed === 0) {
                            Trip::whereKey($trip->id)->update(['stale_alerted_at' => null]);
                            Log::warning('CheckStaleTrips delivery failed across all channels; claim released for retry', [
                                'trip_id' => $trip->id,
                            ]);

                            continue;
                        }

                        AuditLog::record($user->id, 'trip.stale_alerted', [
                            'trip_id' => $trip->id,
                            'contacts' => $sent['contacts'],
                            'email' => $sent['email'],
                            'telegram' => $sent['telegram'],
                            'is_simulation' => $sent['is_simulation'],
                        ]);

                        $this->line("Sent stale trip safety alert to contacts of {$user->name} (#{$user->id})");
                        $count++;
                    } catch (\Throwable $e) {
                        Trip::whereKey($trip->id)->update(['stale_alerted_at' => null]);
                        Log::warning('CheckStaleTrips exception; claim released for retry', [
                            'trip_id' => $trip->id,
                            'exception' => class_basename($e),
                        ]);
                    }
                }
            });

        $this->info("{$count} stale live trip(s) alerted.");

        return self::SUCCESS;
    }
}
