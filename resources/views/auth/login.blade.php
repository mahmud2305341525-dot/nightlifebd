<x-guest-layout>
    {{-- Prominent Account Type Switcher --}}
    <div class="grid grid-cols-2 gap-1.5 p-1 rounded-xl bg-slate-100 dark:bg-slate-800/90 border border-slate-200 dark:border-slate-700/80 mb-5 text-xs font-bold" role="navigation" aria-label="{{ __('Account portal switcher') }}">
        <a href="{{ route('login') }}"
            class="py-2 px-3 rounded-lg bg-indigo-600 text-white shadow-sm text-center flex items-center justify-center gap-1.5"
            aria-current="page">
            <span>🌙</span>
            <span>{{ __('Nightlife User / Venue Owner') }}</span>
        </a>
        <a href="{{ route('vendor.login') }}"
            class="py-2 px-3 rounded-lg text-slate-700 dark:text-amber-300 hover:bg-amber-50 dark:hover:bg-slate-700/70 text-center flex items-center justify-center gap-1.5 transition">
            <span>🛒</span>
            <span>{{ __('Street Vendor Portal') }}</span>
        </a>
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}">
        @csrf

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="current-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div class="block mt-4">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded border-gray-300 dark:border-slate-700 dark:bg-slate-800 text-indigo-600 shadow-sm focus:ring-indigo-500" name="remember">
                <span class="ms-2 text-sm text-gray-600 dark:text-slate-400">{{ __('Remember me') }}</span>
            </label>
        </div>

        <div class="flex items-center justify-end mt-4">
            @if (Route::has('password.request'))
                <a class="underline text-sm text-gray-600 dark:text-slate-400 hover:text-gray-900 dark:hover:text-slate-200 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500" href="{{ route('password.request') }}">
                    {{ __('Forgot your password?') }}
                </a>
            @endif

            <x-primary-button class="ms-3">
                {{ __('Log in') }}
            </x-primary-button>
        </div>
    </form>

    <div class="mt-5 pt-4 border-t border-slate-200 dark:border-slate-800">
        <a href="{{ route('vendor.login') }}"
            class="flex items-center justify-between gap-2 rounded-xl border border-amber-200 dark:border-amber-800/70 bg-amber-50/70 dark:bg-amber-950/30 hover:bg-amber-100/80 dark:hover:bg-amber-950/50 px-3.5 py-2.5 text-xs transition">
            <span class="text-slate-700 dark:text-slate-300">{{ __('Running a street food cart or pop-up stall?') }}</span>
            <span class="font-bold text-amber-700 dark:text-amber-300 shrink-0">{{ __('Vendor Portal') }} →</span>
        </a>
    </div>
</x-guest-layout>
