@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Night Flash Deals & Claim Redemption') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Launch time-boxed night promos and verify customer VND-XXXXXX claim codes at your cart.') }}</p>
    @endslot

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <div class="grid lg:grid-cols-2 gap-6">
            <form method="POST" action="{{ route('vendor.deals.store') }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm space-y-3 text-xs">
                @csrf
                <h2 class="font-bold text-sm text-slate-900 dark:text-slate-100">{{ __('Launch Flash Deal') }}</h2>
                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Deal Title') }} *</label>
                        <input type="text" name="title" required placeholder="{{ __('e.g. Late-Night Chaap Combo') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Discount Badge') }} *</label>
                        <input type="text" name="discount_label" required placeholder="{{ __('e.g. 20% OFF / Free Tea') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    </div>
                </div>
                <div>
                    <label class="block font-semibold mb-1">{{ __('Details (optional)') }}</label>
                    <input type="text" name="description" placeholder="{{ __('Valid for walk-in orders after 9 PM') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                </div>
                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Duration (Hours)') }} *</label>
                        <select name="duration_hours" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                            @foreach ([2, 4, 6, 12, 24, 48] as $hrs)
                                <option value="{{ $hrs }}" @selected($hrs === 6)>{{ $hrs }} {{ __('hours') }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Max Claims (optional)') }}</label>
                        <input type="number" name="max_claims" min="1" placeholder="50" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    </div>
                </div>
                <button type="submit" class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-bold">{{ __('Publish Flash Deal') }}</button>
            </form>

            <form method="POST" action="{{ route('vendor.deals.redeem') }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm space-y-3 text-xs">
                @csrf
                <h2 class="font-bold text-sm text-slate-900 dark:text-slate-100">{{ __('Redeem Customer Deal Code') }}</h2>
                <p class="text-slate-500 dark:text-slate-400">{{ __('Enter the VND-XXXXXX code shown on a customer’s phone.') }}</p>
                <input type="text" name="claim_code" required placeholder="VND-XXXXXX" class="w-full font-mono uppercase tracking-wider rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-sm">
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold">{{ __('Verify & Redeem Code') }}</button>
            </form>
        </div>

        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($deals as $deal)
                <div class="p-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="font-bold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                            <span>{{ $deal->title }}</span>
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-indigo-100 dark:bg-indigo-950 text-indigo-800 dark:text-indigo-300">{{ $deal->discount_label }}</span>
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            {{ __('Ends') }} {{ $deal->ends_at->format('d M, h:i A') }} · {{ $deal->claims_count }} {{ __('claims') }} ({{ $deal->redeemed_count }} {{ __('redeemed') }})
                        </div>
                    </div>
                    <form method="POST" action="{{ route('vendor.deals.toggle', $deal) }}">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-bold {{ $deal->is_active ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-200 text-slate-700 dark:bg-slate-800 dark:text-slate-300' }}">
                            {{ $deal->is_active ? __('Active') : __('Paused') }}
                        </button>
                    </form>
                </div>
            @empty
                <div class="p-6 text-center text-xs text-slate-500 dark:text-slate-400">{{ __('No flash deals created yet.') }}</div>
            @endforelse
        </div>
    </div>
@endcomponent
