<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\SafetyTimer;
use App\Services\AlertService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckSafetyTimers extends Command
{
    protected $signature = 'safety:check-timers';

    protected $description = 'Alert emergency contacts when a safety timer expired without confirmation (dead-man switch)';

    public function handle(AlertService $alerts): int
    {
        $processed = 0;

        SafetyTimer::with('user.emergencyContacts')
            ->whereNull('confirmed_at')
            ->whereNull('alerted_at')
            ->where('due_at', '<=', now())
            ->chunkById(100, function ($timers) use ($alerts, &$processed) {
                foreach ($timers as $t) {
                    if (! $t->user) {
                        continue;
                    }

                    // Atomic claim prevents duplicate alerts under concurrent/overlapping cron runs.
                    $claimed = SafetyTimer::whereKey($t->id)
                        ->whereNull('confirmed_at')
                        ->whereNull('alerted_at')
                        ->update(['alerted_at' => now()]);

                    if ($claimed !== 1) {
                        continue;
                    }

                    try {
                        $msg = "{$t->user->name} set a safety timer for ".$t->due_at->format('h:i A').' and has not confirmed they are safe.'
                            .($t->note ? " Note: {$t->note}." : '')
                            .' Please call them now. In an emergency dial 999.';
                        $sent = $alerts->notifyContacts($t->user, 'NightLifeBD safety alert', $msg);

                        $delivery = $sent['delivery'] ?? [];
                        $failed = (int) (($delivery['telegram']['failed'] ?? 0) + ($delivery['email']['failed'] ?? 0) + ($delivery['sms']['failed'] ?? 0));
                        $confirmed = (int) (($delivery['telegram']['confirmed'] ?? 0) + ($delivery['email']['confirmed'] ?? 0) + ($delivery['sms']['confirmed'] ?? 0));

                        if ($failed > 0 && $confirmed === 0) {
                            // Release claim when every configured delivery channel failed so the next tick retries cleanly.
                            SafetyTimer::whereKey($t->id)->whereNull('confirmed_at')->update(['alerted_at' => null]);
                            Log::warning('SafetyTimer alert delivery failed across all channels; claim released for retry', [
                                'timer_id' => $t->id,
                            ]);

                            continue;
                        }

                        AuditLog::record($t->user_id, 'timer.alert', [
                            'timer_id' => $t->id,
                            'contacts' => $sent['contacts'],
                            'email' => $sent['email'],
                            'telegram' => $sent['telegram'],
                            'is_simulation' => $sent['is_simulation'],
                        ]);
                        $this->line("Alerted contacts of user #{$t->user_id}");
                        $processed++;
                    } catch (\Throwable $e) {
                        SafetyTimer::whereKey($t->id)->whereNull('confirmed_at')->update(['alerted_at' => null]);
                        Log::warning('SafetyTimer alert dispatch exception; claim released for retry', [
                            'timer_id' => $t->id,
                            'exception' => class_basename($e),
                        ]);
                    }
                }
            });

        $this->info($processed.' timer(s) processed.');

        return self::SUCCESS;
    }
}
