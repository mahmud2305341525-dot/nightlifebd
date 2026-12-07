<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Contracts\SmsChannel;
use App\Models\DarkSpot;
use App\Models\Event;
use App\Models\Report;
use App\Models\SafeHaven;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueScore;
use App\Services\HttpSmsChannel;
use App\Services\MockPaymentGateway;
use App\Services\NonePaymentGateway;
use App\Support\PublicCatalogCache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SmsChannel::class, HttpSmsChannel::class);
        $this->app->bind(PaymentGateway::class, function ($app) {
            $driver = config('nightlife.payments_driver', 'none');

            return $driver === 'mock' && config('nightlife.demo_enabled') && ! $app->isProduction()
                ? $app->make(MockPaymentGateway::class)
                : new NonePaymentGateway;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! app()->isProduction());

        Password::defaults(function () {
            $rule = Password::min(8)
                ->letters()
                ->mixedCase()
                ->numbers()
                ->symbols();

            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });

        RateLimiter::for('trip-ping', function (Request $request) {
            $tripParam = $request->route('trip');
            $tripKey = is_object($tripParam) ? (string) $tripParam->getKey() : (string) $tripParam;
            $userKey = (string) ($request->user()?->id ?: $request->ip());

            return [
                Limit::perMinute(12)->by('trip-ping:trip:'.$userKey.'|'.$tripKey),
                Limit::perMinute(30)->by('trip-ping:user:'.$userKey),
            ];
        });

        RateLimiter::for('trip-pin', function (Request $request) {
            $tripParam = $request->route('trip');
            $tripKey = is_object($tripParam) ? (string) $tripParam->getKey() : (string) $tripParam;

            return Limit::perMinute(10)->by($tripKey.'|'.$request->ip());
        });

        RateLimiter::for('payment-webhook', function (Request $request) {
            return Limit::perMinute(60)->by('payment-webhook:'.$request->ip());
        });

        RateLimiter::for('telegram-webhook', function (Request $request) {
            return Limit::perMinute(120)->by('telegram-webhook:'.$request->ip());
        });

        RateLimiter::for('vendor-register', function (Request $request) {
            return Limit::perMinute(10)->by('vendor-register:'.$request->ip());
        });

        RateLimiter::for('emergency-data', function (Request $request) {
            $userKey = (string) ($request->user()?->id ?: $request->ip());

            return Limit::perMinute(60)->by('emergency-data:'.$userKey.'|'.$request->ip());
        });

        RateLimiter::for('timer-action', function (Request $request) {
            $userKey = (string) ($request->user()?->id ?: $request->ip());

            return Limit::perMinute(30)->by('timer-action:'.$userKey.'|'.$request->ip());
        });

        $invalidateVenues = fn () => DB::afterCommit(fn () => PublicCatalogCache::forgetVenues());
        Venue::saved($invalidateVenues);
        Venue::deleted($invalidateVenues);
        VenueScore::saved($invalidateVenues);
        VenueScore::deleted($invalidateVenues);

        $invalidateEvents = fn () => DB::afterCommit(fn () => PublicCatalogCache::forgetEvents());
        Event::saved($invalidateEvents);
        Event::deleted($invalidateEvents);

        $invalidateReports = fn () => DB::afterCommit(fn () => PublicCatalogCache::forgetReports());
        Report::saved($invalidateReports);
        Report::deleted($invalidateReports);
        DarkSpot::saved($invalidateReports);
        DarkSpot::deleted($invalidateReports);

        $invalidateHavens = fn () => DB::afterCommit(fn () => PublicCatalogCache::forgetHavens());
        SafeHaven::saved($invalidateHavens);
        SafeHaven::deleted($invalidateHavens);

        $invalidateUsers = fn () => DB::afterCommit(fn () => PublicCatalogCache::forgetReports());
        User::created($invalidateUsers);
        User::deleted($invalidateUsers);
    }
}
