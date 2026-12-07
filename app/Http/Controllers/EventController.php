<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Support\PortableQuery;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EventController extends Controller
{
    public function index(Request $request): View
    {
        $query = Event::query()
            ->with(['venue.scores', 'ticketTiers'])
            ->published()
            ->upcoming()
            ->orderBy('starts_at', 'asc');

        if ($cat = $request->input('category')) {
            $query->where('category', $cat);
        }

        if ($area = $request->input('area')) {
            $query->where('area', $area);
        }

        if (filled($search = $request->input('q'))) {
            $term = trim((string) $search);
            $query->where(function ($q) use ($term) {
                PortableQuery::whereContains($q, 'title', $term);
                PortableQuery::orWhereContains($q, 'description', $term);
                PortableQuery::orWhereContains($q, 'address', $term);
            });
        }

        $events = $query->paginate(12)->withQueryString();

        $areas = PublicCatalogCache::eventAreas();

        $categories = Event::CATEGORIES;

        return view('events.index', [
            'events' => $events,
            'areas' => $areas,
            'categories' => $categories,
            'selectedCategory' => $request->input('category'),
            'selectedArea' => $request->input('area'),
            'search' => $request->input('q'),
        ]);
    }

    public function show(Event $event): View
    {
        abort_unless($event->status === 'published' || (auth()->check() && (auth()->user()->isStaff() || auth()->id() === $event->organizer_id)), 404);

        $event->load(['venue.scores', 'ticketTiers', 'organizer']);

        $userBooking = auth()->check()
            ? auth()->user()->eventBookings()->where('event_id', $event->id)->where('status', '!=', 'cancelled')->first()
            : null;

        $bucket = TimeBucket::current();
        $safetyScore = $event->venue ? $event->venue->scoreFor($bucket) : null;

        return view('events.show', [
            'event' => $event,
            'userBooking' => $userBooking,
            'safetyScore' => $safetyScore,
            'bucket' => $bucket,
        ]);
    }
}
