@component('layouts.vendor')
    @slot('header')
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Vendor Stall Profile & Password') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Update your cart details, safety badges, or rotate your vendor account password.') }}</p>
            </div>
            <a href="{{ route('vendor.counter-kit') }}" class="px-3.5 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-xs font-bold shadow-sm transition">
                🖨️ {{ __('Counter QR Kit') }}
            </a>
        </div>
    @endslot

    @php
        $selectedBadges = old('safety_badges', $profile->safety_badges ?? []);
    @endphp

    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <form method="POST" action="{{ route('vendor.profile.update') }}" enctype="multipart/form-data" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 shadow-sm space-y-4">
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

            <div class="pt-4 border-t border-slate-100 dark:border-slate-800 space-y-3 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-bold text-sm text-slate-900 dark:text-slate-100">💳 {{ __('Bangla QR Digital Counter') }}</h3>
                    <a href="{{ route('vendor.counter-kit') }}" class="text-xs font-bold text-amber-700 dark:text-amber-400 hover:underline">🖨️ {{ __('Open Printable Counter QR Kit') }} →</a>
                </div>
                <label class="inline-flex items-center gap-2 font-semibold text-slate-700 dark:text-slate-200 cursor-pointer">
                    <input type="checkbox" name="accepts_bangla_qr" value="1" @checked(old('accepts_bangla_qr', $profile->accepts_bangla_qr)) class="rounded text-emerald-600">
                    <span>{{ __('Bangla QR Accepted') }}</span>
                </label>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Bangla QR Merchant Label') }}</label>
                        <input type="text" name="bangla_qr_merchant_label" value="{{ old('bangla_qr_merchant_label', $profile->bangla_qr_merchant_label) }}" placeholder="{{ __('e.g. Bihari Kebab — Bangla QR') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">{{ __('Upload Bangla QR Image (JPG/PNG/WEBP, max 2 MB)') }}</label>
                        <input type="file" name="bangla_qr_image" accept=".jpg,.jpeg,.png,.webp" class="block w-full text-xs text-slate-600 dark:text-slate-300">
                    </div>
                </div>

                @if ($profile->bangla_qr_image_path)
                    <div class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700">
                        <img src="{{ asset('storage/'.$profile->bangla_qr_image_path) }}" alt="{{ __('Bangla QR') }}" class="w-16 h-16 object-contain rounded-lg bg-white border border-slate-200">
                        <div class="text-xs text-slate-600 dark:text-slate-300">
                            <div class="font-semibold">{{ __('Current QR Code Uploaded') }}</div>
                            <div>{{ $profile->bangla_qr_merchant_label ?: $profile->stall_name }}</div>
                        </div>
                    </div>
                @endif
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

        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 shadow-sm space-y-4">
            <div>
                <h2 class="text-base font-bold text-slate-900 dark:text-slate-100">📦 {{ __('Data Portability & Privacy') }}</h2>
                <p class="mt-1 text-xs text-slate-600 dark:text-slate-400">
                    {{ __('Download a portable JSON archive of your vendor profile, menu, flash deals, booth applications, pickup queue tokens, and account details.') }}
                </p>
            </div>
            <form method="POST" action="{{ route('vendor.privacy.export.confirmed') }}" class="space-y-3 max-w-md">
                @csrf
                <div>
                    <x-input-label for="vendor_export_current_password" :value="__('Confirm current password to export')" />
                    <x-text-input id="vendor_export_current_password" name="current_password" type="password" class="mt-1 block w-full text-xs" autocomplete="current-password" required />
                    <x-input-error :messages="$errors->get('current_password')" class="mt-1" />
                </div>
                <button type="submit" class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-white font-bold text-xs">
                    ⬇️ {{ __('Download My Data (JSON)') }}
                </button>
            </form>
        </div>

        <div class="bg-white dark:bg-slate-900 border border-rose-200 dark:border-rose-900/60 rounded-2xl p-6 shadow-sm space-y-4">
            <div>
                <h2 class="text-base font-bold text-rose-700 dark:text-rose-400">{{ __('Delete Vendor Account') }}</h2>
                <p class="mt-1 text-xs text-slate-600 dark:text-slate-400">
                    {{ __('Permanently deletes your login credentials and private contact data while archiving booth fee settlements and pickup order records as required for audit integrity.') }}
                </p>
            </div>
            <form method="POST" action="{{ route('vendor.privacy.destroy') }}" class="space-y-3 max-w-md" onsubmit="return confirm(@json(__('Are you sure you want to delete your vendor account?')))">
                @csrf
                @method('DELETE')
                <div>
                    <x-input-label for="vendor_delete_password" :value="__('Password')" />
                    <x-text-input id="vendor_delete_password" name="password" type="password" class="mt-1 block w-full text-xs" autocomplete="current-password" required />
                    <x-input-error :messages="$errors->userDeletion->get('password')" class="mt-1" />
                </div>
                <button type="submit" class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-white font-bold text-xs">
                    {{ __('Delete Account') }}
                </button>
            </form>
        </div>
    </div>
@endcomponent
