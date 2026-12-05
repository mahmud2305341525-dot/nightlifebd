<x-guest-layout>
    <form method="POST" action="{{ route('register') }}" x-data="{ accountType: '{{ old('account_type', 'user') }}' }">
        @csrf

        <div class="mt-2">
            <x-input-label :value="__('Account type')" />
            <div class="mt-2 grid grid-cols-2 gap-2">
                <label class="cursor-pointer rounded-lg border p-3 text-sm dark:border-slate-700" :class="accountType === 'user' ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-950' : ''">
                    <input type="radio" name="account_type" value="user" x-model="accountType" class="mr-2">
                    {{ __('Normal user') }}
                </label>
                <label class="cursor-pointer rounded-lg border p-3 text-sm dark:border-slate-700" :class="accountType === 'venue_owner' ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-950' : ''">
                    <input type="radio" name="account_type" value="venue_owner" x-model="accountType" class="mr-2">
                    {{ __('Venue owner') }}
                </label>
            </div>
            <x-input-error :messages="$errors->get('account_type')" class="mt-2" />
        </div>

        <div x-show="accountType === 'venue_owner'" x-cloak class="mt-4 space-y-4">
            <div>
                <x-input-label for="business_name" :value="__('Business / venue name')" />
                <x-text-input id="business_name" class="block mt-1 w-full" type="text" name="business_name" :value="old('business_name')" autocomplete="organization" />
                <x-input-error :messages="$errors->get('business_name')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="phone" :value="__('Business phone')" />
                <x-text-input id="phone" class="block mt-1 w-full" type="tel" name="phone" :value="old('phone')" autocomplete="tel" />
                <x-input-error :messages="$errors->get('phone')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="trade_license_no" :value="__('Trade licence no. (optional)')" />
                <x-text-input id="trade_license_no" class="block mt-1 w-full" type="text" name="trade_license_no" :value="old('trade_license_no')" />
            </div>
            <div>
                <x-input-label for="business_address" :value="__('Business address (optional)')" />
                <x-text-input id="business_address" class="block mt-1 w-full" type="text" name="business_address" :value="old('business_address')" autocomplete="street-address" />
            </div>
        </div>

        <!-- Name -->
        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div class="mt-4">
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password & Confirmation with Real-Time Strength Feedback -->
        <x-password-strength-fields />

        @if (config('services.turnstile.site_key'))
            @push('head')<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>@endpush
            <div class="mt-4 cf-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}"></div>
            <x-input-error :messages="$errors->get('captcha')" class="mt-2" />
        @endif

        <div class="flex items-center justify-end mt-4">
            <a class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500" href="{{ route('login') }}">
                {{ __('Already registered?') }}
            </a>

            <x-primary-button class="ms-4">
                {{ __('Register') }}
            </x-primary-button>
        </div>

        <div class="mt-4 pt-3 border-t border-slate-200 dark:border-slate-800 text-center text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('vendor.register') }}" class="font-medium text-amber-700 dark:text-amber-400 hover:underline">
                {{ __('Running a street food cart or pop-up stall? Go to Vendor Portal →') }}
            </a>
        </div>
    </form>
</x-guest-layout>
