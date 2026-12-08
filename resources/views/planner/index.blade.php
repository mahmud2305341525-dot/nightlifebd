<x-app-layout>
    @include('partials.leaflet')
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-slate-800 dark:text-slate-100">{{ __('AI Night Planner') }}</h2>
        <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Describe your night in Bangla or English. The plan uses only venues from our database and never picks a caution-rated place.') }}</p>
    </x-slot>

    <div class="max-w-5xl mx-auto p-4 space-y-4">
        @if (!empty($environment) && ($environment['available'] ?? false))
            @php $adv = $environment['advisory']; @endphp
            <div class="rounded-xl border p-3 text-xs flex flex-wrap items-center justify-between gap-2 {{ $adv['indoor_recommended'] ? 'bg-amber-50 dark:bg-amber-950/40 border-amber-200 dark:border-amber-800 text-amber-900 dark:text-amber-200' : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300' }}">
                <div class="flex items-center gap-2">
                    <span>🌦️</span>
                    <span class="font-semibold">{{ __('Dhaka Tonight') }}:</span>
                    <span>{{ $adv['label'] }}</span>
                    @if ($environment['weather']['temperature_c'] !== null)
                        <span>· {{ $environment['weather']['temperature_c'] }}°C</span>
                    @endif
                    @if ($environment['air_quality']['us_aqi'] !== null)
                        <span>· {{ __('Air Quality (US AQI)') }} {{ $environment['air_quality']['us_aqi'] }}</span>
                    @endif
                </div>
                <span class="text-[11px] opacity-90">{{ $adv['recommendation'] }}</span>
            </div>
        @endif

        @include('partials.mrt-catcher', ['mrt' => $mrt ?? null, 'showRouteCta' => true])

        <div class="grid md:grid-cols-2 gap-4">
        <form method="POST" action="{{ route('planner.generate', absolute: false) }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4 space-y-3 text-sm h-fit">
            @csrf
            <textarea name="text" rows="3" maxlength="500" class="w-full border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 rounded-md" placeholder="৩ জন, ৩০০০ টাকা, শান্ত জায়গা, ধানমন্ডি">{{ old('text') }}</textarea>
            
            <div class="space-y-1.5">
                <span class="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">{{ __('Quick Presets (1-Click Demo):') }}</span>
                <div class="flex flex-wrap gap-1.5">
                    <button type="button" onclick="fillPrompt('৩ জন, ৩০০০ টাকা, শান্ত ক্যাফে, ধানমন্ডি', 3000, 3, 'Dhanmondi')" class="text-xs bg-slate-100 dark:bg-slate-800 hover:bg-indigo-50 dark:hover:bg-indigo-950/60 hover:text-indigo-700 dark:hover:text-indigo-300 hover:border-indigo-300 dark:hover:border-indigo-700 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 px-2.5 py-1 rounded-full transition">☕ ধানমন্ডি ক্যাফে (৩ জন, ৩০০০ ৳)</button>
                    <button type="button" onclick="fillPrompt('2 people, 2500 BDT, rooftop view, Gulshan', 2500, 2, 'Gulshan')" class="text-xs bg-slate-100 dark:bg-slate-800 hover:bg-indigo-50 dark:hover:bg-indigo-950/60 hover:text-indigo-700 dark:hover:text-indigo-300 hover:border-indigo-300 dark:hover:border-indigo-700 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 px-2.5 py-1 rounded-full transition">🌆 Gulshan Rooftop (2 ppl, 2500 ৳)</button>
                    <button type="button" onclick="fillPrompt('৪ বন্ধু, ২০০০ টাকা, রাতের খাবার ও চা, পুরান ঢাকা', 2000, 4, 'Old Dhaka')" class="text-xs bg-slate-100 dark:bg-slate-800 hover:bg-indigo-50 dark:hover:bg-indigo-950/60 hover:text-indigo-700 dark:hover:text-indigo-300 hover:border-indigo-300 dark:hover:border-indigo-700 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 px-2.5 py-1 rounded-full transition">🍲 পুরান ঢাকা (৪ জন, ২০০০ ৳)</button>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2 text-slate-800 dark:text-slate-200">
                <label>{{ __('Budget (BDT)') }}<input type="number" name="budget" min="100" value="{{ old('budget') }}" class="w-full border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 rounded-md"></label>
                <label>{{ __('People') }}<input type="number" name="group" min="1" max="20" value="{{ old('group') }}" class="w-full border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 rounded-md"></label>
                <label>{{ __('Area') }}
                    <select name="area" class="w-full border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 rounded-md"><option value="">{{ __('Any') }}</option>@foreach ($areas as $a)<option @selected(old('area') === $a)>{{ $a }}</option>@endforeach</select>
                </label>
                <label>{{ __('Start hour (0-23)') }}<input type="number" name="hour" min="0" max="23" value="{{ old('hour', 20) }}" class="w-full border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 rounded-md"></label>
            </div>
            <button id="plan-btn" class="w-full bg-indigo-600 hover:bg-indigo-500 disabled:opacity-60 text-white rounded-md py-2.5 font-semibold transition">🌙 {{ __('Plan my night') }}</button>
            <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Fields you leave empty are understood from your sentence. Costs are estimates per person: budget 300, mid 700, high 1500 BDT.') }}</p>
        </form>

        <div>
            @if ($result)
                @if ($result['warning'])
                    <div class="rounded-xl bg-amber-50 dark:bg-amber-950/40 border border-amber-200 dark:border-amber-800 p-4 text-sm text-amber-900 dark:text-amber-200">{{ $result['warning'] }}</div>
                @else
                    @php $p = $result['plan']; $f = $result['filters']; @endphp
                    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4 space-y-3">
                        @if (!empty($result['environment_warning']))
                            <div class="rounded-lg bg-amber-50 dark:bg-amber-950/40 border border-amber-200 dark:border-amber-800 p-2.5 text-xs text-amber-900 dark:text-amber-200">
                                ⚠️ {{ $result['environment_warning'] }}
                            </div>
                        @endif
                        <div class="flex justify-between items-start gap-2">
                            <h3 class="font-bold text-lg text-slate-900 dark:text-slate-100">{{ $p['title'] }}</h3>
                            <span class="text-xs px-2 py-0.5 rounded-full bg-indigo-100 dark:bg-indigo-950/60 text-indigo-800 dark:text-indigo-300">AI-assisted · {{ $result['source'] }}</span>
                        </div>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            {{ $f['group'] }} {{ __('people') }}
                            @if ($f['budget']) · {{ __('budget') }} ৳{{ number_format($f['budget']) }} @endif
                            @if ($f['area']) · {{ $f['area'] }} @endif
                            · {{ \App\Support\TimeBucket::label($p['bucket']) }}
                        </p>
                        <ol class="space-y-3">
                            @foreach ($p['stops'] as $i => $s)
                                <li class="flex gap-3">
                                    <div class="shrink-0 w-8 h-8 rounded-full bg-slate-900 dark:bg-indigo-600 text-white text-sm flex items-center justify-center font-bold">{{ $i + 1 }}</div>
                                    <div class="text-sm">
                                        <div class="font-semibold text-slate-800 dark:text-slate-100"><a class="hover:underline" href="{{ route('venues.show', $s['venue']) }}">{{ $s['venue']->name }}</a> <x-badge :badge="$s['badge']" /></div>
                                        <div class="text-slate-500 dark:text-slate-400">{{ $s['arrive'] }} · {{ ucfirst($s['venue']->category) }} · {{ $s['venue']->area }} · ~৳{{ number_format($s['cost']) }}</div>
                                        <div class="text-slate-700 dark:text-slate-300">{{ $s['reason'] }}</div>
                                        @if ($i > 0)
                                            @php $prev = $p['stops'][$i - 1]['venue']; @endphp
                                            <a class="text-xs text-indigo-600 dark:text-indigo-400 underline font-semibold" href="{{ route('route.index', ['from_lat' => $prev->lat, 'from_lng' => $prev->lng, 'to_lat' => $s['venue']->lat, 'to_lng' => $s['venue']->lng]) }}">🛣️ {{ __('Safest route from previous stop') }}</a>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                        <div class="text-sm font-semibold border-t border-slate-100 dark:border-slate-800 pt-2 text-slate-900 dark:text-slate-100">{{ __('Estimated total') }}: ৳{{ number_format($p['total_cost']) }}</div>
                        @if ($p['tip'])<p class="text-xs text-slate-600 dark:text-slate-300">💡 {{ $p['tip'] }}</p>@endif
                        <div id="map" style="height:260px" class="rounded-lg border border-slate-300 dark:border-slate-700 z-0"></div>
                    </div>
                @endif
            @else
                <div class="rounded-xl border border-dashed border-slate-300 dark:border-slate-700 p-8 text-center text-slate-500 dark:text-slate-400 text-sm">{{ __('Your plan will appear here.') }}</div>
            @endif
        </div>
        </div>
    </div>

    @if ($result && ! $result['warning'])
        @php
            $stopsData = array_map(function ($s) {
                return [
                    'n' => $s['venue']->name,
                    'lat' => (float) $s['venue']->lat,
                    'lng' => (float) $s['venue']->lng,
                    'b' => $s['badge'],
                ];
            }, $result['plan']['stops']);
        @endphp
        @push('scripts')
            <script>
                const stops = @json($stopsData);
                if (stops && stops.length > 0) {
                    const map = NL.map('map', [stops[0].lat, stops[0].lng], 13);
                    stops.forEach((s, i) => NL.dot(map, s.lat, s.lng, NL.colors[s.b] || NL.colors.unrated, NL.popupText((i + 1) + '. ' + s.n)));
                    if (stops.length > 1) {
                        L.polyline(stops.map(s => [s.lat, s.lng]), { color: '#4f46e5', dashArray: '6 8' }).addTo(map);
                        map.fitBounds(stops.map(s => [s.lat, s.lng]), { padding: [30, 30] });
                    }
                }
            </script>
        @endpush
    @endif
    @push('scripts')
    <script>
        window.fillPrompt = function (text, budget, group, area) {
            const ta = document.querySelector('textarea[name="text"]');
            if (ta) ta.value = text;
            const b = document.querySelector('input[name="budget"]');
            if (b) b.value = budget;
            const g = document.querySelector('input[name="group"]');
            if (g) g.value = group;
            const sel = document.querySelector('select[name="area"]');
            if (sel) {
                for (let i = 0; i < sel.options.length; i++) {
                    if (sel.options[i].text.toLowerCase().includes(area.toLowerCase())) {
                        sel.selectedIndex = i;
                        break;
                    }
                }
            }
        };

        (function () {
            const form = document.querySelector('form[action="{{ route('planner.generate') }}"]');
            const btn  = document.getElementById('plan-btn');
            if (!form || !btn) return;
            form.addEventListener('submit', () => {
                btn.disabled = true;
                btn.innerHTML = '<svg class="inline w-4 h-4 mr-2 animate-spin" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg> {{ __('Planning your night…') }}';
            });
            // Restore on back-navigate (bfcache)
            window.addEventListener('pageshow', () => { btn.disabled = false; btn.innerHTML = '🌙 {{ __('Plan my night') }}'; });
        })();
    </script>
    @endpush
</x-app-layout>
