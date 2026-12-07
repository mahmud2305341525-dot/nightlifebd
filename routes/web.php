<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\DarkSpotController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataPrivacyController;
use App\Http\Controllers\DemoSimulatorController;
use App\Http\Controllers\EmergencyContactController;
use App\Http\Controllers\EventBookingController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventNotificationController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HeatmapController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Partner;
use App\Http\Controllers\PlannerController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportAppealController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportFlagController;
use App\Http\Controllers\ReportPhotoController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\SafetyController;
use App\Http\Controllers\TakedownRequestController;
use App\Http\Controllers\TimerController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\Vendor;
use App\Http\Controllers\VendorDirectoryController;
use App\Http\Controllers\VendorPickupController;
use App\Http\Controllers\VendorQrController;
use App\Http\Controllers\VenueClaimController;
use App\Http\Controllers\VenueController;
use App\Http\Middleware\EnsureDemoMode;
use App\Http\Middleware\SetLocale;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/* ---------- public ---------- */
Route::get('/health/live', [HealthController::class, 'live'])->name('health.live');
Route::get('/health', HealthController::class)->name('health');
Route::view('/', 'welcome')->name('home');
Route::get('/lang/{locale}', LocaleController::class)->name('lang');
Route::view('/offline', 'offline')->name('offline');
Route::view('/how-it-works', 'how-it-works')->name('how-it-works');
Route::get('/legal/takedown', [TakedownRequestController::class, 'create'])->name('legal.takedown');
Route::post('/legal/takedown', [TakedownRequestController::class, 'store'])->middleware('turnstile')->name('legal.takedown.store');
Route::post('/webhooks/telegram', [EmergencyContactController::class, 'telegramWebhook'])->middleware('throttle:telegram-webhook')->name('webhooks.telegram');
Route::post('/webhooks/payments/mock', [EventBookingController::class, 'mockWebhook'])->middleware('throttle:payment-webhook')->name('payments.mock.webhook');

Route::get('/venues', [VenueController::class, 'index'])->name('venues.index');
Route::get('/venues/{venue}', [VenueController::class, 'show'])->whereNumber('venue')->name('venues.show');
Route::post('/venues/{venue}/claim', [VenueClaimController::class, 'store'])->middleware(['auth', 'not_banned', 'not_vendor'])->whereNumber('venue')->name('venues.claim');

Route::get('/vendors', [VendorDirectoryController::class, 'index'])->name('vendors.index');
Route::get('/vendors/{vendor}', [VendorDirectoryController::class, 'show'])->whereNumber('vendor')->name('vendors.show');
Route::get('/vendors/{vendor}/bangla-qr', [VendorQrController::class, 'show'])->whereNumber('vendor')->name('vendors.qr');
Route::post('/vendors/{vendor}/reviews', [VendorDirectoryController::class, 'storeReview'])->middleware(['auth', 'not_banned', 'not_vendor'])->whereNumber('vendor')->name('vendors.reviews.store');
Route::post('/vendors/deals/{deal}/claim', [VendorDirectoryController::class, 'claimDeal'])->middleware(['auth', 'not_banned', 'not_vendor', 'throttle:20,1'])->whereNumber('deal')->name('vendors.deals.claim');
Route::post('/vendors/{vendor}/pickup', [VendorPickupController::class, 'store'])->middleware(['auth', 'verified', 'not_banned', 'not_vendor', 'throttle:20,1'])->whereNumber('vendor')->name('vendors.pickup.store');

Route::get('/events', [EventController::class, 'index'])->name('events.index');
Route::get('/events/{event:slug}', [EventController::class, 'show'])->name('events.show');

Route::middleware('not_vendor')->group(function () {
    Route::get('/route', [RouteController::class, 'index'])->name('route.index');
    Route::post('/route/compute', [RouteController::class, 'compute'])->middleware('throttle:20,1')->name('route.compute');
    Route::post('/route/geocode-assist', [RouteController::class, 'geocodeAssist'])->middleware('throttle:10,1,route-geocode')->name('route.geocode');
});
Route::withoutMiddleware([
    StartSession::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    SetLocale::class,
])->group(function () {
    Route::get('/api/traffic/tiles/{z}/{x}/{y}.png', [RouteController::class, 'trafficTile'])
        ->whereNumber(['z', 'x', 'y'])
        ->middleware('throttle:240,1')
        ->name('api.traffic.tile');

    Route::get('/api/map-tiles/{layer}/{style}/{z}/{x}/{y}.png', [RouteController::class, 'mapTile'])
        ->whereIn('layer', ['basic', 'hybrid', 'labels'])
        ->whereIn('style', ['main', 'night'])
        ->whereNumber(['z', 'x', 'y'])
        ->middleware('throttle:240,1')
        ->name('api.map.tile');
});

