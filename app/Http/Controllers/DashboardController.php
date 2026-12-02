<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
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

        return view('dashboard', [
            'bucket' => $bucket,
            'reports' => $user->reports()->latest()->limit(5)->get(['id', 'body', 'status', 'created_at']),
            'contactCount' => $user->emergencyContacts()->count(),
            'activeTrip' => $user->trips()->whereNull('ended_at')->where('expires_at', '>', now())->latest()->first(['id', 'token', 'expires_at']),
            'timer' => $user->safetyTimers()->whereNull('confirmed_at')->whereNull('alerted_at')->orderBy('due_at')->first(['id', 'due_at']),
            'cautionVenues' => $cautionVenues,
            'featuredEvents' => $featuredEvents,
        ]);
    }
}
