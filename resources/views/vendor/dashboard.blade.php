@component('layouts.vendor')
    @slot('header')
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ $profile->stall_name }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">
                    {{ $profile->typeLabel() }} · {{ $profile->service_area }} · {{ __('Verified Vendor Portal') }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <a href="{{ route('vendor.orders.index') }}" class="px-3 py-1.5 rounded-lg border border-indigo-300 dark:border-indigo-700 text-indigo-700 dark:text-indigo-300 font-semibold hover:bg-indigo-50 dark:hover:bg-indigo-950/50">{{ __('Pickup Queue') }} ({{ $kpis['active_queue'] }})</a>
                <a href="{{ route('vendor.menu.index') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">{{ __('Manage Menu') }}</a>
                <a href="{{ route('vendor.counter-kit') }}" class="px-3 py-1.5 rounded-lg border border-amber-300 dark:border-amber-700 text-amber-800 dark:text-amber-300 font-semibold hover:bg-amber-50 dark:hover:bg-amber-950/40">🖨️ {{ __('Counter QR Kit') }}</a>
                <a href="{{ route('vendor.deals.index') }}" class="px-3 py-1.5 rounded-lg bg-slate-900 dark:bg-amber-600 text-white font-semibold hover:opacity-90">{{ __('Flash Deals') }}</a>
            </div>
        </div>
    @endslot

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        {{-- Operational Readiness Strip (Strictly Non-Financial) --}}
        <section class="rounded-2xl border border-amber-200/80 dark:border-amber-800/50 bg-gradient-to-r from-amber-50/80 via-white to-indigo-50/70 dark:from-slate-900 dark:via-slate-900 dark:to-indigo-950/40 px-4 py-3 shadow-sm flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="font-bold uppercase tracking-wider text-amber-800 dark:text-amber-300 flex items-center gap-1.5">
                <span>⚡</span>
                <span>{{ __('Operational Readiness') }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="px-2.5 py-1 rounded-full font-semibold {{ $profile->isCurrentlyLive() ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/70 dark:text-emerald-300' : 'bg-slate-200 text-slate-700 dark:bg-slate-800 dark:text-slate-300' }}">
                    {{ $profile->isCurrentlyLive() ? __('Shift: Live') : __('Shift: Offline') }}
                </span>
                <span class="px-2.5 py-1 rounded-full font-semibold bg-amber-100 text-amber-900 dark:bg-amber-950/70 dark:text-amber-300">
                    ⏱️ {{ __('Prep: ~:m min', ['m' => $profile->prep_time_minutes ?? 10]) }}
                </span>
                <span class="px-2.5 py-1 rounded-full font-semibold bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-200">
                    🍽️ {{ __(':avail / :total items in stock', ['avail' => $kpis['available_menu'], 'total' => $kpis['total_menu']]) }}
                </span>
                <span class="px-2.5 py-1 rounded-full font-semibold bg-indigo-100 text-indigo-800 dark:bg-indigo-950/70 dark:text-indigo-300">
                    🧾 {{ __('Queue: :q active', ['q' => $kpis['active_queue']]) }}
                </span>
                <span class="px-2.5 py-1 rounded-full font-semibold bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                    🧼 {{ __('Hygiene / Safety') }}: {{ $kpis['avg_hygiene'] ? number_format($kpis['avg_hygiene'], 1) : '—' }} / {{ $kpis['avg_safety'] ? number_format($kpis['avg_safety'], 1) : '—' }}
                </span>
            </div>
        </section>

        <div class="grid grid-cols-2 lg:grid-cols-6 gap-4">
            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Shift Status') }}</div>
                @if ($profile->isCurrentlyLive())
                    <div class="text-lg font-bold text-emerald-600 dark:text-emerald-400 mt-1">● {{ __('Live Now') }}</div>
                    <div class="text-[11px] text-slate-500">{{ __('Closes') }} {{ $profile->live_until->diffForHumans() }}</div>
                @else
                    <div class="text-lg font-bold text-slate-700 dark:text-slate-300 mt-1">{{ __('Offline') }}</div>
                    <div class="text-[11px] text-slate-500">{{ __('Start shift below') }}</div>
                @endif
            </div>

            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('In-Stock Menu') }}</div>
                <div class="text-2xl font-bold text-slate-900 dark:text-slate-100 mt-1">{{ $kpis['available_menu'] }} / {{ $kpis['total_menu'] }}</div>
                <div class="text-[11px] text-slate-500">{{ __('BDT items live') }}</div>
            </div>

            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Hygiene & Safety') }}</div>
                <div class="text-2xl font-bold text-amber-600 dark:text-amber-400 mt-1">
                    {{ $kpis['avg_hygiene'] ? number_format($kpis['avg_hygiene'], 1) : '—' }} / {{ $kpis['avg_safety'] ? number_format($kpis['avg_safety'], 1) : '—' }}
                </div>
                <div class="text-[11px] text-slate-500">{{ $kpis['review_count'] }} {{ __('customer ratings') }}</div>
            </div>

            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Flash Deals') }}</div>
                <div class="text-2xl font-bold text-indigo-600 dark:text-indigo-400 mt-1">{{ $kpis['active_deals'] }}</div>
                <div class="text-[11px] text-slate-500">{{ $kpis['redeemed_deals'] }} {{ __('redeemed codes') }}</div>
            </div>

            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Event Booths') }}</div>
                <div class="text-2xl font-bold text-emerald-600 dark:text-emerald-400 mt-1">{{ $kpis['approved_booths'] }}</div>
                <div class="text-[11px] text-slate-500">{{ __('approved / paid') }}</div>
            </div>

            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Pickup Queue') }}</div>
                <div class="text-2xl font-bold text-indigo-600 dark:text-indigo-400 mt-1">{{ $kpis['active_queue'] }}</div>
                <div class="text-[11px] text-slate-500">{{ __('active tokens') }}</div>
            </div>

            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-4 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Bangla QR') }}</div>
                <div class="text-lg font-bold mt-1 {{ $profile->accepts_bangla_qr ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-500' }}">
                    {{ $profile->accepts_bangla_qr ? __('Enabled') : __('Off') }}
                </div>
                <a href="{{ route('vendor.profile.edit') }}" class="text-[11px] text-amber-700 dark:text-amber-400 hover:underline">{{ __('Configure QR') }} →</a>
            </div>
        </div>

        @include('vendor.partials.live-console')

        <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5 space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-bold text-slate-900 dark:text-slate-100">{{ __('Recent Customer Hygiene & Safety Feedback') }}</h2>
                <a href="{{ route('vendor.feedback') }}" class="text-xs font-semibold text-amber-700 dark:text-amber-400 hover:underline">{{ __('View all') }} →</a>
            </div>
            <div class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                @forelse ($recentFeedback as $review)
                    <div class="py-3 flex flex-wrap justify-between gap-2">
                        <div>
                            <div class="font-semibold text-slate-800 dark:text-slate-200">{{ $review->user?->name ?? __('Customer') }}</div>
                            @if ($review->comment)
                                <p class="text-xs text-slate-600 dark:text-slate-400 mt-0.5">{{ $review->comment }}</p>
                            @endif
                        </div>
                        <div class="text-xs text-right space-y-0.5">
                            <div class="font-semibold text-emerald-700 dark:text-emerald-300">{{ __('Hygiene') }}: {{ $review->hygiene_rating }}/5</div>
                            <div class="font-semibold text-indigo-700 dark:text-indigo-300">{{ __('Safety') }}: {{ $review->safety_rating }}/5</div>
                        </div>
                    </div>
                @empty
                    <p class="py-4 text-xs text-slate-500 dark:text-slate-400">{{ __('No customer ratings yet.') }}</p>
                @endforelse
            </div>
        </section>
    </div>
@endcomponent