Route::get('/heatmap', [HeatmapController::class, 'index'])->name('heatmap.index');
Route::get('/api/heat', [HeatmapController::class, 'data'])->middleware('throttle:60,1')->name('api.heat');
Route::get('/api/heat/inspect', [HeatmapController::class, 'inspect'])->middleware('throttle:60,1')->name('api.heat.inspect');
Route::get('/api/feed', [HeatmapController::class, 'feed'])->middleware('throttle:60,1')->name('api.feed');

Route::middleware('not_vendor')->group(function () {
    Route::get('/near-me', [SafetyController::class, 'nearMe'])->name('near-me');
    Route::get('/api/nearest', [SafetyController::class, 'nearest'])->middleware('throttle:60,1')->name('api.nearest');
    Route::get('/api/nearest-vendors', [SafetyController::class, 'nearestVendors'])->middleware('throttle:60,1')->name('api.nearest-vendors');

    Route::get('/planner', [PlannerController::class, 'index'])->name('planner.index');
    Route::post('/planner', [PlannerController::class, 'generate'])->middleware('throttle:10,1,planner-generate')->name('planner.generate');
});

// secure incident photo delivery endpoint
Route::get('/reports/photos/{photo}/{variant?}', [ReportPhotoController::class, 'show'])
    ->where('variant', 'thumb|full')
    ->name('reports.photos.show');

// live trip link that a contact opens (secret 40-character token, expires automatically)
Route::get('/track/{trip:token}', [TripController::class, 'track'])->middleware('throttle:60,1')->name('track.show');
Route::post('/track/{trip:token}/pin', [TripController::class, 'verifyPin'])->middleware('throttle:trip-pin')->name('track.pin');
Route::get('/track/{trip:token}/data', [TripController::class, 'trackData'])->middleware('throttle:60,1')->name('track.data');

