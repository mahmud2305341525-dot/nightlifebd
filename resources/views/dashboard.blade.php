<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-slate-800 dark:text-slate-100">{{ __('Welcome, :name', ['name' => auth()->user()->name]) }}</h2>
        <p class="text-sm text-slate-500 dark:text-slate-400">{{ \App\Support\TimeBucket::label($bucket) }} · {{ now()->format('D, d M Y') }}</p>
    </x-slot>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">

        {{-- Dhaka Tonight: Live Weather, Rain & AQI Card --}}
        @if (!empty($liveEnvironment))
            @php
                $envAdv = $liveEnvironment['advisory'] ?? [];
                $envColor = $envAdv['color'] ?? 'slate';
                $envPillCls = match ($envColor) {
                    'emerald' => 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
                    'amber' => 'bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 border-amber-200 dark:border-amber-800',
                    'rose' => 'bg-rose-100 dark:bg-rose-950/60 text-rose-800 dark:text-rose-300 border-rose-200 dark:border-rose-800',
                    default => 'bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700',
                };
            @endphp
            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="text-xl">🌦️</span>
                        <div>
                            <h3 class="font-bold text-sm text-slate-900 dark:text-slate-100">{{ __('Dhaka Tonight') }}</h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Live weather, rain forecast & air quality') }}</p>
                        </div>
                    </div>
                    <span class="text-xs font-semibold px-2.5 py-1 rounded-full border {{ $envPillCls }}">
                        {{ $envAdv['label'] ?? __('Unavailable') }}
                    </span>
                </div>

                @if ($liveEnvironment['available'])
                    @php
                        $w = $liveEnvironment['weather'];
                        $aq = $liveEnvironment['air_quality'];
                    @endphp
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">
                        <div class="rounded-lg bg-slate-50 dark:bg-slate-800/70 p-2.5 border border-slate-100 dark:border-slate-700/60">
                            <div class="text-slate-500 dark:text-slate-400">{{ __('Temperature') }}</div>
                            <div class="font-bold text-sm text-slate-900 dark:text-slate-100 mt-0.5">
                                {{ $w['temperature_c'] !== null ? $w['temperature_c'].'°C' : '—' }}
                                <span class="font-normal text-slate-500">· {{ $w['condition_label'] }}</span>
                            </div>
                        </div>
                        <div class="rounded-lg bg-slate-50 dark:bg-slate-800/70 p-2.5 border border-slate-100 dark:border-slate-700/60">
                            <div class="text-slate-500 dark:text-slate-400">{{ __('Rain Risk (6h)') }}</div>
                            <div class="font-bold text-sm text-slate-900 dark:text-slate-100 mt-0.5">
                                {{ $w['next_6h_precip_prob_pct'] !== null ? $w['next_6h_precip_prob_pct'].'%' : '—' }}
                                @if ($w['wind_kmh'] !== null)
                                    <span class="font-normal text-slate-500">· {{ $w['wind_kmh'] }} km/h</span>
                                @endif
                            </div>
                        </div>
                        <div class="rounded-lg bg-slate-50 dark:bg-slate-800/70 p-2.5 border border-slate-100 dark:border-slate-700/60">
                            <div class="text-slate-500 dark:text-slate-400">{{ __('Air Quality (US AQI)') }}</div>
                            <div class="font-bold text-sm text-slate-900 dark:text-slate-100 mt-0.5">
                                {{ $aq['us_aqi'] ?? '—' }}
                                <span class="font-normal text-slate-500">· {{ $aq['category_label'] }}</span>
                            </div>
                        </div>
                        <div class="rounded-lg bg-slate-50 dark:bg-slate-800/70 p-2.5 border border-slate-100 dark:border-slate-700/60">
                            <div class="text-slate-500 dark:text-slate-400">{{ __('Visibility / PM2.5') }}</div>
                            <div class="font-bold text-sm text-slate-900 dark:text-slate-100 mt-0.5">
                                {{ $w['visibility_m'] !== null ? number_format($w['visibility_m'] / 1000, 1).' km' : '—' }}
                                @if ($aq['pm2_5'] !== null)
                                    <span class="font-normal text-slate-500">· {{ $aq['pm2_5'] }} µg/m³</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <p class="text-xs text-slate-600 dark:text-slate-300">ℹ️ {{ $envAdv['recommendation'] }}</p>
                @else
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ $envAdv['recommendation'] ?? __('Live weather and AQI updates are currently unavailable.') }}</p>
                @endif
            </div>
        @endif

        {{-- Dhaka MRT Line 6 Last-Train Catcher --}}
        @include('partials.mrt-catcher', ['mrt' => $mrt ?? null, 'showRouteCta' => true])

        {{-- Onboarding: Missing Emergency Contacts Welcome Card --}}
        @if ($contactCount === 0)
            <div class="rounded-2xl bg-gradient-to-r from-amber-50 to-orange-50 dark:from-amber-950/40 dark:to-orange-950/30 border-2 border-amber-300 dark:border-amber-700/80 p-5 shadow-sm space-y-3">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <span class="text-2xl p-2 rounded-xl bg-amber-100 dark:bg-amber-900/60">🛡️</span>
                        <div>
                            <h3 class="font-bold text-base text-amber-950 dark:text-amber-200">{{ __('Set Up Your Trusted Emergency Circle') }}</h3>
                            <p class="text-xs text-amber-800 dark:text-amber-300/90 mt-0.5">{{ __('Complete your setup by adding at least 1 trusted friend or family member.') }}</p>
                        </div>
                    </div>
                    <a href="{{ route('contacts.index') }}" class="px-4 py-2 bg-amber-600 hover:bg-amber-500 text-white font-bold text-xs rounded-xl shadow-sm transition shrink-0">
                        + {{ __('Add Emergency Contact') }}
                    </a>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-2 border-t border-amber-200/80 dark:border-amber-800/60 text-xs text-amber-900 dark:text-amber-200/80">
                    <div class="flex items-center gap-2">
                        <span>🆘</span>
                        <span>{{ __('Instant SOS dispatch alerts') }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span>📍</span>
                        <span>{{ __('Live GPS trip & ride links') }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span>⏱️</span>
                        <span>{{ __('Safety timer dead-man switch') }}</span>
                    </div>
                </div>
            </div>
        @endif

        {{-- Quick access grid — SOS prominent at top --}}
        <div>
            <h3 class="text-xs font-semibold uppercase tracking-widest text-slate-500 dark:text-slate-400 mb-3">{{ __('Quick access') }}</h3>

            {{-- SOS — full width, red, prominent --}}
            <a href="{{ route('sos.index') }}"
               class="flex items-center justify-between bg-red-600 hover:bg-red-500 active:scale-[.98] text-white rounded-xl shadow-md px-6 py-4 mb-3 transition-all duration-150">
                <div class="flex items-center gap-3">
                    <span class="text-3xl">🆘</span>
                    <div>
                        <div class="font-bold text-lg leading-none">{{ __('SOS Emergency') }}</div>
                        <div class="text-sm text-red-200 mt-0.5">{{ __('Long-press · Live trip · Fake call · 999') }}</div>
                    </div>
                </div>
                <svg class="w-6 h-6 text-red-200" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>

            {{-- Secondary tiles grid --}}
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                @foreach ([
                    ['reports.create', '📝', __('Report'),        'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-800 dark:text-slate-100'],
                    ['events.index',   '🎸', __('Concerts'),      'bg-purple-50 dark:bg-purple-950/40 border border-purple-100 dark:border-purple-800/60 hover:bg-purple-100 dark:hover:bg-purple-900/50 text-purple-950 dark:text-purple-200'],
                    ['route.index',    '🛣️', __('Safe Route'),   'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-800 dark:text-slate-100'],
                    ['planner.index',  '🌙', __('Night Planner'), 'bg-indigo-50 dark:bg-indigo-950/40 border border-indigo-100 dark:border-indigo-800/60 hover:bg-indigo-100 dark:hover:bg-indigo-900/50 text-indigo-950 dark:text-indigo-200'],
                    ['trips.index',    '📍', __('Live trip'),     'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-800 dark:text-slate-100'],
                    ['timer.index',    '⏱️', __('Safety timer'),  'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-800 dark:text-slate-100'],
                    ['fakecall',       '📞', __('Fake call'),     'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-800 dark:text-slate-100'],
                    ['heatmap.index',  '🔥', __('Heatmap'),       'bg-orange-50 dark:bg-orange-950/40 border border-orange-100 dark:border-orange-800/60 hover:bg-orange-100 dark:hover:bg-orange-900/50 text-orange-950 dark:text-orange-200'],
                ] as [$r, $icon, $label, $cls])
                    <a href="{{ route($r) }}" class="{{ $cls }} rounded-xl shadow-sm p-4 text-center transition-all duration-150 active:scale-95 block">
                        <div class="text-3xl">{{ $icon }}</div>
                        <div class="mt-1 text-sm font-semibold">{{ $label }}</div>
                    </a>
                @endforeach
            </div>
        </div>

        {{-- Upcoming Night Events / Concerts Showcase --}}
        @if (isset($featuredEvents) && $featuredEvents->isNotEmpty())
            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-bold text-sm text-slate-900 dark:text-slate-100 flex items-center gap-2">
                        <span>🎸</span>
                        <span>{{ __('Concerts & Night Events in Dhaka') }}</span>
                    </h3>
                    <a href="{{ route('events.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">
                        {{ __('View All Events') }} →
                    </a>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    @foreach ($featuredEvents as $evt)
                        @php $sScore = $evt->getVenueSafetyScore(); @endphp
                        <div class="p-4 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-100 dark:border-slate-700/60 flex flex-col justify-between gap-3">
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between text-xs">
                                    <span class="font-bold text-indigo-600 dark:text-indigo-400">{{ $evt->categoryLabel() }}</span>
                                    <span class="text-slate-500 dark:text-slate-400">📍 {{ $evt->area }}</span>
                                </div>
                                <h4 class="font-bold text-sm text-slate-900 dark:text-slate-100">
                                    <a href="{{ route('events.show', $evt->slug) }}" class="hover:underline">
                                        {{ $evt->title }}
                                    </a>
                                </h4>
                                <p class="text-xs text-slate-500 dark:text-slate-400">
                                    🗓️ {{ $evt->starts_at->format('D, d M · h:i A') }} · {{ $evt->venue ? $evt->venue->name : $evt->address }}
                                </p>
                            </div>

                            <div class="flex items-center justify-between pt-2 border-t border-slate-200/60 dark:border-slate-700/60 text-xs">
                                @if ($sScore !== null)
                                    <span class="font-semibold {{ $sScore >= 70 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">
                                        🛡️ {{ __('Safety') }}: {{ round($sScore) }}/100
                                    </span>
                                @else
                                    <span class="text-slate-400 text-[11px]">🛡️ Verified safety</span>
                                @endif

                                <a href="{{ route('events.show', $evt->slug) }}" class="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-500 text-white rounded-lg text-xs font-bold transition">
                                    {{ __('Book Pass') }}
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Active tools + caution venues --}}
        <div class="grid md:grid-cols-2 gap-4">
            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4">
                <h3 class="font-semibold text-slate-900 dark:text-slate-100 mb-3 flex items-center gap-1">🛡️ {{ __('Active safety tools') }}</h3>
                @if ($activeTrip)
                    <div class="flex items-center justify-between text-sm py-2 border-b border-slate-100 dark:border-slate-800 text-slate-800 dark:text-slate-200">
                        <span>📍 {{ __('Live trip running until :t', ['t' => $activeTrip->expires_at->format('h:i A')]) }}</span>
                        <a class="text-indigo-600 dark:text-indigo-400 underline text-xs font-semibold" href="{{ route('trips.show', $activeTrip->token) }}">{{ __('open') }}</a>
                    </div>
                @endif
                @if ($timer)
                    <div class="flex items-center justify-between text-sm py-2 border-b border-slate-100 dark:border-slate-800 text-slate-800 dark:text-slate-200">
                        <span>⏱️ {{ __('Safety timer due :t', ['t' => $timer->due_at->format('h:i A')]) }}</span>
                        <a class="text-indigo-600 dark:text-indigo-400 underline text-xs font-semibold" href="{{ route('timer.index') }}">{{ __('open') }}</a>
                    </div>
                @endif
                @if (! $activeTrip && ! $timer)
                    <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Nothing running. Start a live trip or a safety timer before you head out.') }}</p>
                @endif
            </div>

            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4">
                <h3 class="font-semibold text-slate-900 dark:text-slate-100 mb-3 flex items-center gap-1">⚠️ {{ __('Venues to avoid right now') }}</h3>
                @forelse ($cautionVenues as $v)
                    <a href="{{ route('venues.show', $v) }}" class="flex justify-between text-sm py-2 border-b border-slate-100 dark:border-slate-800 last:border-0 hover:text-red-700 dark:hover:text-red-400 transition text-slate-800 dark:text-slate-200">
                        <span>{{ $v->name }} <span class="text-slate-400 dark:text-slate-500">· {{ $v->area }}</span></span>
                        <x-badge badge="caution" />
                    </a>
                @empty
                    <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('No venue has a caution rating at this hour.') }}</p>
                @endforelse
            </div>
        </div>

        {{-- 🔴 LIVE INCIDENT FEED --}}
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4">
            <div class="flex justify-between items-center mb-3">
                <h3 class="font-semibold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                    <span class="relative flex h-3 w-3">
                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                        <span class="relative inline-flex rounded-full h-3 w-3 bg-red-500"></span>
                    </span>
                    {{ __('Live Incident Feed') }}
                    <span id="feed-badge" class="hidden text-xs bg-red-100 dark:bg-red-950/70 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-800 font-bold px-2 py-0.5 rounded-full"></span>
                </h3>
                <div class="flex items-center gap-3">
                    <span id="feed-time" class="text-xs text-slate-400 dark:text-slate-500"></span>
                    <a href="{{ route('reports.create') }}" class="text-xs bg-indigo-600 hover:bg-indigo-500 text-white rounded-md px-3 py-1.5 font-semibold transition">+ {{ __('Report') }}</a>
                </div>
            </div>

            <div id="feed-list" class="space-y-2 min-h-[60px]">
                <div class="flex items-center gap-2 text-sm text-slate-400 dark:text-slate-500 py-4 justify-center">
                    <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg>
                    {{ __('Loading feed…') }}
                </div>
            </div>
            <p class="text-xs text-slate-400 dark:text-slate-500 mt-3">{{ __('Showing verified reports from the last 2 hours · auto-refreshes every 60 s') }}</p>
        </div>

        {{-- 📰 LIVE NEWS-SOURCED SAFETY ADVISORIES --}}
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="font-semibold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                        <span>📰</span>
                        <span>{{ __('Live Dhaka Safety Advisories') }}</span>
                        <span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-sky-100 dark:bg-sky-950/60 text-sky-800 dark:text-sky-300 border border-sky-200 dark:border-sky-800">{{ __('External News RSS') }}</span>
                    </h3>
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Public news-sourced advisories kept separate from verified community safety scores.') }}</p>
                </div>
                <a href="{{ route('heatmap.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">{{ __('View on Heatmap') }} →</a>
            </div>

            @forelse ($newsAdvisories ?? [] as $news)
                <div class="p-3 rounded-lg bg-slate-50 dark:bg-slate-800/60 border border-slate-100 dark:border-slate-700/60 text-sm flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    @php
                        $safeNewsUrl = \App\Support\SafeUrl::httpUrl($news->source_url);
                    @endphp
                    <div class="min-w-0 space-y-1">
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="font-semibold px-2 py-0.5 rounded-full bg-sky-100 dark:bg-sky-950/70 text-sky-800 dark:text-sky-300">{{ \App\Models\NewsIncident::categoryLabel($news->category) }}</span>
                            @if ($news->area_name)
                                <span class="text-slate-600 dark:text-slate-300 font-medium">📍 {{ $news->area_name }}</span>
                            @endif
                            <span class="text-slate-400 dark:text-slate-500">{{ $news->source_name }} · {{ $news->published_at?->diffForHumans() }}</span>
                        </div>
                        @if ($safeNewsUrl)
                            <a href="{{ $safeNewsUrl }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-slate-900 dark:text-slate-100 hover:text-indigo-600 dark:hover:text-indigo-400 hover:underline block truncate">
                                {{ $news->title }}
                            </a>
                        @else
                            <span class="font-semibold text-slate-900 dark:text-slate-100 block truncate">{{ $news->title }}</span>
                        @endif
                        @if ($news->summary)
                            <p class="text-xs text-slate-600 dark:text-slate-300 line-clamp-2">{{ $news->summary }}</p>
                        @endif
                    </div>
                    @if ($safeNewsUrl)
                        <a href="{{ $safeNewsUrl }}" target="_blank" rel="noopener noreferrer" class="shrink-0 text-xs font-semibold px-3 py-1.5 rounded-md border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-white dark:hover:bg-slate-800">
                            {{ __('Source') }} ↗
                        </a>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('No active news advisories cached yet.') }}</p>
            @endforelse
        </div>

        {{-- My latest reports --}}
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4">
            <div class="flex justify-between items-center mb-3">
                <h3 class="font-semibold text-slate-900 dark:text-slate-100">{{ __('My latest reports') }}</h3>
                <a href="{{ route('reports.mine') }}" class="text-sm text-indigo-600 dark:text-indigo-400 underline">{{ __('All reports') }}</a>
            </div>
            @forelse ($reports as $r)
                <div class="text-sm py-2 border-b border-slate-100 dark:border-slate-800 last:border-0 flex justify-between gap-3 text-slate-800 dark:text-slate-200">
                    <span class="truncate text-slate-700 dark:text-slate-300">{{ \Illuminate\Support\Str::limit($r->body, 80) }}</span>
                    <span class="shrink-0 text-xs px-2 py-0.5 rounded-full {{ ['pending' => 'bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300', 'verified' => 'bg-green-100 dark:bg-green-950/60 text-green-800 dark:text-green-300', 'rejected' => 'bg-red-100 dark:bg-red-950/60 text-red-800 dark:text-red-300'][$r->status] }}">{{ __(ucfirst($r->status)) }}</span>
                </div>
            @empty
                <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('You have not submitted any report yet.') }}</p>
            @endforelse
        </div>

    </div>

    @push('scripts')
    <script>
        const catIcon = { harassment:'😤', theft:'🦹', violence:'🥊', dark_road:'🌑', overcharging:'💸', positive:'💚', other:'⚠️' };
        const catLabel = @json(\App\Models\Report::CATEGORIES ?? []);
        let prevCount = 0;

        async function refreshFeed() {
            try {
                const res = await fetch('{{ route('api.feed') }}');
                const data = await res.json();
                const list = document.getElementById('feed-list');
                const badge = document.getElementById('feed-badge');

                // New reports badge
                if (prevCount > 0 && data.length > prevCount) {
                    const diff = data.length - prevCount;
                    badge.textContent = '+' + diff + ' ' + @json(__('new'));
                    badge.classList.remove('hidden');
                    setTimeout(() => badge.classList.add('hidden'), 8000);
                }
                prevCount = data.length;

                document.getElementById('feed-time').textContent = @json(__('Updated')) + ' ' + new Date().toLocaleTimeString('en-BD', { hour:'2-digit', minute:'2-digit' });

                if (!data.length) {
                    list.innerHTML = `<p class="text-sm text-slate-500 dark:text-slate-400 py-3 text-center">${NL.esc(@json(__('No verified incident reports in the last 2 hours. No reports does not guarantee safety.')))}</p>`;
                    return;
                }

                list.innerHTML = data.map(r => `
                    <div class="flex items-start gap-3 p-3 rounded-lg bg-slate-50 dark:bg-slate-800/60 hover:bg-slate-100 dark:hover:bg-slate-800 border border-slate-100 dark:border-slate-700/60 transition text-sm">
                        <span class="text-xl flex-shrink-0 mt-0.5">${catIcon[r.category] || '⚠️'}</span>
                        <div class="min-w-0 flex-1">
                            <div class="flex justify-between gap-2 flex-wrap">
                                <span class="font-semibold text-slate-800 dark:text-slate-100">${NL.esc(r.category_label)}</span>
                                <span class="text-xs text-slate-400 dark:text-slate-500 flex-shrink-0">${NL.esc(r.time_ago)}</span>
                            </div>
                            <div class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                ${r.venue_name ? '📍 ' + NL.esc(r.venue_name) + ' · ' : ''}${NL.esc(r.area || '')}
                                ${r.severity > 3 ? `<span class="ml-1 text-red-600 dark:text-red-400 font-semibold">⬆ ${NL.esc(@json(__('High severity')))}</span>` : ''}
                            </div>
                            <p class="text-slate-600 dark:text-slate-300 mt-1 line-clamp-2">${NL.esc(r.body)}</p>
                        </div>
                        <div class="flex-shrink-0">
                            ${'⭐'.repeat(Math.round(r.severity))}
                        </div>
                    </div>`).join('');
            } catch(e) {
                document.getElementById('feed-list').innerHTML = '<p class="text-sm text-red-500 py-2">{{ __('Could not load feed.') }}</p>';
            }
        }

        refreshFeed();
        setInterval(refreshFeed, 60000); // auto-refresh every 60 s
    </script>
    @endpush
</x-app-layout>
