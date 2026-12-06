@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Live Shift Check-In') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Broadcast your tonight cart coordinates, closing countdown, and safety checklist.') }}</p>
    @endslot

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        @include('vendor.partials.live-console')
    </div>
@endcomponent
