@props([
    'passwordId' => 'password',
    'confirmId' => 'password_confirmation',
    'passwordLabel' => __('Password'),
    'confirmLabel' => __('Confirm Password'),
    'errorBag' => null,
    'required' => true,
    'topMargin' => 'mt-4',
])

@php
    $bag = $errorBag ? $errors->getBag($errorBag) : $errors;
    $strengthLabels = [
        'weak' => __('Weak'),
        'fair' => __('Fair'),
        'good' => __('Good'),
        'strong' => __('Strong'),
        'empty' => __('Not set'),
    ];
@endphp

<div
    x-data="passwordStrengthField(@js($strengthLabels))"
    class="space-y-4 {{ $topMargin }}"
>
    <!-- Password Field -->
    <div>
        <div class="flex items-center justify-between gap-2">
            <x-input-label :for="$passwordId" :value="$passwordLabel" />

            <div class="flex items-center gap-2">
                <button
                    type="button"
                    @click="copyGeneratedPassword()"
                    x-show="password.length > 0 && showPassword"
                    x-cloak
                    class="text-xs font-medium text-slate-600 dark:text-slate-300 hover:text-indigo-600 dark:hover:text-indigo-400 underline cursor-pointer"
                >
                    <span x-text="copied ? @js(__('Copied!')) : @js(__('Copy'))"></span>
                </button>
                <button
                    type="button"
                    @click="generateStrongPassword()"
                    class="text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-500 dark:hover:text-indigo-300 underline cursor-pointer"
                >
                    {{ __('Generate strong password') }}
                </button>
            </div>
        </div>

        <div class="relative mt-1">
            <input
                x-ref="passwordInput"
                id="{{ $passwordId }}"
                name="password"
                :type="showPassword ? 'text' : 'password'"
                x-model="password"
                @input="onPasswordInput()"
                @blur="onPasswordBlur()"
                @if ($required) required @endif
                autocomplete="new-password"
                class="block w-full pr-10 border-gray-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 focus:border-indigo-500 dark:focus:border-indigo-400 focus:ring-indigo-500 dark:focus:ring-indigo-400 rounded-md shadow-sm"
            />
            <button
                type="button"
                @click="showPassword = !showPassword"
                :aria-label="showPassword ? @js(__('Hide password')) : @js(__('Show password'))"
                :title="showPassword ? @js(__('Hide password')) : @js(__('Show password'))"
                class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 focus:outline-none cursor-pointer"
            >
                <svg x-show="!showPassword" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    <circle cx="12" cy="12" r="3" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <svg x-show="showPassword" x-cloak class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                </svg>
            </button>
        </div>

        <x-input-error :messages="$bag->get('password')" class="mt-2" />

        <!-- Real-Time Password Strength Meter & Checklist -->
        <div
            class="mt-3 rounded-lg border p-3 transition-colors"
            :class="showWarning
                ? 'border-rose-300 dark:border-rose-700 bg-rose-50/70 dark:bg-rose-950/30'
                : 'border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60'"
            aria-live="polite"
        >
            <div class="flex items-center justify-between text-xs font-medium mb-2">
                <span class="text-slate-600 dark:text-slate-300">{{ __('Password strength') }}</span>
                <span
                    class="font-semibold"
                    :class="{
                        'text-slate-500 dark:text-slate-400': strengthLevel === 'empty',
                        'text-rose-600 dark:text-rose-400': strengthLevel === 'weak',
                        'text-amber-600 dark:text-amber-400': strengthLevel === 'fair',
                        'text-sky-600 dark:text-sky-400': strengthLevel === 'good',
                        'text-emerald-600 dark:text-emerald-400': strengthLevel === 'strong',
                    }"
                    x-text="strengthLabel"
                ></span>
            </div>

            <div class="h-2 w-full rounded-full bg-slate-200 dark:bg-slate-700 overflow-hidden">
                <div
                    class="h-full rounded-full transition-all duration-200"
                    :class="{
                        'w-0 bg-slate-300 dark:bg-slate-600': strengthLevel === 'empty',
                        'w-1/4 bg-rose-500': strengthLevel === 'weak',
                        'w-2/4 bg-amber-500': strengthLevel === 'fair',
                        'w-3/4 bg-sky-500': strengthLevel === 'good',
                        'w-full bg-emerald-500': strengthLevel === 'strong',
                    }"
                ></div>
            </div>

            <ul class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-1.5 text-xs">
                <li
                    class="flex items-center gap-1.5 transition-colors"
                    :class="hasMinLength
                        ? 'text-emerald-700 dark:text-emerald-400 font-medium'
                        : (showWarning ? 'text-rose-600 dark:text-rose-400 font-medium' : 'text-slate-600 dark:text-slate-400')"
                >
                    <span class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[11px]" x-text="hasMinLength ? '✓' : (showWarning ? '✕' : '○')"></span>
                    <span>{{ __('At least 8 characters') }}</span>
                </li>

                <li
                    class="flex items-center gap-1.5 transition-colors"
                    :class="hasMixedCase
                        ? 'text-emerald-700 dark:text-emerald-400 font-medium'
                        : (showWarning ? 'text-rose-600 dark:text-rose-400 font-medium' : 'text-slate-600 dark:text-slate-400')"
                >
                    <span class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[11px]" x-text="hasMixedCase ? '✓' : (showWarning ? '✕' : '○')"></span>
                    <span>{{ __('Uppercase & lowercase letters') }}</span>
                </li>

                <li
                    class="flex items-center gap-1.5 transition-colors"
                    :class="hasNumber
                        ? 'text-emerald-700 dark:text-emerald-400 font-medium'
                        : (showWarning ? 'text-rose-600 dark:text-rose-400 font-medium' : 'text-slate-600 dark:text-slate-400')"
                >
                    <span class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[11px]" x-text="hasNumber ? '✓' : (showWarning ? '✕' : '○')"></span>
                    <span>{{ __('At least one number') }}</span>
                </li>

                <li
                    class="flex items-center gap-1.5 transition-colors"
                    :class="hasSymbol
                        ? 'text-emerald-700 dark:text-emerald-400 font-medium'
                        : (showWarning ? 'text-rose-600 dark:text-rose-400 font-medium' : 'text-slate-600 dark:text-slate-400')"
                >
                    <span class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[11px]" x-text="hasSymbol ? '✓' : (showWarning ? '✕' : '○')"></span>
                    <span>{{ __('At least one special symbol') }}</span>
                </li>
            </ul>

            <p
                x-show="showWarning"
                x-cloak
                role="alert"
                class="mt-2.5 text-xs font-medium text-rose-700 dark:text-rose-300"
            >
                {{ __('Please strengthen your password by meeting all highlighted requirements before submitting.') }}
            </p>
        </div>
    </div>

    <!-- Confirm Password Field -->
    <div>
        <x-input-label :for="$confirmId" :value="$confirmLabel" />

        <div class="relative mt-1">
            <input
                id="{{ $confirmId }}"
                name="password_confirmation"
                :type="showConfirm ? 'text' : 'password'"
                x-model="confirmation"
                @if ($required) required @endif
                autocomplete="new-password"
                class="block w-full pr-10 border-gray-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 focus:border-indigo-500 dark:focus:border-indigo-400 focus:ring-indigo-500 dark:focus:ring-indigo-400 rounded-md shadow-sm"
            />
            <button
                type="button"
                @click="showConfirm = !showConfirm"
                :aria-label="showConfirm ? @js(__('Hide password confirmation')) : @js(__('Show password confirmation'))"
                :title="showConfirm ? @js(__('Hide password confirmation')) : @js(__('Show password confirmation'))"
                class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 focus:outline-none cursor-pointer"
            >
                <svg x-show="!showConfirm" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    <circle cx="12" cy="12" r="3" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <svg x-show="showConfirm" x-cloak class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                </svg>
            </button>
        </div>

        <p x-show="passwordsMismatch" x-cloak class="mt-1.5 text-xs text-rose-600 dark:text-rose-400">
            {{ __('Passwords do not match yet.') }}
        </p>
        <p x-show="passwordsMatch" x-cloak class="mt-1.5 text-xs text-emerald-600 dark:text-emerald-400">
            {{ __('Passwords match.') }}
        </p>

        <x-input-error :messages="$bag->get('password_confirmation')" class="mt-2" />
    </div>
</div>
