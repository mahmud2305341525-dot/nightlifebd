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

        $eventIds = $venues->flatMap(fn ($v) => $v->events->pluck('id'))->unique()->values();
        $bookingStats = $eventIds->isNotEmpty()
            ? EventBooking::whereIn('event_id', $eventIds)
                ->selectRaw("
                    COALESCE(SUM(CASE WHEN status IN ('confirmed', 'checked_in') THEN quantity ELSE 0 END), 0) as tickets_sold,
                    COALESCE(SUM(CASE WHEN payment_status IN ('paid', 'free') AND status IN ('confirmed', 'checked_in') THEN total_price ELSE 0 END), 0) as ticket_revenue
                ")
                ->first()
            : null;
        $ticketsSold = (int) ($bookingStats->tickets_sold ?? 0);
        $ticketRevenue = (float) ($bookingStats->ticket_revenue ?? 0.0);

        $pendingResponses = ReportResponse::whereIn('venue_id', $venueIds)->where('status', 'pending')->count();

        $myProfile = $request->user()->ownerProfile;
        $upcomingEventCount = $venues->flatMap->events
            ->filter(fn ($e) => $e->ends_at >= now() && $e->status !== 'cancelled')
            ->count();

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
            'upcoming_events' => $upcomingEventCount,
            'tickets_sold' => $ticketsSold,
            'ticket_revenue' => $ticketRevenue,
        ];

        return view('partner.dashboard', compact('venues', 'reports', 'events', 'myProfile', 'kpis', 'isSuperAdmin'));
    }
}
