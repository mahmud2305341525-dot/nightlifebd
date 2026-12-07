<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#0f172a">
        <title>{{ __('NightLifeBD Vendor Portal') }}</title>
        <link rel="icon" type="image/x-icon" href="/favicon.ico">
        <link rel="icon" type="image/png" href="/icons/icon-192.png">

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <script>
            function syncNightIcons() {
                const isDark = document.documentElement.classList.contains('dark');
                document.querySelectorAll('.night-icon').forEach(icon => {
                    icon.textContent = isDark ? '☀️' : '🌙';
                });
            }
            if (localStorage.theme === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.classList.add('dark');
            } else {
                document.documentElement.classList.remove('dark');
            }
            function toggleNightMode() {
                const isDark = document.documentElement.classList.toggle('dark');
                localStorage.theme = isDark ? 'dark' : 'light';
                syncNightIcons();
            }
            document.addEventListener('DOMContentLoaded', syncNightIcons);
        </script>
        @stack('head')
    </head>
    <body class="font-sans antialiased bg-slate-100 text-slate-900 dark:bg-slate-950 dark:text-slate-100 transition-colors duration-150">
        <a href="#main-content" class="skip-link">{{ __('Skip to main content') }}</a>

        @php
            $vendorUser = auth()->user();
            $vendorProfile = $vendorUser?->relationLoaded('vendorProfile')
                ? $vendorUser->getRelation('vendorProfile')
                : $vendorUser?->vendorProfile()->first();
            if ($vendorUser && $vendorProfile && ! $vendorUser->relationLoaded('vendorProfile')) {
                $vendorUser->setRelation('vendorProfile', $vendorProfile);
            }
            $queueBadgeCount = isset($vendorQueueBadgeCount)
                ? (int) $vendorQueueBadgeCount
                : ($vendorProfile
                    ? \App\Models\VendorPickupOrder::where('vendor_profile_id', $vendorProfile->id)->whereIn('status', ['queued', 'preparing'])->count()
                    : 0);
            $vendorNav = [
                ['vendor.dashboard', __('Dashboard'), 'vendor.dashboard', null],
                ['vendor.live', __('Live Shift'), 'vendor.live*', null],
                ['vendor.orders.index', __('Pickup Queue'), 'vendor.orders.*', $queueBadgeCount],
                ['vendor.menu.index', __('Menu'), 'vendor.menu.*', null],
                ['vendor.deals.index', __('Flash Deals'), 'vendor.deals.*', null],
                ['vendor.events.index', __('Event Booths'), 'vendor.events.*', null],
                ['vendor.feedback', __('Feedback'), 'vendor.feedback', null],
                ['vendor.profile.edit', __('Profile/Password'), 'vendor.profile.*', null],
            ];
            $navClass = fn ($active) => 'px-3 py-2 rounded-md text-sm font-medium transition inline-flex items-center gap-1.5 '.($active ? 'bg-amber-100 text-amber-900 dark:bg-amber-950/80 dark:text-amber-200' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100 dark:text-slate-300 dark:hover:text-white dark:hover:bg-slate-800');
        @endphp

        <div class="min-h-screen flex flex-col">
            <nav x-data="{ open: false }" aria-label="{{ __('Vendor navigation') }}" class="bg-white dark:bg-slate-900 border-b border-amber-200/80 dark:border-slate-800 sticky top-0 z-40">
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="flex justify-between h-14 items-center gap-3">
                        <div class="flex items-center gap-2 min-w-0">
                            <a href="{{ route('vendor.dashboard') }}" class="flex items-center gap-2 font-bold text-slate-900 dark:text-white me-2 shrink-0">
                                <span class="text-xl" aria-hidden="true">🛒</span>
                                <span>Night<span class="text-amber-600 dark:text-amber-400">Life</span>BD <span class="text-xs font-semibold px-1.5 py-0.5 rounded bg-amber-100 dark:bg-amber-950 text-amber-800 dark:text-amber-300">{{ __('Vendor Portal') }}</span></span>
                            </a>
                            <div class="hidden xl:flex items-center gap-1">
                                @foreach ($vendorNav as [$r, $label, $pattern, $badge])
                                    <a href="{{ route($r) }}" class="{{ $navClass(request()->routeIs($pattern)) }}">
                                        <span>{{ $label }}</span>
                                        @if ($badge !== null)
                                            <span @if ($r === 'vendor.orders.index') id="vendor-queue-badge" @endif class="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-indigo-600 text-white {{ $badge > 0 ? '' : 'hidden' }}">{{ $badge }}</span>
                                        @endif
                                    </a>
                                @endforeach
                            </div>
                        </div>

                        <div class="hidden xl:flex items-center gap-2 shrink-0">
                            @if ($vendorProfile?->isCurrentlyLive())
                                <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-100 dark:bg-emerald-950/70 text-emerald-800 dark:text-emerald-300 border border-emerald-300 dark:border-emerald-700">
                                    ● {{ __('Live Now') }}
                                </span>
                            @endif

                            <button type="button" onclick="toggleNightMode()" class="p-1.5 rounded-md border border-slate-300 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition text-xs cursor-pointer" title="{{ __('Toggle Night Vision Mode') }}" aria-label="{{ __('Toggle Night Vision Mode') }}">
                                <span class="night-icon">🌙</span>
                            </button>

                            <div class="text-xs border border-slate-300 dark:border-slate-700 rounded-md overflow-hidden flex">
                                <a href="{{ route('lang', 'en') }}" class="px-2 py-1 {{ app()->getLocale() === 'en' ? 'bg-amber-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">EN</a>
                                <a href="{{ route('lang', 'bn') }}" class="px-2 py-1 {{ app()->getLocale() === 'bn' ? 'bg-amber-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">বাং</a>
                            </div>

                            <form method="POST" action="{{ route('vendor.logout') }}">
                                @csrf
                                <button type="submit" class="px-3 py-1.5 rounded-md text-xs font-semibold border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                                    {{ __('Log Out') }}
                                </button>
                            </form>
                        </div>

                        <button @click="open = ! open" class="xl:hidden p-2 rounded-md text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="{{ __('Menu') }}">
                            <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" /></svg>
                        </button>
                    </div>
                </div>

                <div x-show="open" x-cloak class="xl:hidden border-t border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 px-4 py-3 space-y-1">
                    @foreach ($vendorNav as [$r, $label, $pattern, $badge])
                        <a href="{{ route($r) }}" class="flex items-center justify-between {{ $navClass(request()->routeIs($pattern)) }}">
                            <span>{{ $label }}</span>
                            @if ($badge !== null && $badge > 0)
                                <span class="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-indigo-600 text-white">{{ $badge }}</span>
                            @endif
                        </a>
                    @endforeach
                    <div class="pt-2 mt-2 border-t border-slate-200 dark:border-slate-800 flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <button type="button" onclick="toggleNightMode()" class="px-2.5 py-1 rounded border border-slate-300 dark:border-slate-700 text-xs">
                                <span class="night-icon">🌙</span>
                            </button>
                            <a href="{{ route('lang', 'en') }}" class="px-2 py-1 text-xs rounded border {{ app()->getLocale() === 'en' ? 'bg-amber-600 text-white border-amber-600' : 'border-slate-300 dark:border-slate-700' }}">EN</a>
                            <a href="{{ route('lang', 'bn') }}" class="px-2 py-1 text-xs rounded border {{ app()->getLocale() === 'bn' ? 'bg-amber-600 text-white border-amber-600' : 'border-slate-300 dark:border-slate-700' }}">বাং</a>
                        </div>
                        <form method="POST" action="{{ route('vendor.logout') }}">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-md text-xs font-semibold bg-slate-900 dark:bg-slate-800 text-white">{{ __('Log Out') }}</button>
                        </form>
                    </div>
                </div>
            </nav>

            @isset($header)
                <header class="bg-white dark:bg-slate-900 shadow-sm border-b border-slate-200 dark:border-slate-800">
                    <div class="max-w-7xl mx-auto py-5 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            @if (session('status'))
                <div class="max-w-7xl mx-auto w-full px-4 sm:px-6 lg:px-8 mt-4">
                    <div class="rounded-lg bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-300 px-4 py-3 text-sm">{{ session('status') }}</div>
                </div>
            @endif

            @if (session('error'))
                <div class="max-w-7xl mx-auto w-full px-4 sm:px-6 lg:px-8 mt-4">
                    <div class="rounded-lg bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-300 px-4 py-3 text-sm">{{ session('error') }}</div>
                </div>
            @endif

            @if ($errors->any())
                <div class="max-w-7xl mx-auto w-full px-4 sm:px-6 lg:px-8 mt-4">
                    <div class="rounded-lg bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-300 px-4 py-3 text-sm">
                        <ul class="list-disc ms-4 space-y-0.5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            <main id="main-content" tabindex="-1" class="flex-1">
                {{ $slot }}
            </main>

            <footer class="text-center text-xs text-slate-500 dark:text-slate-400 py-5 px-4 border-t border-slate-200 dark:border-slate-800 mt-auto">
                {{ __('NightLifeBD Vendor Portal') }} · {{ __('Isolated Street & Pop-Up Vendor Workspace') }}
            </footer>
        </div>

        <script>
            function clearClientEmergencyPii() {
                ['nl_emergency', 'nl_sos_last', 'nl_sos_queue', 'nl_havens_cache'].forEach(key => {
                    try { localStorage.removeItem(key); } catch (e) {}
                });
                if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
                    try { navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_USER_CACHE' }); } catch (e) {}
                }
            }
            // Isolated vendor portal never uses citizen emergency storage; purge any stale citizen PII immediately.
            clearClientEmergencyPii();
            document.addEventListener('DOMContentLoaded', () => {
                document.querySelectorAll('form[action$="/logout"]').forEach(form => {
                    form.addEventListener('submit', clearClientEmergencyPii);
                });
            });
        </script>
        @stack('scripts')
    </body>
</html>