/* ---------- signed-in regular users (isolated from vendor role) ---------- */
Route::middleware(['auth', 'not_banned', 'not_vendor'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->middleware('verified')->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/profile/export', [DataPrivacyController::class, 'export'])->middleware('throttle:10,1,profile-export')->name('profile.export');
    Route::post('/profile/export', [DataPrivacyController::class, 'export'])->middleware('throttle:10,1,profile-export')->name('profile.export.confirmed');

    Route::post('/age-confirm', [VenueController::class, 'confirmAge'])->name('age.confirm');
    Route::post('/venues/{venue}/favorite', [VenueController::class, 'toggleFavorite'])->whereNumber('venue')->name('venues.favorite');

    Route::get('/contacts', [EmergencyContactController::class, 'index'])->name('contacts.index');
    Route::post('/contacts', [EmergencyContactController::class, 'store'])->middleware(['verified', 'turnstile'])->name('contacts.store');
    Route::post('/contacts/{contact}/telegram-link', [EmergencyContactController::class, 'telegramLink'])->whereNumber('contact')->name('contacts.telegram-link');
    Route::delete('/contacts/{contact}', [EmergencyContactController::class, 'destroy'])->name('contacts.destroy');

    Route::get('/reports/create', [ReportController::class, 'create'])->name('reports.create');
    Route::post('/reports', [ReportController::class, 'store'])->middleware(['throttle:10,1,reports-store', 'verified', 'turnstile'])->name('reports.store');
    Route::get('/my-reports', [ReportController::class, 'mine'])->name('reports.mine');
    Route::get('/reports/{report}/edit', [ReportController::class, 'edit'])->whereNumber('report')->name('reports.edit');
    Route::put('/reports/{report}', [ReportController::class, 'update'])->whereNumber('report')->name('reports.update');
    Route::delete('/reports/{report}', [ReportController::class, 'destroy'])->whereNumber('report')->name('reports.destroy');
    Route::post('/reports/{report}/flag', [ReportFlagController::class, 'store'])->middleware(['verified', 'turnstile'])->whereNumber('report')->name('reports.flag');
    Route::post('/reports/{report}/appeal', [ReportAppealController::class, 'store'])->middleware(['verified', 'turnstile'])->whereNumber('report')->name('reports.appeal');
    Route::post('/dark-spots', [DarkSpotController::class, 'store'])->middleware('throttle:10,1,dark-spots-store')->name('dark-spots.store');

    Route::get('/sos', [SafetyController::class, 'sosPage'])->name('sos.index');
    Route::post('/sos', [SafetyController::class, 'sos'])->middleware('throttle:6,1')->name('sos.trigger');
    Route::get('/api/emergency-data', [SafetyController::class, 'emergencyData'])->middleware('throttle:emergency-data')->name('api.emergency');

    Route::get('/trips', [TripController::class, 'index'])->name('trips.index');
    Route::post('/trips', [TripController::class, 'store'])->middleware('throttle:10,1,trips-store')->name('trips.store');
    Route::get('/trips/{trip:token}', [TripController::class, 'show'])->name('trips.show');
    Route::post('/trips/{trip:token}/ping', [TripController::class, 'ping'])->middleware('throttle:trip-ping')->name('trips.ping');
    Route::post('/trips/{trip:token}/end', [TripController::class, 'end'])->name('trips.end');

    Route::get('/timer', [TimerController::class, 'index'])->name('timer.index');
    Route::post('/timer', [TimerController::class, 'store'])->middleware('throttle:10,1,timer-store')->name('timer.store');
    Route::post('/timer/{timer}/confirm', [TimerController::class, 'confirm'])->middleware('throttle:timer-action')->name('timer.confirm');
    Route::delete('/timer/{timer}', [TimerController::class, 'destroy'])->middleware('throttle:timer-action')->name('timer.destroy');

    Route::view('/fake-call', 'fakecall')->name('fakecall');

    /* Events & Bookings */
    Route::post('/events/{event}/book', [EventBookingController::class, 'store'])->whereNumber('event')->middleware('throttle:15,1')->name('events.book');
    Route::get('/events/passes/{reference}', [EventBookingController::class, 'show'])->name('events.bookings.show');
    Route::get('/my-bookings', [EventBookingController::class, 'mine'])->name('events.bookings.mine');
    Route::post('/events/bookings/{booking}/cancel', [EventBookingController::class, 'cancel'])->middleware('throttle:15,1')->name('events.bookings.cancel');
    Route::get('/notifications/events', [EventNotificationController::class, 'index'])->name('events.notifications');
    Route::get('/api/notifications/unread-count', [EventNotificationController::class, 'unreadCount'])->name('api.notifications.unread');

    /* Quick Pickup Queue Tokens (regular user-only, verified) */
    Route::middleware('verified')->group(function () {
        Route::get('/my-pickups', [VendorPickupController::class, 'index'])->name('pickups.index');
        Route::get('/my-pickups/live', [VendorPickupController::class, 'live'])->name('pickups.live');
        Route::patch('/my-pickups/{order}/cancel', [VendorPickupController::class, 'cancel'])->whereNumber('order')->name('pickups.cancel');
    });
});

