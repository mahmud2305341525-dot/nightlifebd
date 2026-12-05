<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('safety:recalculate')->daily()->withoutOverlapping();
Schedule::command('safety:check-timers')->everyMinute()->withoutOverlapping();
Schedule::command('trips:check-stale')->everyMinute()->withoutOverlapping();
Schedule::command('trips:purge')->hourly()->withoutOverlapping();
Schedule::command('events:notify-upcoming')->dailyAt('18:00')->withoutOverlapping();
Schedule::command('nightlife:scheduler-heartbeat')->everyMinute();
Schedule::command('havens:import')
    ->weekly()
    ->withoutOverlapping();
Schedule::command('venues:import --transit')
    ->weekly()
    ->when(fn () => (bool) config('nightlife.osm_auto_sync_enabled', false))
    ->withoutOverlapping();
Schedule::command('incidents:fetch-news')
    ->hourly()
    ->when(fn () => (bool) config('nightlife.live_news_enabled', false))
    ->withoutOverlapping();
Schedule::command('payments:expire')->everyMinute()->withoutOverlapping();
Schedule::command('vendors:expire-live')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('nightlife:prune-retention')->daily()->withoutOverlapping();
