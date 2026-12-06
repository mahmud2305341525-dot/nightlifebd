<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="font-bold text-xl text-slate-900 dark:text-slate-100">🛒 {{ __('Dhaka Street Food & Pop-Up Vendors') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Verified carts and pop-ups with live evening locations, BDT menus, flash deals, and hygiene/safety scores.') }}</p>
            </div>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <form method="GET" action="{{ route('vendors.index') }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm grid sm:grid-cols-2 lg:grid-cols-6 gap-3 text-xs items-end">
            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Search Stall') }}</label>
                <input type="text" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('e.g. Chaap, Tea, Coffee') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
            </div>

            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Category') }}</label>
                <select name="vendor_type" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    <option value="">{{ __('All Types') }}</option>
                    @foreach ($vendorTypes as $typeKey => $typeLabel)
                        <option value="{{ $typeKey }}" @selected(($filters['vendor_type'] ?? '') === $typeKey)>{{ __($typeLabel) }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Dhaka Area') }}</label>
                <select name="area" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    <option value="">{{ __('All Areas') }}</option>
                    @foreach ($areas as $area)
                        <option value="{{ $area }}" @selected(($filters['area'] ?? '') === $area)>{{ $area }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Max Item Budget (BDT)') }}</label>
                <input type="number" name="max_budget" min="10" value="{{ $filters['max_budget'] ?? '' }}" placeholder="250" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
            </div>

            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Safety Badge') }}</label>
                <select name="badge" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    <option value="">{{ __('Any Badge') }}</option>
                    @foreach ($safetyBadges as $badgeKey => $badgeLabel)
                        <option value="{{ $badgeKey }}" @selected(($filters['badge'] ?? '') === $badgeKey)>{{ __($badgeLabel) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="flex flex-col gap-2">
                <label class="inline-flex items-center gap-2 font-semibold text-slate-700 dark:text-slate-300 cursor-pointer">
                    <input type="checkbox" name="live" value="1" @checked(!empty($filters['live'])) class="rounded text-emerald-600">
                    <span>{{ __('Live Tonight Only') }}</span>
                </label>
                <label class="inline-flex items-center gap-2 font-semibold text-slate-700 dark:text-slate-300 cursor-pointer">
                    <input type="checkbox" name="bangla_qr" value="1" @checked(!empty($filters['bangla_qr'])) class="rounded text-indigo-600">
                    <span>{{ __('Bangla QR / Cashless') }}</span>
                </label>
                <button type="submit" class="w-full py-2 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white font-bold">{{ __('Filter Vendors') }}</button>
            </div>
        </form>

        <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-5">
            @forelse ($vendors as $vendor)
                @php
                    $isLive = $vendor->isCurrentlyLive();
                    $minPrice = $vendor->menuItems->min('price_bdt');
                @endphp
                <a href="{{ route('vendors.show', $vendor) }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 hover:border-amber-400 dark:hover:border-amber-600 rounded-2xl p-5 shadow-sm transition flex flex-col justify-between gap-4">
                    <div class="space-y-2.5">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <h2 class="font-bold text-base text-slate-900 dark:text-slate-100">{{ $vendor->stall_name }}</h2>
                                <div class="text-xs text-slate-500 dark:text-slate-400">
                                    {{ $vendor->typeLabel() }} · 📍 {{ $vendor->live_area_label ?: $vendor->service_area }}
                                </div>
                            </div>
                            @if ($isLive)
                                <div class="flex flex-wrap items-center justify-end gap-1.5 shrink-0">
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">● {{ __('Live') }}</span>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-900 dark:bg-amber-950/70 dark:text-amber-300">
                                        ~{{ $vendor->prep_time_minutes ?? 10 }} {{ __('min prep') }}
                                    </span>
                                </div>
                            @else
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400 shrink-0">{{ __('Offline') }}</span>
                            @endif
                        </div>

                        @if ($vendor->description)
                            <p class="text-xs text-slate-600 dark:text-slate-400 line-clamp-2">{{ $vendor->description }}</p>
                        @endif

                        @if ($vendor->accepts_bangla_qr || !empty($vendor->safety_badges))
                            <div class="flex flex-wrap gap-1.5">
                                @if ($vendor->accepts_bangla_qr)
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800">
                                        💳 {{ __('Bangla QR Accepted') }}
                                    </span>
                                @endif
                                @foreach (($vendor->safety_badges ?? []) as $b)
                                    @if (isset($safetyBadges[$b]))
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-amber-50 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 border border-amber-200 dark:border-amber-800">
                                            {{ __($safetyBadges[$b]) }}
                                        </span>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <div class="pt-3 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between text-xs text-slate-600 dark:text-slate-300">
                        <div>
                            @if ($minPrice)
                                <span class="font-bold text-slate-900 dark:text-slate-100">{{ __('From ৳:p', ['p' => number_format($minPrice)]) }}</span>
                            @else
                                <span>{{ __('Menu pending') }}</span>
                            @endif
                            @if ($vendor->active_deals_count > 0)
                                · <span class="font-bold text-indigo-600 dark:text-indigo-400">{{ $vendor->active_deals_count }} {{ __('deal(s)') }}</span>
                            @endif
                        </div>
                        <div class="font-semibold">
                            🧼 {{ $vendor->averageHygieneRating() ? number_format($vendor->averageHygieneRating(), 1) : '—' }} · 🛡️ {{ $vendor->averageSafetyRating() ? number_format($vendor->averageSafetyRating(), 1) : '—' }}
                        </div>
                    </div>
                </a>
            @empty
                <div class="md:col-span-2 lg:col-span-3 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-8 text-center text-sm text-slate-500 dark:text-slate-400">
                    {{ __('No approved street vendors match your current filters.') }}
                </div>
            @endforelse
        </div>

        <div>{{ $vendors->links() }}</div>
    </div>
</x-app-layout>
