@component('layouts.vendor')
    @slot('header')
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('QR Vendor Stall Pass') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ $booth->event->title }} · <strong class="font-mono">{{ $booth->pass_code }}</strong></p>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('vendor.events.index') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold">{{ __('Back to Event Booths') }}</a>
                <button type="button" onclick="window.print()" class="px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-xs font-bold">{{ __('Print / Save') }}</button>
            </div>
        </div>
    @endslot

    <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        <div class="bg-white dark:bg-slate-900 border-2 border-amber-300 dark:border-amber-800 rounded-3xl shadow-lg overflow-hidden print:border-black print:shadow-none">
            <div class="bg-gradient-to-r from-amber-600 to-orange-600 px-6 py-4 text-white flex items-center justify-between">
                <div class="font-bold text-sm uppercase tracking-wider">{{ __('NightLifeBD Event Vendor Booth Pass') }}</div>
                <div class="font-mono text-xs font-bold px-2.5 py-1 rounded bg-black/20">{{ $booth->pass_code }}</div>
            </div>

            <div class="p-6 space-y-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-6 pb-6 border-b border-dashed border-slate-200 dark:border-slate-800">
                    <div class="space-y-1.5">
                        <div class="text-lg font-extrabold text-slate-900 dark:text-slate-100">{{ $booth->booth_label ?: $profile->stall_name }}</div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ $profile->stall_name }} · {{ $profile->typeLabel() }}</div>
                        <div class="text-xs text-slate-600 dark:text-slate-300">📍 {{ $booth->event->title }} ({{ $booth->event->area }})</div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ $booth->event->starts_at->format('d M Y, h:i A') }}</div>
                    </div>

                    <div class="flex flex-col items-center shrink-0 p-3 rounded-2xl bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700">
                        <div class="w-32 h-32 bg-white p-1.5 rounded-xl flex items-center justify-center">
                            <canvas id="vendor-qr-canvas" width="120" height="120"></canvas>
                        </div>
                        <span class="mt-2 font-mono text-[11px] font-bold text-slate-600 dark:text-slate-300">{{ $booth->pass_code }}</span>
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-3 gap-4 text-xs">
                    <div>
                        <span class="text-slate-400 block">{{ __('Booth Status') }}</span>
                        <strong class="text-slate-900 dark:text-slate-100">{{ __(ucfirst($booth->status)) }}</strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">{{ __('Booth Fee') }}</span>
                        <strong class="text-slate-900 dark:text-slate-100">৳{{ number_format($booth->fee_bdt) }}</strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">{{ __('Check-In Status') }}</span>
                        <strong class="text-slate-900 dark:text-slate-100">
                            {{ $booth->checked_in_at ? __('Checked In (:t)', ['t' => $booth->checked_in_at->format('h:i A')]) : __('Not Checked In') }}
                        </strong>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const canvas = document.getElementById('vendor-qr-canvas');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            const token = @json($booth->pass_code);
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, 120, 120);
            ctx.fillStyle = '#0f172a';
            function drawCorner(x, y) {
                ctx.fillRect(x, y, 28, 28);
                ctx.clearRect(x + 4, y + 4, 20, 20);
                ctx.fillRect(x + 8, y + 8, 12, 12);
            }
            drawCorner(6, 6);
            drawCorner(86, 6);
            drawCorner(6, 86);
            let hash = 0;
            for (let i = 0; i < token.length; i++) {
                hash = ((hash << 5) - hash) + token.charCodeAt(i);
                hash |= 0;
            }
            for (let r = 0; r < 14; r++) {
                for (let c = 0; c < 14; c++) {
                    if ((r < 4 && c < 4) || (r < 4 && c > 9) || (r > 9 && c < 4)) continue;
                    const bit = ((hash ^ (r * 17 + c * 31)) & (1 << ((r + c) % 16))) !== 0;
                    if (bit) ctx.fillRect(6 + c * 8, 6 + r * 8, 6, 6);
                }
            }
        });
    </script>
    @endpush
@endcomponent
