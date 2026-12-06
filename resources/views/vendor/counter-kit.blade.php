@component('layouts.vendor')
    @push('head')
        <style>
            @media print {
                nav, footer, .print\:hidden { display: none !important; }
                body { background: #ffffff !important; color: #0f172a !important; }
            }
        </style>
    @endpush

    @slot('header')
        <div class="flex flex-wrap items-center justify-between gap-3 print:hidden">
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">🖨️ {{ __('Stall Counter QR Kit') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Print or save a clean counter poster so customers can scan your live menu, hygiene score, and pickup queue.') }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <a href="{{ route('vendor.profile.edit') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">{{ __('Back to Profile') }}</a>
                <button type="button" onclick="copyPublicStallUrl()" id="copy-stall-url-btn" class="px-3.5 py-1.5 rounded-lg border border-indigo-300 dark:border-indigo-700 text-indigo-700 dark:text-indigo-300 font-bold hover:bg-indigo-50 dark:hover:bg-indigo-950/50 transition">
                    🔗 {{ __('Copy Public Stall Link') }}
                </button>
                <button type="button" onclick="window.print()" class="px-4 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-500 text-white font-bold shadow-sm transition">
                    🖨️ {{ __('Print / Save as PDF') }}
                </button>
            </div>
        </div>
    @endslot

    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <div class="bg-white text-slate-900 border-2 border-slate-900 rounded-3xl shadow-lg overflow-hidden print:shadow-none">
            {{-- Counter Header Banner --}}
            <div class="bg-slate-900 text-white px-6 py-5 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <div class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-400/40 mb-2">
                        ✓ {{ __('Verified on NightLifeBD') }}
                    </div>
                    <h2 class="text-2xl font-extrabold tracking-tight">{{ $profile->stall_name }}</h2>
                    <p class="text-xs text-slate-300 mt-0.5">{{ $profile->typeLabel() }} · 📍 {{ $profile->live_area_label ?: $profile->service_area }}</p>
                </div>
                <div class="text-right text-xs text-slate-300">
                    <div class="font-bold text-amber-400 uppercase tracking-wider">{{ __('NightLifeBD Street Vendor') }}</div>
                    <div class="mt-0.5">{{ __('Estimated Prep') }}: ~{{ $profile->prep_time_minutes ?? 10 }} {{ __('min') }}</div>
                </div>
            </div>

            {{-- Main Dual-Card Standee Body --}}
            <div class="p-6 sm:p-8 grid {{ ($profile->accepts_bangla_qr && $profile->bangla_qr_image_path) ? 'md:grid-cols-2' : 'grid-cols-1 max-w-md mx-auto' }} gap-6 items-stretch">
                {{-- Card 1: Public Menu & Pickup Token QR --}}
                <div class="rounded-2xl border-2 border-slate-200 p-6 flex flex-col items-center text-center justify-between gap-4 bg-slate-50/70">
                    <div class="space-y-1">
                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-100 text-indigo-800">
                            {{ __('Live Stall Menu & Pickup') }}
                        </span>
                        <h3 class="text-base font-extrabold text-slate-900 pt-1">
                            {{ __('Scan for Live Menu, Hygiene Score & Quick Pickup Token') }}
                        </h3>
                    </div>

                    <div class="p-3 bg-white rounded-2xl border border-slate-300 shadow-sm inline-flex items-center justify-center">
                        {!! $menuQrSvg !!}
                    </div>

                    <div class="w-full space-y-1">
                        <div class="text-[11px] font-mono text-slate-500 break-all">{{ $publicUrl }}</div>
                        <div class="text-xs font-semibold text-slate-700">{{ __('No app download required — opens in mobile browser') }}</div>
                    </div>
                </div>

                {{-- Card 2: Optional Bangla QR Display (Zero payment/accounting tracking) --}}
                @if ($profile->accepts_bangla_qr && $profile->bangla_qr_image_path)
                    <div class="rounded-2xl border-2 border-emerald-200 p-6 flex flex-col items-center text-center justify-between gap-4 bg-emerald-50/50">
                        <div class="space-y-1">
                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">
                                💳 {{ __('Bangla QR Accepted') }}
                            </span>
                            <h3 class="text-base font-extrabold text-slate-900 pt-1">
                                {{ $profile->bangla_qr_merchant_label ?: $profile->stall_name }}
                            </h3>
                        </div>

                        <div class="p-3 bg-white rounded-2xl border border-emerald-200 shadow-sm inline-flex items-center justify-center">
                            <img src="{{ asset('storage/'.$profile->bangla_qr_image_path) }}" alt="{{ __('Bangla QR') }}" class="w-[220px] h-[220px] object-contain">
                        </div>

                        <div class="text-xs text-slate-600 font-medium">
                            {{ __('Scan at the counter with bKash, Nagad, or Bangla QR supported MFS/bank apps.') }}
                        </div>
                    </div>
                @endif
            </div>

            <div class="px-6 py-4 bg-slate-100 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span>{{ __('Keep this standee visible at your cart counter for faster, safer late-night service.') }}</span>
                <span class="font-semibold text-slate-800">NightLifeBD · Dhaka</span>
            </div>
        </div>
    </div>

    @push('scripts')
    <script>
        async function copyPublicStallUrl() {
            const url = @json($publicUrl);
            const btn = document.getElementById('copy-stall-url-btn');
            try {
                await navigator.clipboard.writeText(url);
                if (btn) {
                    const prev = btn.textContent;
                    btn.textContent = '✓ ' + @json(__('Copied Link!'));
                    setTimeout(() => { btn.textContent = prev; }, 2200);
                }
            } catch (e) {
                window.prompt(@json(__('Copy your public stall link:')), url);
            }
        }
    </script>
    @endpush
@endcomponent