/* ---------- street & pop-up vendor portal (isolated from consumer routes) ---------- */
Route::prefix('vendor')->name('vendor.')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/register', [Vendor\VendorAuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [Vendor\VendorAuthController::class, 'register'])->middleware(['turnstile', 'throttle:vendor-register'])->name('register.store');
        Route::get('/login', [Vendor\VendorAuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [Vendor\VendorAuthController::class, 'login'])->name('login.store');
    });

    Route::post('/logout', [Vendor\VendorAuthController::class, 'logout'])->middleware('auth')->name('logout');
    Route::get('/status', [Vendor\VendorAuthController::class, 'status'])->middleware(['auth', 'not_banned', 'role:vendor'])->name('status');

    Route::middleware(['auth', 'not_banned', 'role:vendor'])->prefix('privacy')->name('privacy.')->group(function () {
        Route::get('/export', [DataPrivacyController::class, 'export'])->middleware('throttle:10,1,profile-export')->name('export');
        Route::post('/export', [DataPrivacyController::class, 'export'])->middleware('throttle:10,1,profile-export')->name('export.confirmed');
        Route::delete('/account', [Vendor\ProfileController::class, 'destroyAccount'])->name('destroy');
    });

    Route::middleware(['auth', 'not_banned', 'role:vendor', 'vendor_approved', 'verified'])->group(function () {
        Route::get('/dashboard', [Vendor\DashboardController::class, 'index'])->name('dashboard');
        Route::get('/live', [Vendor\DashboardController::class, 'live'])->name('live');
        Route::post('/live/start', [Vendor\DashboardController::class, 'startLive'])->name('live.start');
        Route::patch('/live/status', [Vendor\DashboardController::class, 'updateLiveStatus'])->name('live.status');
        Route::post('/live/stop', [Vendor\DashboardController::class, 'stopLive'])->name('live.stop');
        Route::get('/counter-kit', [Vendor\DashboardController::class, 'counterKit'])->name('counter-kit');

        Route::get('/orders', [Vendor\PickupOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/live', [Vendor\PickupOrderController::class, 'live'])->name('orders.live');
        Route::patch('/orders/{order}/status', [Vendor\PickupOrderController::class, 'updateStatus'])->whereNumber('order')->name('orders.status');

        Route::get('/menu', [Vendor\MenuController::class, 'index'])->name('menu.index');
        Route::post('/menu', [Vendor\MenuController::class, 'store'])->name('menu.store');
        Route::put('/menu/{item}', [Vendor\MenuController::class, 'update'])->whereNumber('item')->name('menu.update');
        Route::patch('/menu/{item}/toggle', [Vendor\MenuController::class, 'toggle'])->whereNumber('item')->name('menu.toggle');
        Route::delete('/menu/{item}', [Vendor\MenuController::class, 'destroy'])->whereNumber('item')->name('menu.destroy');

        Route::get('/deals', [Vendor\DealController::class, 'index'])->name('deals.index');
        Route::post('/deals', [Vendor\DealController::class, 'store'])->name('deals.store');
        Route::patch('/deals/{deal}/toggle', [Vendor\DealController::class, 'toggle'])->whereNumber('deal')->name('deals.toggle');
        Route::post('/deals/redeem', [Vendor\DealController::class, 'redeem'])->name('deals.redeem');

        Route::get('/events', [Vendor\EventBoothController::class, 'index'])->name('events.index');
        Route::post('/events/{event}/apply', [Vendor\EventBoothController::class, 'apply'])->whereNumber('event')->name('events.apply');
        Route::post('/booths/{booth}/pay', [Vendor\EventBoothController::class, 'pay'])->whereNumber('booth')->name('booths.pay');
        Route::get('/booths/{booth}/pass', [Vendor\EventBoothController::class, 'pass'])->whereNumber('booth')->name('booths.pass');

        Route::get('/feedback', [Vendor\DashboardController::class, 'feedback'])->name('feedback');

        Route::get('/profile', [Vendor\ProfileController::class, 'edit'])->name('profile.edit');
        Route::patch('/profile', [Vendor\ProfileController::class, 'updateProfile'])->name('profile.update');
        Route::put('/profile/password', [Vendor\ProfileController::class, 'updatePassword'])->name('password.update');
    });
});

/* ---------- venue partners ---------- */
Route::middleware(['auth', 'not_banned', 'verified', 'partner_approved', 'role:venue_partner|super_admin'])->prefix('partner')->name('partner.')->group(function () {
    Route::get('/dashboard', [Partner\DashboardController::class, 'index'])->name('dashboard');
    Route::get('/venues', [Partner\VenueController::class, 'index'])->name('venues.index');
    Route::get('/venues/create', [Partner\VenueController::class, 'create'])->name('venues.create');
    Route::post('/venues', [Partner\VenueController::class, 'store'])->name('venues.store');
    Route::get('/venues/{venue}/edit', [Partner\VenueController::class, 'edit'])->name('venues.edit');
    Route::put('/venues/{venue}', [Partner\VenueController::class, 'update'])->name('venues.update');
    Route::post('/venues/{venue}/coach', [Partner\VenueController::class, 'coach'])->name('venues.coach');

    Route::get('/responses', [Partner\ReportResponseController::class, 'index'])->name('responses.index');
    Route::post('/reports/{report}/responses', [Partner\ReportResponseController::class, 'store'])->whereNumber('report')->name('responses.store');
});

