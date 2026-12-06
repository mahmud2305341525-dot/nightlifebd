@if (!empty($mrt))
    @php
        $mrtBadgeCls = match ($mrt['status']) {
            'running' => 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
            'closing_soon' => 'bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 border-amber-200 dark:border-amber-800',
            default => 'bg-rose-100 dark:bg-rose-950/60 text-rose-800 dark:text-rose-300 border-rose-200 dark:border-rose-800',
        };
    @endphp
    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="text-xl" aria-hidden="true">🚇</span>
                <div>
                    <h3 class="font-bold text-sm text-slate-900 dark:text-slate-100">{{ __('MRT Line 6 — Last Train Catcher') }}</h3>
                    <p class="text-[11px] text-slate-500 dark:text-slate-400">
                        {{ $mrt['is_friday'] ? __('Friday Schedule') : __('Sat–Thu Schedule') }} · {{ $mrt['checked_at_label'] }}
                    </p>
                </div>
            </div>
            <span class="text-xs font-bold px-2.5 py-1 rounded-full border {{ $mrtBadgeCls }}">
                {{ $mrt['status_label'] }}
            </span>
        </div>

        <div class="grid sm:grid-cols-2 gap-2.5 text-xs">
            @foreach ($mrt['directions'] as $dir)
                <div class="rounded-xl bg-slate-50 dark:bg-slate-800/70 border border-slate-100 dark:border-slate-700/60 p-3 flex items-center justify-between gap-2">
                    <div>
                        <div class="font-bold text-slate-900 dark:text-slate-100">{{ $dir['label'] }}</div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400">
                            {{ __('First') }} {{ $dir['first_train'] }} · {{ __('Last') }} {{ $dir['last_train'] }}
                        </div>
                    </div>
                    <div class="text-right shrink-0">
                        @if ($dir['is_open'])
                            <div class="font-extrabold {{ $dir['is_closing_soon'] ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' }}">
                                {{ __(':m min left', ['m' => $dir['minutes_left']]) }}
                            </div>
                        @else
                            <div class="font-bold text-rose-600 dark:text-rose-400">{{ __('Closed') }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        @if (!empty($mrt['next_opening_label']))
            <div class="text-xs text-slate-600 dark:text-slate-300">
                ⏰ {{ __('Next MRT departure opens:') }} <strong>{{ $mrt['next_opening_label'] }}</strong>
            </div>
        @endif

        @if (!empty($mrt['nearest_station']))
            <div class="text-xs text-slate-600 dark:text-slate-300">
                📍 {{ __('Nearest MRT station:') }} <strong>{{ $mrt['nearest_station']['name'] }}</strong> ({{ number_format($mrt['nearest_station']['distance_m'] / 1000, 1) }} km)
            </div>
        @endif

        @if (!empty($mrt['recommend_road_route']) && ($showRouteCta ?? true))
            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                <span class="text-xs text-amber-800 dark:text-amber-300 font-medium">
                    {{ __('Metro service is ending or closed for tonight.') }}
                </span>
                <a href="{{ route('route.index') }}" class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold shadow-sm transition">
                    🧭 {{ __('Plan Safe Road Route Instead') }}
                </a>
            </div>
        @endif
    </div>
@endif
