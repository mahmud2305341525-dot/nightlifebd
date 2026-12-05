<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <a href="{{ route('vendors.index') }}" class="text-xs text-indigo-600 dark:text-indigo-400 hover:underline">← {{ __('Back to Street Vendors') }}</a>
                <h1 class="font-bold text-xl text-slate-900 dark:text-slate-100 mt-1">{{ $vendor->stall_name }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ $vendor->typeLabel() }} · 📍 {{ $vendor->live_area_label ?: $vendor->service_area }}</p>
            </div>
            @if ($routeLat !== null && $routeLng !== null)
                <a href="{{ route('route.index', ['to_lat' => $routeLat, 'to_lng' => $routeLng, 'venue_name' => $vendor->stall_name]) }}"
                   class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold shadow-sm transition">
                    🧭 {{ __('Get Safe Route Here') }}
                </a>
            @endif
        </div>
    </x-slot>

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm flex flex-wrap items-center justify-between gap-4">
            <div class="space-y-2">
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    @if ($vendor->isCurrentlyLive())
                        <span class="px-3 py-1 rounded-full font-bold bg-emerald-100 dark:bg-emerald-950/70 text-emerald-800 dark:text-emerald-300">
                            ● {{ __('Live Tonight until :t', ['t' => $vendor->live_until->format('h:i A')]) }}
                        </span>
                        @if ($vendor->live_crowd_level)
                            <span class="px-2.5 py-1 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-semibold">
                                {{ __('Crowd') }}: {{ __(ucfirst($vendor->live_crowd_level)) }}
                            </span>
                        @endif
                    @else
                        <span class="px-3 py-1 rounded-full font-semibold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400">
                            {{ __('Currently Offline') }}
                        </span>
                    @endif
                </div>
                @if ($vendor->description)
                    <p class="text-sm text-slate-600 dark:text-slate-300">{{ $vendor->description }}</p>
                @endif
                @if (!empty($vendor->safety_badges))
                    <div class="flex flex-wrap gap-1.5 pt-1">
                        @foreach ($vendor->safety_badges as $b)
                            @if (isset($safetyBadges[$b]))
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-50 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 border border-amber-200 dark:border-amber-800">
                                    ✓ {{ __($safetyBadges[$b]) }}
                                </span>
                            @endif
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="flex gap-4 text-center text-xs shrink-0">
                <div class="px-4 py-2 rounded-xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800">
                    <div class="text-xl font-bold text-emerald-700 dark:text-emerald-300">{{ $avgHygiene ? number_format($avgHygiene, 1) : '—' }}</div>
                    <div class="text-emerald-700 dark:text-emerald-400">{{ __('Hygiene') }}</div>
                </div>
                <div class="px-4 py-2 rounded-xl bg-indigo-50 dark:bg-indigo-950/40 border border-indigo-200 dark:border-indigo-800">
                    <div class="text-xl font-bold text-indigo-700 dark:text-indigo-300">{{ $avgSafety ? number_format($avgSafety, 1) : '—' }}</div>
                    <div class="text-indigo-700 dark:text-indigo-400">{{ __('Night Safety') }}</div>
                </div>
            </div>
        </div>

        <div class="grid lg:grid-cols-2 gap-6">
            {{-- BDT Menu --}}
            <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm space-y-3">
                <h2 class="font-bold text-base text-slate-900 dark:text-slate-100">🍽️ {{ __('Menu (BDT)') }}</h2>
                <div class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                    @forelse ($vendor->menuItems as $item)
                        <div class="py-2.5 flex items-center justify-between gap-3 {{ $item->is_available ? '' : 'opacity-50' }}">
                            <div>
                                <div class="font-semibold text-slate-900 dark:text-slate-100">
                                    {{ $item->name }}
                                    @if ($item->is_featured)
                                        <span class="ms-1 text-[10px] px-1.5 py-0.5 rounded bg-amber-100 dark:bg-amber-950 text-amber-800 dark:text-amber-300 font-bold">{{ __('Featured') }}</span>
                                    @endif
                                </div>
                                <div class="text-xs text-slate-500 dark:text-slate-400">{{ $item->category ?: __('Special') }}</div>
                            </div>
                            <div class="text-right">
                                <div class="font-bold text-slate-900 dark:text-slate-100">৳{{ number_format($item->price_bdt) }}</div>
                                <div class="text-[11px] {{ $item->is_available ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">
                                    {{ $item->is_available ? __('Available') : __('Sold Out') }}
                                </div>
                            </div>
                        </div>
                    @empty
                        <p class="py-4 text-xs text-slate-500">{{ __('No menu items listed yet.') }}</p>
                    @endforelse
                </div>
            </section>

            {{-- Active Flash Deals --}}
            <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm space-y-3">
                <h2 class="font-bold text-base text-slate-900 dark:text-slate-100">⚡ {{ __('Night Flash Deals') }}</h2>
                <div class="space-y-3">
                    @forelse ($vendor->deals as $deal)
                        @php $claimed = $myClaims->get($deal->id); @endphp
                        <div class="rounded-xl border border-indigo-200 dark:border-indigo-800/70 bg-indigo-50/40 dark:bg-indigo-950/30 p-4 space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <div class="font-bold text-slate-900 dark:text-slate-100">{{ $deal->title }}</div>
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-indigo-600 text-white">{{ $deal->discount_label }}</span>
                            </div>
                            @if ($deal->description)
                                <p class="text-xs text-slate-600 dark:text-slate-400">{{ $deal->description }}</p>
                            @endif
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs">
                                <span class="text-slate-500 dark:text-slate-400">{{ __('Ends') }} {{ $deal->ends_at->diffForHumans() }}</span>
                                @if ($claimed)
                                    <span class="font-mono font-bold px-3 py-1 rounded-lg bg-emerald-100 dark:bg-emerald-950 text-emerald-800 dark:text-emerald-300 border border-emerald-300 dark:border-emerald-700">
                                        {{ __('Code') }}: {{ $claimed->claim_code }} ({{ __(ucfirst($claimed->status)) }})
                                    </span>
                                @elseif (auth()->check() && ! auth()->user()->hasRole('vendor'))
                                    <form method="POST" action="{{ route('vendors.deals.claim', $deal) }}">
                                        @csrf
                                        <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white font-bold">
                                            {{ __('Claim Deal Code') }}
                                        </button>
                                    </form>
                                @elseif (! auth()->check())
                                    <a href="{{ route('login') }}" class="text-indigo-600 dark:text-indigo-400 font-semibold underline">{{ __('Log in to claim') }}</a>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="py-4 text-xs text-slate-500">{{ __('No active flash deals right now.') }}</p>
                    @endforelse
                </div>
            </section>
        </div>

        {{-- Hygiene & Safety Reviews --}}
        <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm space-y-5">
            <h2 class="font-bold text-base text-slate-900 dark:text-slate-100">{{ __('Customer Hygiene & Night-Safety Ratings') }}</h2>

            @if (auth()->check() && ! auth()->user()->hasRole('vendor'))
                <form method="POST" action="{{ route('vendors.reviews.store', $vendor) }}" class="rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/40 p-4 grid sm:grid-cols-4 gap-3 items-end text-xs">
                    @csrf
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Hygiene Rating (1–5)') }}</label>
                        <select name="hygiene_rating" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                            @for ($r = 5; $r >= 1; $r--)
                                <option value="{{ $r }}" @selected((int) old('hygiene_rating', $myReview?->hygiene_rating ?? 5) === $r)>{{ $r }} ★</option>
                            @endfor
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Night Safety Rating (1–5)') }}</label>
                        <select name="safety_rating" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                            @for ($r = 5; $r >= 1; $r--)
                                <option value="{{ $r }}" @selected((int) old('safety_rating', $myReview?->safety_rating ?? 5) === $r)>{{ $r }} ★</option>
                            @endfor
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Comment (optional)') }}</label>
                        <input type="text" name="comment" value="{{ old('comment', $myReview?->comment) }}" placeholder="{{ __('Clean prep, well-lit corner') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    </div>
                    <button type="submit" class="py-2 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold">
                        {{ $myReview ? __('Update Rating') : __('Submit Rating') }}
                    </button>
                </form>
            @endif

            <div class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                @forelse ($vendor->reviews as $review)
                    <div class="py-3 flex flex-wrap justify-between gap-2">
                        <div>
                            <div class="font-semibold text-slate-900 dark:text-slate-100">{{ $review->user?->name ?? __('Customer') }}</div>
                            @if ($review->comment)
                                <p class="text-xs text-slate-600 dark:text-slate-400 mt-0.5">{{ $review->comment }}</p>
                            @endif
                        </div>
                        <div class="text-xs space-x-2">
                            <span class="px-2 py-0.5 rounded bg-emerald-100 dark:bg-emerald-950 text-emerald-800 dark:text-emerald-300 font-semibold">{{ __('Hygiene') }}: {{ $review->hygiene_rating }}/5</span>
                            <span class="px-2 py-0.5 rounded bg-indigo-100 dark:bg-indigo-950 text-indigo-800 dark:text-indigo-300 font-semibold">{{ __('Safety') }}: {{ $review->safety_rating }}/5</span>
                        </div>
                    </div>
                @empty
                    <p class="py-4 text-xs text-slate-500">{{ __('No reviews yet.') }}</p>
                @endforelse
            </div>
        </section>
    </div>
</x-app-layout>
