@component('layouts.vendor-guest')
    @php
        $status = $profile?->verification_status ?? 'pending';
        $badgeCls = match ($status) {
            'approved' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300 border-emerald-300 dark:border-emerald-800',
            'rejected', 'suspended' => 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300 border-rose-300 dark:border-rose-800',
            default => 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300 border-amber-300 dark:border-amber-800',
        };
    @endphp

    <div class="space-y-5">
        <div class="flex items-center justify-between gap-2">
            <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100">{{ __('Vendor Verification Status') }}</h1>
            <span class="px-2.5 py-1 rounded-full text-xs font-bold border {{ $badgeCls }}">
                {{ __(ucfirst($status)) }}
            </span>
        </div>

        <x-auth-session-status :status="session('status')" />

        <div class="rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 p-4 text-sm space-y-1.5">
            <div><span class="text-slate-500 dark:text-slate-400">{{ __('Stall / Cart Name') }}:</span> <strong class="text-slate-900 dark:text-slate-100">{{ $profile?->stall_name ?? $user->name }}</strong></div>
            @if ($profile)
                <div><span class="text-slate-500 dark:text-slate-400">{{ __('Vendor Category') }}:</span> {{ $profile->typeLabel() }}</div>
                <div><span class="text-slate-500 dark:text-slate-400">{{ __('Primary Dhaka Area') }}:</span> {{ $profile->service_area }}</div>
            @endif
            <div><span class="text-slate-500 dark:text-slate-400">{{ __('Account Email') }}:</span> {{ $user->email }}</div>
        </div>

        @if ($status === 'pending')
            <div class="rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/40 p-4 text-xs text-amber-900 dark:text-amber-200 space-y-1">
                <p class="font-semibold">{{ __('Your street vendor application is awaiting moderator review.') }}</p>
                <p>{{ __('Once an administrator approves your stall, reload this page or sign in again to access Live Shift, BDT Menu, Flash Deals, and Event Booths.') }}</p>
            </div>
        @elseif ($status === 'rejected' || $status === 'suspended')
            <div class="rounded-xl border border-rose-200 dark:border-rose-800 bg-rose-50 dark:bg-rose-950/40 p-4 text-xs text-rose-900 dark:text-rose-200 space-y-1">
                <p class="font-semibold">{{ __('Your vendor stall is currently restricted (:status).', ['status' => __(ucfirst($status))]) }}</p>
                @if ($profile?->rejection_reason)
                    <p><strong>{{ __('Moderator note') }}:</strong> {{ $profile->rejection_reason }}</p>
                @endif
            </div>
        @endif

        @if (! $user->hasVerifiedEmail())
            <div class="rounded-xl border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-950/40 p-4 text-xs text-indigo-900 dark:text-indigo-200 flex flex-wrap items-center justify-between gap-2">
                <span>{{ __('Please also verify your email address via the link sent to your inbox.') }}</span>
                <form method="POST" action="{{ route('verification.send') }}">
                    @csrf
                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white font-semibold">{{ __('Resend Verification Email') }}</button>
                </form>
            </div>
        @endif

        <form method="POST" action="{{ route('vendor.logout') }}">
            @csrf
            <button type="submit" class="w-full py-2.5 px-4 rounded-xl border border-slate-300 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 font-semibold text-sm transition">
                {{ __('Log Out') }}
            </button>
        </form>

        <div class="pt-4 border-t border-slate-200 dark:border-slate-800 space-y-3 text-xs">
            <form method="POST" action="{{ route('vendor.privacy.export.confirmed') }}" class="flex flex-wrap items-center gap-2">
                @csrf
                <input type="password" name="current_password" placeholder="{{ __('Current password to export') }}" required class="flex-1 min-w-[180px] rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                <button type="submit" class="px-3 py-2 rounded-xl bg-slate-800 text-white font-semibold text-xs">{{ __('Download My Data (JSON)') }}</button>
            </form>
            <form method="POST" action="{{ route('vendor.privacy.destroy') }}" class="flex flex-wrap items-center gap-2" onsubmit="return confirm(@json(__('Are you sure you want to delete your vendor account?')))">
                @csrf
                @method('DELETE')
                <input type="password" name="password" placeholder="{{ __('Password to delete account') }}" required class="flex-1 min-w-[180px] rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                <button type="submit" class="px-3 py-2 rounded-xl bg-rose-600 text-white font-semibold text-xs">{{ __('Delete Account') }}</button>
            </form>
        </div>
    </div>
@endcomponent
