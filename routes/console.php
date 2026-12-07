<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('safety:recalculate')->daily()->withoutOverlapping(120);
Schedule::command('safety:check-timers')->everyMinute()->withoutOverlapping(5);
Schedule::command('trips:check-stale')->everyMinute()->withoutOverlapping(5);
Schedule::command('trips:purge')->hourly()->withoutOverlapping(30);
Schedule::command('events:notify-upcoming')->dailyAt('18:00')->withoutOverlapping(120);
Schedule::command('nightlife:scheduler-heartbeat')->everyMinute()->withoutOverlapping(2);
Schedule::command('havens:import')
    ->weekly()
    ->withoutOverlapping(180);
Schedule::command('venues:import --transit')
    ->weekly()
    ->when(fn () => (bool) config('nightlife.osm_auto_sync_enabled', false))
    ->withoutOverlapping(180);
Schedule::command('incidents:fetch-news')
    ->hourly()
    ->when(fn () => (bool) config('nightlife.live_news_enabled', false))
    ->withoutOverlapping(30);
Schedule::command('payments:expire')->everyMinute()->withoutOverlapping(5);
Schedule::command('vendors:expire-live')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('nightlife:prune-retention')->daily()->withoutOverlapping(120);
