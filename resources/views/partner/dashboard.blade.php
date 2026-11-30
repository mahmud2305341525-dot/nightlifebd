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

            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <h3 class="font-semibold">{{ __('Latest verified reports') }}</h3>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-sm">
                        @foreach($reports as $report)
                            <tr class="border-t dark:border-slate-700">
                                <td class="py-3">{{ $report->category ? __(ucfirst(str_replace('_',' ', $report->category))) : __('Other') }}</td>
                                <td>{{ __('Severity') }} {{ $report->severity }}</td>
                                <td>{{ $report->incident_time?->format('Y-m-d') }}</td>
                                <td class="text-right"><a class="text-indigo-600" href="{{ route('venues.show', $report->venue_id) }}">{{ __('Reply') }}</a></td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            </div>

            <p class="text-xs text-slate-500">{{ __('Community-sourced and advisory. This information does not replace emergency services (999).') }}</p>
        </div>
    </div>
</x-app-layout>
