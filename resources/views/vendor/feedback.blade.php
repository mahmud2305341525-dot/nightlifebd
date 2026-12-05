@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Customer Hygiene & Safety Feedback') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Read-only customer scores and comments submitted for your stall.') }}</p>
    @endslot

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <div class="grid sm:grid-cols-2 gap-4">
            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-5 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Average Hygiene Rating') }}</div>
                <div class="text-3xl font-bold text-emerald-600 dark:text-emerald-400 mt-1">{{ $avgHygiene ? number_format($avgHygiene, 1).' / 5' : '—' }}</div>
            </div>
            <div class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-5 shadow-sm">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ __('Average Night-Safety Rating') }}</div>
                <div class="text-3xl font-bold text-indigo-600 dark:text-indigo-400 mt-1">{{ $avgSafety ? number_format($avgSafety, 1).' / 5' : '—' }}</div>
            </div>
        </div>

        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($reviews as $review)
                <div class="p-4 flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="font-semibold text-slate-900 dark:text-slate-100">{{ $review->user?->name ?? __('Customer') }}</div>
                        <div class="text-[11px] text-slate-400">{{ $review->created_at->diffForHumans() }}</div>
                        @if ($review->comment)
                            <p class="text-sm text-slate-700 dark:text-slate-300 mt-2">{{ $review->comment }}</p>
                        @endif
                    </div>
                    <div class="text-xs text-right space-y-1">
                        <span class="block px-2.5 py-1 rounded-full bg-emerald-50 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300 font-semibold">
                            {{ __('Hygiene') }}: {{ $review->hygiene_rating }}/5
                        </span>
                        <span class="block px-2.5 py-1 rounded-full bg-indigo-50 dark:bg-indigo-950/60 text-indigo-800 dark:text-indigo-300 font-semibold">
                            {{ __('Safety') }}: {{ $review->safety_rating }}/5
                        </span>
                    </div>
                </div>
            @empty
                <div class="p-6 text-center text-xs text-slate-500 dark:text-slate-400">{{ __('No customer feedback submitted yet.') }}</div>
            @endforelse
        </div>

        <div>{{ $reviews->links() }}</div>
    </div>
@endcomponent
