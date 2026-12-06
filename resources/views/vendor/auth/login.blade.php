@component('layouts.vendor-guest')
    {{-- Matching Account Type Switcher --}}
    <div class="grid grid-cols-2 gap-1.5 p-1 rounded-xl bg-slate-100 dark:bg-slate-800/90 border border-slate-200 dark:border-slate-700/80 mb-5 text-xs font-bold" role="navigation" aria-label="{{ __('Account portal switcher') }}">
        <a href="{{ route('login') }}"
            class="py-2 px-3 rounded-lg text-slate-700 dark:text-slate-300 hover:bg-white dark:hover:bg-slate-700/70 text-center flex items-center justify-center gap-1.5 transition">
            <span>🌙</span>
            <span>{{ __('Nightlife User / Venue Owner') }}</span>
        </a>
        <a href="{{ route('vendor.login') }}"
            class="py-2 px-3 rounded-lg bg-amber-600 text-white shadow-sm text-center flex items-center justify-center gap-1.5"
            aria-current="page">
            <span>🛒</span>
            <span>{{ __('Street Vendor Portal') }}</span>
        </a>
    </div>

    <div class="mb-5">
        <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100">{{ __('Vendor Portal Sign In') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">{{ __('Sign in to manage your live shift, BDT menu, flash deals, and event booths.') }}</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('vendor.login.store') }}" class="space-y-4">
        @csrf

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password" :value="__('Password')" />
            <x-text-input id="password" class="block mt-1 w-full" type="password" name="password" required autocomplete="current-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="flex items-center justify-between pt-1">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 text-amber-600 shadow-sm focus:ring-amber-500" name="remember">
                <span class="ms-2 text-xs text-slate-600 dark:text-slate-400">{{ __('Remember me') }}</span>
            </label>
            <a href="{{ route('vendor.register') }}" class="text-xs font-semibold text-amber-700 dark:text-amber-400 hover:underline">
                {{ __('Register your stall') }} →
            </a>
        </div>

        <button type="submit" class="w-full py-2.5 px-4 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-semibold text-sm shadow-sm transition">
            {{ __('Sign in to Vendor Portal') }}
        </button>

        <div class="pt-3 border-t border-slate-200 dark:border-slate-800 text-center text-xs text-slate-500 dark:text-slate-400">
            {{ __('Looking for NightLifeBD consumer features?') }}
            <a href="{{ route('login') }}" class="underline font-semibold text-indigo-600 dark:text-indigo-400">{{ __('Regular user login') }}</a>
        </div>
    </form>
@endcomponent
