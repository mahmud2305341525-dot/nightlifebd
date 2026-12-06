@component('layouts.vendor-guest')
    {{-- Matching Account Portal Switcher --}}
    <div class="grid grid-cols-2 gap-1.5 p-1 rounded-xl bg-slate-100 dark:bg-slate-800/90 border border-slate-200 dark:border-slate-700/80 mb-5 text-xs font-bold" role="navigation" aria-label="{{ __('Account portal switcher') }}">
        <a href="{{ route('register') }}"
            class="py-2 px-3 rounded-lg text-slate-700 dark:text-slate-300 hover:bg-white dark:hover:bg-slate-700/70 text-center flex items-center justify-center gap-1.5 transition">
            <span>🌙</span>
            <span>{{ __('Nightlife User / Venue Owner') }}</span>
        </a>
        <a href="{{ route('vendor.register') }}"
            class="py-2 px-3 rounded-lg bg-amber-600 text-white shadow-sm text-center flex items-center justify-center gap-1.5"
            aria-current="page">
            <span>🛒</span>
            <span>{{ __('Street Vendor Portal') }}</span>
        </a>
    </div>

    <div class="mb-5">
        <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100">{{ __('Register Street / Pop-Up Stall') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">{{ __('Apply for a dedicated NightLifeBD vendor account. Accounts require moderator verification before going live.') }}</p>
    </div>

    <form method="POST" action="{{ route('vendor.register.store') }}" class="space-y-4">
        @csrf

        <div class="grid sm:grid-cols-2 gap-3">
            <div>
                <x-input-label for="stall_name" :value="__('Stall / Cart Name')" />
                <x-text-input id="stall_name" class="block mt-1 w-full" type="text" name="stall_name" :value="old('stall_name')" required />
                <x-input-error :messages="$errors->get('stall_name')" class="mt-1" />
            </div>

            <div>
                <x-input-label for="vendor_type" :value="__('Vendor Category')" />
                <select id="vendor_type" name="vendor_type" required class="block mt-1 w-full rounded-md border-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 text-sm shadow-sm focus:border-amber-500 focus:ring-amber-500">
                    @foreach ($vendorTypes as $typeKey => $typeLabel)
                        <option value="{{ $typeKey }}" @selected(old('vendor_type') === $typeKey)>{{ __($typeLabel) }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('vendor_type')" class="mt-1" />
            </div>
        </div>

        <div class="grid sm:grid-cols-2 gap-3">
            <div>
                <x-input-label for="phone" :value="__('Vendor Phone')" />
                <x-text-input id="phone" class="block mt-1 w-full" type="tel" name="phone" :value="old('phone')" required placeholder="+8801700000000" />
                <x-input-error :messages="$errors->get('phone')" class="mt-1" />
            </div>

            <div>
                <x-input-label for="service_area" :value="__('Primary Dhaka Area')" />
                <select id="service_area" name="service_area" required class="block mt-1 w-full rounded-md border-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 text-sm shadow-sm focus:border-amber-500 focus:ring-amber-500">
                    @foreach ($areas as $area)
                        <option value="{{ $area }}" @selected(old('service_area') === $area)>{{ $area }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('service_area')" class="mt-1" />
            </div>
        </div>

        <div>
            <x-input-label for="description" :value="__('Specialties / Notes (optional)')" />
            <textarea id="description" name="description" rows="2" class="block mt-1 w-full rounded-md border-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 text-sm shadow-sm focus:border-amber-500 focus:ring-amber-500" placeholder="{{ __('e.g. Charcoal beef chaap, tandoori tea, bKash/Nagad accepted') }}">{{ old('description') }}</textarea>
            <x-input-error :messages="$errors->get('description')" class="mt-1" />
        </div>

        <div class="grid sm:grid-cols-2 gap-3 pt-2 border-t border-slate-200 dark:border-slate-800">
            <div>
                <x-input-label for="name" :value="__('Operator Name')" />
                <x-text-input id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required autocomplete="name" />
                <x-input-error :messages="$errors->get('name')" class="mt-1" />
            </div>

            <div>
                <x-input-label for="email" :value="__('Email')" />
                <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autocomplete="username" />
                <x-input-error :messages="$errors->get('email')" class="mt-1" />
            </div>
        </div>

        <x-password-strength-fields />

        @if (config('services.turnstile.site_key'))
            @push('head')<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>@endpush
            <div class="mt-4 cf-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}"></div>
            <x-input-error :messages="$errors->get('captcha')" class="mt-2" />
        @endif

        <button type="submit" class="w-full py-2.5 px-4 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-semibold text-sm shadow-sm transition">
            {{ __('Submit Vendor Application') }}
        </button>

        <div class="flex items-center justify-between pt-2 text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('vendor.login') }}" class="underline font-semibold text-amber-700 dark:text-amber-400">{{ __('Already registered as a vendor?') }}</a>
            <a href="{{ route('register') }}" class="underline">{{ __('Regular user sign up') }}</a>
        </div>
    </form>
@endcomponent
