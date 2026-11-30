<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-slate-800 dark:text-slate-100">{{ __('Venue owner dashboard') }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @if($isSuperAdmin)
                <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-4 dark:border-indigo-800 dark:bg-indigo-950">{{ __('Super administrator view: showing all venues.') }}</div>
            @elseif($myProfile)
                <div class="rounded-xl border p-4 {{ $myProfile->verification_status === 'approved' ? 'border-emerald-300 bg-emerald-50 dark:bg-emerald-950' : 'border-amber-300 bg-amber-50 dark:bg-amber-950' }}">
                    <strong>{{ __('Owner verification:') }} {{ ucfirst($myProfile->verification_status) }}</strong>
                    @if($myProfile->rejection_reason)<p class="mt-1">{{ $myProfile->rejection_reason }}</p>@endif
                </div>
            @endif

            <section aria-label="{{ __('Quick actions') }}" class="flex flex-wrap gap-3">
                <a href="{{ route('partner.venues.create') }}" class="inline-flex min-h-11 items-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">{{ __('Add a venue') }}</a>
                <a href="{{ route('partner.venues.index') }}" class="inline-flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800">{{ __('Manage my venues') }}</a>
                <a href="{{ route('partner.events.create') }}" class="inline-flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800">{{ __('Submit an event') }}</a>
                <a href="{{ route('partner.responses.index') }}" class="inline-flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800">{{ __('Manage report replies') }} ({{ $kpis['responses_pending'] }})</a>
            </section>

            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                @foreach([
                    __('My venues') => $kpis['venues'],
                    __('Average rating') => $kpis['average_rating'] ? number_format($kpis['average_rating'], 1).' / 5' : __('No reviews'),
                    __('Verified incidents (30d)') => $kpis['verified_incidents'],
                    __('Replies awaiting moderation') => $kpis['responses_pending'],
                    __('Favourites') => $kpis['favourites'],
                    __('Upcoming events') => $kpis['upcoming_events'],
                    __('Tickets sold') => $kpis['tickets_sold'],
                    __('Ticket revenue') => number_format($kpis['ticket_revenue'], 2).' BDT',
                ] as $label => $value)
                    <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                        <div class="text-xs text-slate-500">{{ $label }}</div>
                        <div class="mt-1 text-2xl font-bold">{{ $value }}</div>
                    </div>
                @endforeach
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <h3 class="font-semibold">{{ __('My venues') }}</h3>
                <div class="mt-3 divide-y dark:divide-slate-700">
                    @forelse($venues as $venue)
                        <div class="py-3">
                            <div class="flex justify-between gap-3">
                                <div><a class="font-medium text-indigo-600" href="{{ route('venues.show', $venue) }}">{{ $venue->name }}</a><div class="text-xs text-slate-500">{{ $venue->status }} · {{ $venue->area }}</div></div>
                                <div class="text-sm">{{ $venue->average_rating ? number_format($venue->average_rating, 1).' ★' : __('Unrated') }}</div>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach(['day','evening','night','late'] as $bucket)
                                    @php($score = $venue->scoreFor($bucket))
                                    <span class="rounded px-2 py-1 text-xs {{ $score?->badge === 'safe' ? 'bg-emerald-100 text-emerald-800' : ($score?->badge === 'caution' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800') }}">{{ $bucket }}: {{ $score?->score ?? '—' }}</span>
                                @endforeach
                            </div>
                        </div>
                    @empty
                        <p class="py-4 text-slate-500">{{ __('No venues assigned yet.') }} <a class="text-indigo-600" href="{{ route('venues.index') }}">{{ __('Claim an existing venue') }}</a></p>
                    @endforelse
                </div>
            </div>

            <section aria-labelledby="owner-events-heading" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="owner-events-heading" class="font-semibold">{{ __('Upcoming events') }}</h3>
                    <a href="{{ route('partner.events.create') }}" class="text-sm font-medium text-indigo-600 dark:text-indigo-400 hover:underline">{{ __('Submit an event') }}</a>
                </div>
                <div class="mt-3 divide-y divide-slate-200 dark:divide-slate-700">
                    @forelse($events as $event)
                        <article class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <div>
                                <h4 class="font-medium">{{ $event->title }}</h4>
                                <p class="text-sm text-slate-500 dark:text-slate-400">{{ $event->venue?->name }} · {{ $event->starts_at?->format('d M Y, h:i A') }}</p>
                            </div>
                            <div class="text-sm text-slate-600 dark:text-slate-300">
                                <span class="capitalize">{{ str_replace('_', ' ', $event->status) }}</span>
                                · {{ $event->tickets_sold ?? 0 }} {{ __('tickets sold') }}
                            </div>
                        </article>
                    @empty
                        <p class="py-4 text-sm text-slate-500 dark:text-slate-400">{{ __('No upcoming events for your venues.') }}</p>
                    @endforelse
                </div>
                <a href="{{ route('events.index') }}" class="mt-2 inline-block text-sm text-indigo-600 dark:text-indigo-400 hover:underline">{{ __('Browse all events') }}</a>
            </section>

            <section aria-labelledby="owner-reports-heading" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="owner-reports-heading" class="font-semibold">{{ __('Latest verified reports') }}</h3>
                    <a href="{{ route('partner.responses.index') }}" class="text-sm font-medium text-indigo-600 dark:text-indigo-400 hover:underline">{{ __('Open Right-of-Reply') }}</a>
                </div>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs text-slate-500 dark:text-slate-400">
                                <th scope="col" class="py-2 pe-3">{{ __('Category') }}</th>
                                <th scope="col" class="py-2 pe-3">{{ __('Severity') }}</th>
                                <th scope="col" class="py-2 pe-3">{{ __('Incident date') }}</th>
                                <th scope="col" class="py-2 text-right">{{ __('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($reports as $report)
                                <tr class="border-t dark:border-slate-700">
                                    <td class="py-3 pe-3">{{ $report->category ? __(ucfirst(str_replace('_',' ', $report->category))) : __('Other') }}</td>
                                    <td class="pe-3">{{ __('Severity') }} {{ $report->severity }}</td>
                                    <td class="pe-3">{{ $report->incident_time?->format('Y-m-d') }}</td>
                                    <td class="text-right"><a class="inline-flex min-h-11 items-center text-indigo-600 dark:text-indigo-400 hover:underline" href="{{ route('partner.responses.index', ['report' => $report->id]) }}#report-{{ $report->id }}">{{ __('Reply') }}</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-4 text-slate-500 dark:text-slate-400">{{ __('No verified reports for your venues yet.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <p class="text-xs text-slate-500">{{ __('Community-sourced and advisory. This information does not replace emergency services (999).') }}</p>
        </div>
    </div>
</x-app-layout>
