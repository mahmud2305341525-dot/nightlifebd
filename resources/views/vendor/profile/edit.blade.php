@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Vendor Stall Profile & Password') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Update your cart details, safety badges, or rotate your vendor account password.') }}</p>
    @endslot

    @php
        $selectedBadges = old('safety_badges', $profile->safety_badges ?? []);
    @endphp

    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <form method="POST" action="{{ route('vendor.profile.update') }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 shadow-sm space-y-4">
            @csrf
            @method('PATCH')
            <h2 class="text-base font-bold text-slate-900 dark:text-slate-100">{{ __('Stall & Operator Details') }}</h2>

            <div class="grid sm:grid-cols-2 gap-4 text-xs">
                <div>
                    <label class="block font-semibold mb-1">{{ __('Operator Name') }}</label>
                    <input type="text" name="name" value="{{ old('name', $user->name) }}" required class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                </div>
                <div>
                    <label class="block font-semibold mb-1">{{ __('Stall / Cart Name') }}</label>
                    <input type="text" name="stall_name" value="{{ old('stall_name', $profile->stall_name) }}" required class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                </div>
                <div>
                    <label class="block font-semibold mb-1">{{ __('Vendor Category') }}</label>
                    <select name="vendor_type" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                        @foreach ($vendorTypes as $typeKey => $typeLabel)
                            <option value="{{ $typeKey }}" @selected(old('vendor_type', $profile->vendor_type) === $typeKey)>{{ __($typeLabel) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block font-semibold mb-1">{{ __('Vendor Phone') }}</label>
                    <input type="tel" name="phone" value="{{ old('phone', $profile->phone) }}" required class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                </div>
                <div>
                    <label class="block font-semibold mb-1">{{ __('Primary Dhaka Area') }}</label>
                    <select name="service_area" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                        @foreach ($areas as $area)
                            <option value="{{ $area }}" @selected(old('service_area', $profile->service_area) === $area)>{{ $area }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="text-xs">
                <label class="block font-semibold mb-1">{{ __('Specialties / Notes') }}</label>
                <textarea name="description" rows="2" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">{{ old('description', $profile->description) }}</textarea>
            </div>

            <div class="flex flex-wrap gap-2 text-xs">
                @foreach ($safetyBadges as $badgeKey => $badgeLabel)
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/70">
                        <input type="checkbox" name="safety_badges[]" value="{{ $badgeKey }}" @checked(in_array($badgeKey, $selectedBadges, true)) class="rounded text-amber-600">
                        <span>{{ __($badgeLabel) }}</span>
                    </label>
                @endforeach
            </div>

            <button type="submit" class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-bold text-xs">{{ __('Save Profile') }}</button>
        </form>

        <form method="POST" action="{{ route('vendor.password.update') }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 shadow-sm space-y-4">
            @csrf
            @method('PUT')
            <h2 class="text-base font-bold text-slate-900 dark:text-slate-100">{{ __('Update Password') }}</h2>

            <div>
                <x-input-label for="current_password" :value="__('Current Password')" />
                <x-text-input id="current_password" name="current_password" type="password" class="mt-1 block w-full" autocomplete="current-password" />
                <x-input-error :messages="$errors->updatePassword->get('current_password')" class="mt-2" />
            </div>

            <x-password-strength-fields />
            <x-input-error :messages="$errors->updatePassword->get('password')" class="mt-1" />

            <button type="submit" class="px-4 py-2 rounded-xl bg-slate-900 dark:bg-indigo-600 text-white font-bold text-xs">{{ __('Update Password') }}</button>
        </form>
    </div>
@endcomponent
