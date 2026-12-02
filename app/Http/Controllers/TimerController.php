<?php

namespace App\Http\Controllers;

use App\Models\SafetyTimer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TimerController extends Controller
{
    public function index(Request $request)
    {
        return view('timer.index', [
            'timers' => $request->user()->safetyTimers()->latest()->limit(8)->get(),
            'hasContacts' => $request->user()->emergencyContacts()->exists(),
        ]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'due_at' => ['required', 'date', 'after:now'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);

        $maxActive = (int) config('nightlife.max_active_timers', 1);

        $created = DB::transaction(function () use ($request, $d, $maxActive) {
            // Lock parent user row so concurrent requests cannot race when no active timer exists.
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            $activeRunning = $user->safetyTimers()
                ->whereNull('confirmed_at')
                ->where('due_at', '>', now())
                ->count();

            if ($activeRunning >= $maxActive) {
                return false;
            }

            $user->safetyTimers()->create([
                'due_at' => Carbon::parse($d['due_at']),
                'note' => $d['note'] ?? null,
            ]);

            return true;
        }, 3);

        if (! $created) {
            return back()->withInput()->withErrors([
                'due_at' => __('You already have an active safety timer running. Please confirm or cancel it before starting a new one.'),
            ]);
        }

        return back()->with('status', __('Safety timer started. If you do not confirm in time, your contacts are alerted.'));
    }

    public function confirm(Request $request, SafetyTimer $timer)
    {
        abort_unless($timer->user_id === $request->user()->id, 403);

        DB::transaction(function () use ($timer) {
            $locked = SafetyTimer::whereKey($timer->id)->lockForUpdate()->firstOrFail();
            if ($locked->confirmed_at === null) {
                $locked->update(['confirmed_at' => now()]);
            }
        }, 3);

        return back()->with('status', __('Glad you are safe! Timer cancelled.'));
    }

    public function destroy(Request $request, SafetyTimer $timer)
    {
        abort_unless($timer->user_id === $request->user()->id, 403);
        $timer->delete();

        return back();
    }
}
