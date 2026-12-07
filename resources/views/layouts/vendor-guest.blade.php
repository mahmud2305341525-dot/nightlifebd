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
    <body class="font-sans text-slate-900 dark:text-slate-100 antialiased bg-amber-50/40 dark:bg-slate-950 transition-colors duration-150 relative">
        <a href="#main-content" class="skip-link">{{ __('Skip to main content') }}</a>
        <div class="absolute top-4 right-4 flex items-center gap-2">
            <button type="button" onclick="toggleNightMode()" class="p-1.5 rounded-md border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition text-xs flex items-center gap-1 cursor-pointer" title="{{ __('Toggle Night Vision Mode') }}" aria-label="{{ __('Toggle Night Vision Mode') }}">
                <span class="night-icon">🌙</span>
            </button>
            <div class="text-xs border border-slate-300 dark:border-slate-700 rounded-md overflow-hidden flex bg-white dark:bg-slate-900">
                <a href="{{ route('lang', 'en') }}" class="px-2 py-1 {{ app()->getLocale() === 'en' ? 'bg-amber-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">EN</a>
                <a href="{{ route('lang', 'bn') }}" class="px-2 py-1 {{ app()->getLocale() === 'bn' ? 'bg-amber-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">বাং</a>
            </div>
        </div>

        <div class="min-h-screen flex flex-col sm:justify-center items-center px-4 py-10">
            <div class="text-center space-y-1.5">
                <a href="{{ route('vendor.login') }}" class="inline-flex items-center gap-2.5 px-4 py-2 rounded-2xl bg-slate-900 dark:bg-slate-900 border border-amber-500/40 text-white shadow-sm">
                    <span class="text-2xl" aria-hidden="true">🛒</span>
                    <div class="text-left">
                        <div class="font-bold text-sm tracking-tight">{{ __('NightLifeBD Vendor Portal') }}</div>
                        <div class="text-[11px] text-amber-300">{{ __('Street Food Carts & Night Pop-Ups') }}</div>
                    </div>
                </a>
            </div>

            <main id="main-content" tabindex="-1" class="w-full sm:max-w-lg mt-6 px-6 py-6 bg-white dark:bg-slate-900 shadow-md border border-amber-200/70 dark:border-slate-800 overflow-hidden sm:rounded-2xl">
                {{ $slot }}
            </main>
        </div>
        @if (session('nl_clear_client_pii'))
            <script>
                ['nl_emergency', 'nl_sos_last', 'nl_sos_queue', 'nl_havens_cache'].forEach(key => {
                    try { localStorage.removeItem(key); } catch (e) {}
                });
                if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
                    try { navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_USER_CACHE' }); } catch (e) {}
                }
            </script>
        @endif
    </body>
</html>
