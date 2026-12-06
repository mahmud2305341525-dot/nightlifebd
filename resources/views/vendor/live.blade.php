@component('layouts.vendor')
    @include('partials.leaflet')

    @slot('header')
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Live Shift Check-In') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Pin your exact Dhaka stall spot, check nearby concert footfall, and broadcast live kitchen updates.') }}</p>
            </div>
            <div class="flex items-center gap-2 text-xs">
                <a href="{{ route('vendor.orders.index') }}" class="px-3 py-1.5 rounded-lg border border-indigo-300 dark:border-indigo-700 text-indigo-700 dark:text-indigo-300 font-semibold hover:bg-indigo-50 dark:hover:bg-indigo-950/50">{{ __('Pickup Queue') }}</a>
                <a href="{{ route('vendor.counter-kit') }}" class="px-3 py-1.5 rounded-lg border border-amber-300 dark:border-amber-700 text-amber-800 dark:text-amber-300 font-semibold hover:bg-amber-50 dark:hover:bg-amber-950/40">{{ __('Counter QR Kit') }}</a>
            </div>
        </div>
    @endslot

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        @include('vendor.partials.live-console', [
            'showLiveMap' => true,
            'concertRadarEvents' => $concertRadarEvents ?? collect(),
            'closestConcerts' => $closestConcerts ?? collect(),
        ])
    </div>
@endcomponent
