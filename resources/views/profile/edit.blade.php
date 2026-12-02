<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-100 leading-tight">
            {{ __('Profile') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="p-4 sm:p-8 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            @if(auth()->user()->isVenueOwner())
            <div class="p-4 sm:p-8 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    <form method="POST" action="{{ route('profile.update') }}" class="space-y-4">
                        @csrf @method('patch')
                        <h2 class="text-lg font-medium">{{ __('Venue owner business profile') }}</h2>
                        @foreach(['business_name' => __('Business / venue name'), 'phone' => __('Business phone'), 'trade_license_no' => __('Trade licence no.'), 'business_address' => __('Business address')] as $field => $label)
                            <div>
                                <x-input-label :for="$field" :value="$label" />
                                <x-text-input :id="$field" class="block mt-1 w-full" type="text" :name="$field" :value="old($field, auth()->user()->ownerProfile?->$field)" />
                                <x-input-error :messages="$errors->get($field)" class="mt-2" />
                            </div>
                        @endforeach
                        <x-primary-button>{{ __('Save business profile') }}</x-primary-button>
                    </form>
                </div>
            </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    <section class="space-y-4">
                        <header>
                            <h2 class="text-lg font-medium text-slate-900 dark:text-slate-100 flex items-center gap-2">
                                <span>📦</span> {{ __('Data Portability & Privacy') }}
                            </h2>
                            <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">
                                {{ __('Download a portable JSON archive of your account profile, emergency contacts, reports, safety timers, trips, bookings, favorites, claims, appeals, and notifications.') }}
                            </p>
                        </header>
                        <form method="POST" action="{{ route('profile.export.confirmed') }}" class="space-y-3">
                            @csrf
                            <div>
                                <x-input-label for="export_current_password" :value="__('Confirm current password to export')" />
                                <x-text-input id="export_current_password" name="current_password" type="password" class="block mt-1 w-full" autocomplete="current-password" required />
                                <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
                            </div>
                            <button type="submit" class="inline-flex items-center gap-2 px-4 py-2 bg-slate-800 hover:bg-slate-700 dark:bg-slate-700 dark:hover:bg-slate-600 text-white font-semibold text-xs rounded-md shadow-sm transition">
                                <span>⬇️</span> {{ __('Download My Data (JSON)') }}
                            </button>
                        </form>
                    </section>
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
