<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\NewsIncident;
use App\Services\LiveEnvironmentService;
use App\Services\MrtScheduleService;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, LiveEnvironmentService $environment, MrtScheduleService $mrt)
    {
        $user = $request->user();
        $bucket = TimeBucket::current();

        $cautionVenues = PublicCatalogCache::cautionVenues($bucket);

        $featuredEvents = Event::published()
            ->upcoming()
            ->with(['venue.scores', 'ticketTiers'])
            ->orderBy('starts_at')
            ->limit(2)
            ->get();

        $newsAdvisories = NewsIncident::active()
            ->whereNotNull('published_at')
            ->latest('published_at')
            ->limit(5)
            ->get(['id', 'title', 'source_name', 'source_url', 'published_at', 'summary', 'category', 'severity', 'area_name']);

        return view('dashboard', [
            'bucket' => $bucket,
            'reports' => $user->reports()->latest()->limit(5)->get(['id', 'body', 'status', 'created_at']),
            'contactCount' => $user->emergencyContacts()->count(),
            'activeTrip' => $user->trips()->whereNull('ended_at')->where('expires_at', '>', now())->latest()->first(['id', 'token', 'expires_at']),
            'timer' => $user->safetyTimers()->whereNull('confirmed_at')->whereNull('alerted_at')->orderBy('due_at')->first(['id', 'due_at']),
            'cautionVenues' => $cautionVenues,
            'featuredEvents' => $featuredEvents,
            'liveEnvironment' => $environment->dhakaSnapshot(),
            'mrt' => $mrt->status(),
            'newsAdvisories' => $newsAdvisories,
        ]);
    }
}
