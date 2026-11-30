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
            ->where('ends_at', '>=', now())
            ->where('status', '!=', 'cancelled')
            ->with('venue:id,name')
            ->withSum(['bookings as tickets_sold' => fn ($query) => $query->whereIn('status', ['confirmed', 'checked_in'])], 'quantity')
            ->orderBy('starts_at')
            ->limit(5)
            ->get();

        $bookings = EventBooking::whereHas('event', fn ($query) => $query->whereIn('venue_id', $venueIds));
        $ticketsSold = (clone $bookings)
            ->whereIn('status', ['confirmed', 'checked_in'])
            ->sum('quantity');
        $ticketRevenue = (float) (clone $bookings)
            ->whereIn('payment_status', ['paid', 'free'])
            ->whereIn('status', ['confirmed', 'checked_in'])
            ->sum('total_price');

        $pendingResponses = ReportResponse::whereIn('venue_id', $venueIds)->where('status', 'pending')->count();

        $myProfile = $request->user()->ownerProfile;
        $kpis = [
            'venues' => $venues->count(),
            'approved_venues' => $venues->where('status', 'approved')->count(),
            'pending_venues' => $venues->where('status', 'pending')->count(),
            'rejected_venues' => $venues->where('status', 'rejected')->count(),
            'average_rating' => $venues->avg(fn ($venue) => $venue->average_rating),
            'review_count' => $venues->sum('review_count'),
            'verified_incidents' => Report::whereIn('venue_id', $venueIds)->where('status', 'verified')->where('incident_time', '>=', now()->subDays(30))->count(),
            'responses_pending' => $pendingResponses,
            'favourites' => $venues->sum('favourites_count'),
            'upcoming_events' => Event::whereIn('venue_id', $venueIds)
                ->where('ends_at', '>=', now())
                ->where('status', '!=', 'cancelled')
                ->count(),
            'tickets_sold' => $ticketsSold,
            'ticket_revenue' => $ticketRevenue,
        ];

        return view('partner.dashboard', compact('venues', 'reports', 'events', 'myProfile', 'kpis', 'isSuperAdmin'));
    }
}