Route::middleware(['auth', 'not_banned', 'verified', 'partner_approved', 'role:venue_partner|event_organizer|super_admin'])->prefix('partner/events')->name('partner.events.')->group(function () {
    Route::get('/submit', [Partner\EventSubmissionController::class, 'create'])->name('create');
    Route::post('/submit', [Partner\EventSubmissionController::class, 'store'])->name('store');
});

/* ---------- moderators ---------- */
Route::middleware(['auth', 'not_banned', 'role:safety_admin|super_admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', Admin\DashboardController::class)->name('dashboard');
    Route::post('/live-data/sync', [Admin\LiveDataSyncController::class, 'sync'])->middleware('throttle:6,1')->name('live-data.sync');
    Route::get('/system-health', [HealthController::class, 'details'])->name('health.details');
    Route::get('/venues', [Admin\VenueModerationController::class, 'index'])->name('venues');
    Route::post('/venues/{venue}/approve', [Admin\VenueModerationController::class, 'approve'])->name('venues.approve');
    Route::post('/venues/{venue}/reject', [Admin\VenueModerationController::class, 'reject'])->name('venues.reject');
    Route::patch('/venues/{venue}', [Admin\VenueModerationController::class, 'update'])->name('venues.update');
    Route::delete('/venues/{venue}', [Admin\VenueModerationController::class, 'destroy'])->name('venues.destroy');
    Route::get('/venue-claims', [Admin\VenueClaimModerationController::class, 'index'])->name('venue-claims.index');
    Route::post('/venue-claims/{claim}/approve', [Admin\VenueClaimModerationController::class, 'approve'])->name('venue-claims.approve');
    Route::post('/venue-claims/{claim}/reject', [Admin\VenueClaimModerationController::class, 'reject'])->name('venue-claims.reject');

    Route::get('/owners', [Admin\OwnerManagementController::class, 'index'])->name('owners.index');
    Route::post('/owners/{user}/approve', [Admin\OwnerManagementController::class, 'approve'])->name('owners.approve');
    Route::post('/owners/{user}/reject', [Admin\OwnerManagementController::class, 'reject'])->name('owners.reject');
    Route::post('/owners/{user}/suspend', [Admin\OwnerManagementController::class, 'suspend'])->name('owners.suspend');

    Route::get('/vendors', [Admin\VendorModerationController::class, 'index'])->name('vendors.index');
    Route::post('/vendors/{vendor}/approve', [Admin\VendorModerationController::class, 'approve'])->whereNumber('vendor')->name('vendors.approve');
    Route::post('/vendors/{vendor}/reject', [Admin\VendorModerationController::class, 'reject'])->whereNumber('vendor')->name('vendors.reject');
    Route::post('/vendors/{vendor}/suspend', [Admin\VendorModerationController::class, 'suspend'])->whereNumber('vendor')->name('vendors.suspend');
    Route::post('/vendors/booths/{booth}/approve', [Admin\VendorModerationController::class, 'approveBooth'])->whereNumber('booth')->name('vendors.booths.approve');
    Route::post('/vendors/booths/{booth}/reject', [Admin\VendorModerationController::class, 'rejectBooth'])->whereNumber('booth')->name('vendors.booths.reject');
    Route::get('/takedowns', [Admin\TakedownModerationController::class, 'index'])->name('takedowns.index');
    Route::post('/takedowns/{requestRecord}/accept', [Admin\TakedownModerationController::class, 'accept'])->name('takedowns.accept');
    Route::post('/takedowns/{requestRecord}/reject', [Admin\TakedownModerationController::class, 'reject'])->name('takedowns.reject');
    Route::get('/appeals', [Admin\AppealModerationController::class, 'index'])->name('appeals.index');
    Route::post('/appeals/{appeal}/approve', [Admin\AppealModerationController::class, 'approve'])->name('appeals.approve');
    Route::post('/appeals/{appeal}/reject', [Admin\AppealModerationController::class, 'reject'])->name('appeals.reject');
    Route::get('/safe-havens', [Admin\SafeHavenController::class, 'index'])->name('safe-havens.index');
    Route::post('/safe-havens', [Admin\SafeHavenController::class, 'store'])->name('safe-havens.store');
    Route::patch('/safe-havens/{haven}', [Admin\SafeHavenController::class, 'update'])->name('safe-havens.update');
    Route::delete('/safe-havens/{haven}', [Admin\SafeHavenController::class, 'destroy'])->name('safe-havens.destroy');

    Route::get('/reports', [Admin\ReportModerationController::class, 'index'])->name('reports');
    Route::post('/reports/{report}/verify', [Admin\ReportModerationController::class, 'verify'])->name('reports.verify');
    Route::post('/reports/{report}/reject', [Admin\ReportModerationController::class, 'reject'])->name('reports.reject');
    Route::post('/reports/{report}/analyze', [Admin\ReportModerationController::class, 'analyze'])->name('reports.analyze');
    Route::post('/reports/photos/{photo}/publish', [Admin\ReportModerationController::class, 'publishPhoto'])->whereNumber('photo')->name('reports.photos.publish');
    Route::post('/reports/photos/{photo}/unpublish', [Admin\ReportModerationController::class, 'unpublishPhoto'])->whereNumber('photo')->name('reports.photos.unpublish');

    Route::post('/responses/{response}/approve', [Admin\ReportResponseModerationController::class, 'approve'])->name('responses.approve');
    Route::post('/responses/{response}/reject', [Admin\ReportResponseModerationController::class, 'reject'])->name('responses.reject');

    Route::get('/flags', [Admin\ReportFlagModerationController::class, 'index'])->name('flags.index');
    Route::post('/flags/{flag}/dismiss', [Admin\ReportFlagModerationController::class, 'dismiss'])->name('flags.dismiss');
    Route::post('/flags/{flag}/resolve', [Admin\ReportFlagModerationController::class, 'resolve'])->name('flags.resolve');

    Route::get('/evidence-assistant', [Admin\EvidenceAssistantController::class, 'index'])->name('evidence-assistant.index');
    Route::post('/evidence-assistant', [Admin\EvidenceAssistantController::class, 'store'])->name('evidence-assistant.store');
    Route::post('/evidence-assistant/{candidate}/approve', [Admin\EvidenceAssistantController::class, 'approve'])->name('evidence-assistant.approve');
    Route::post('/evidence-assistant/{candidate}/reject', [Admin\EvidenceAssistantController::class, 'reject'])->name('evidence-assistant.reject');

    /* Event Moderation & Scanner */
    Route::get('/events', [Admin\EventModerationController::class, 'index'])->name('events.index');
    Route::post('/events/{event}/approve', [Admin\EventModerationController::class, 'approve'])->name('events.approve');
    Route::post('/events/{event}/reject', [Admin\EventModerationController::class, 'reject'])->name('events.reject');
    Route::get('/events/create', [Admin\EventModerationController::class, 'create'])->name('events.create');
    Route::post('/events', [Admin\EventModerationController::class, 'store'])->name('events.store');
    Route::get('/events/scanner', [Admin\EventModerationController::class, 'scanner'])->name('events.scanner');
    Route::post('/events/check-in', [Admin\EventModerationController::class, 'verifyCheckIn'])->name('events.checkin');
    Route::patch('/events/{event}/booths', [Admin\EventModerationController::class, 'updateBoothSettings'])->whereNumber('event')->name('events.booths.update');
});
Route::middleware(['auth', 'not_banned', 'role:super_admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [Admin\UserController::class, 'index'])->name('users');
    Route::patch('/users/{user}', [Admin\UserController::class, 'update'])->name('users.update');
    Route::get('/audit-logs', [Admin\AuditLogController::class, 'index'])->name('audit-logs.index');
});

/* ---------- demo simulator (explicit configuration only) ---------- */
Route::middleware([EnsureDemoMode::class, 'auth', 'not_banned', 'throttle:30,1'])->prefix('demo')->name('demo.')->group(function () {
    Route::get('/', [DemoSimulatorController::class, 'index'])->name('index');
    Route::post('/switch/{role}', [DemoSimulatorController::class, 'switchUser'])->name('switch');
    Route::post('/incident', [DemoSimulatorController::class, 'simulateIncident'])->name('incident');
    Route::post('/timer', [DemoSimulatorController::class, 'simulateTimerAlert'])->name('timer');
    Route::post('/spam', [DemoSimulatorController::class, 'simulateSpam'])->name('spam');
    Route::post('/reset', [DemoSimulatorController::class, 'reset'])->name('reset');
});

require __DIR__.'/auth.php';
