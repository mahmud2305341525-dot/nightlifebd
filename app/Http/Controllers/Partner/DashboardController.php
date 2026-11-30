<?php

namespace App\Http\Controllers\Partner;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\Report;
use App\Models\ReportResponse;
use App\Models\Venue;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $isSuperAdmin = $request->user()->hasRole('super_admin');
        $venues = Venue::query()
            ->when(! $isSuperAdmin, fn ($query) => $query->where('owner_id', $request->user()->id))
            ->with(['scores', 'events.ticketTiers'])
            ->withCount(['favoritedBy as favourites_count'])
            ->withAvg(['reviews as average_rating'], 'rating')
            ->withCount(['reviews as review_count'])
            ->latest()
            ->get();
        $venueIds = $venues->pluck('id');

        $reports = Report::whereIn('venue_id', $venueIds)
            ->where('status', 'verified')
            ->latest()
            ->limit(10)
            ->get(['id', 'venue_id', 'category', 'severity', 'status', 'rating', 'incident_time', 'is_anonymous']);

        $events = Event::whereIn('venue_id', $venueIds)
            ->withCount(['bookings as tickets_sold' => fn ($query) => $query->where('status', '!=', 'cancelled')])
            ->latest('starts_at')
            ->limit(10)
            ->get();

        $ticketRevenue = (float) EventBooking::whereIn('event_id', $events->pluck('id'))
            ->where('payment_status', '!=', 'refunded')
            ->where('status', '!=', 'cancelled')
            ->sum('total_price');

        $responses = ReportResponse::whereIn('venue_id', $venueIds)->latest()->limit(20)->get();

        $myProfile = $request->user()->ownerProfile;
        $kpis = [
            'venues' => $venues->count(),
            'approved_venues' => $venues->where('status', 'approved')->count(),
            'pending_venues' => $venues->where('status', 'pending')->count(),
            'rejected_venues' => $venues->where('status', 'rejected')->count(),
            'average_rating' => $venues->avg(fn ($venue) => $venue->average_rating),
            'review_count' => $venues->sum('review_count'),
            'verified_incidents' => Report::whereIn('venue_id', $venueIds)->where('status', 'verified')->where('incident_time', '>=', now()->subDays(30))->count(),
            'responses_pending' => $responses->where('status', 'pending')->count(),
            'favourites' => $venues->sum('favourites_count'),
            'upcoming_events' => $events->where('ends_at', '>=', now())->count(),
            'tickets_sold' => $events->sum('tickets_sold'),
            'ticket_revenue' => $ticketRevenue,
        ];

        return view('partner.dashboard', compact('venues', 'reports', 'events', 'responses', 'myProfile', 'kpis', 'isSuperAdmin'));
    }
}
