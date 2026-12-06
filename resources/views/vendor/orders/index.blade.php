@component('layouts.vendor')
    @slot('header')
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Quick Pickup Queue') }}</h1>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-950/70 text-emerald-800 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>{{ __('Live Sync') }}</span>
                    </span>
                </div>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">{{ __('Manage incoming customer pickup tokens and mark orders Preparing, Ready for Pickup, or Picked Up.') }}</p>
            </div>
            <div class="text-xs font-bold px-3 py-1.5 rounded-xl bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800">
                {{ __('Active Queue') }}: <span id="vendor-active-count">{{ $orders->whereIn('status', ['queued', 'preparing', 'ready'])->count() }}</span>
            </div>
        </div>
    @endslot

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-5">
        {{-- Operational Bar: One-Tap Kitchen Prep Time & One-Line Stall Broadcast --}}
        <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm space-y-3 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold text-slate-700 dark:text-slate-200">⏱️ {{ __('Kitchen Prep Time') }}:</span>
                    @foreach ([5, 10, 15, 25] as $mins)
                        <form method="POST" action="{{ route('vendor.live.status') }}" class="inline">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="prep_time_minutes" value="{{ $mins }}">
                            <button type="submit"
                                class="px-3 py-1 rounded-full font-bold border transition {{ (int) ($profile->prep_time_minutes ?? 10) === $mins ? 'bg-amber-600 text-white border-amber-600 shadow-sm' : 'bg-slate-50 dark:bg-slate-800 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-amber-400' }}">
                                ~{{ $mins }} {{ __('min') }}
                            </button>
                        </form>
                    @endforeach
                </div>

                <a href="{{ route('vendor.live') }}" class="text-xs font-semibold text-amber-700 dark:text-amber-400 hover:underline">
                    📡 {{ __('Live Map & Shift') }} →
                </a>
            </div>

            <form method="POST" action="{{ route('vendor.live.status') }}" class="flex flex-wrap items-center gap-2 pt-2 border-t border-slate-100 dark:border-slate-800">
                @csrf
                @method('PATCH')
                <label for="orders_live_announcement" class="font-semibold text-slate-600 dark:text-slate-300 shrink-0">📢 {{ __('Stall Broadcast') }}:</label>
                <input id="orders_live_announcement" type="text" name="live_announcement" maxlength="140"
                       value="{{ old('live_announcement', $profile->live_announcement) }}"
                       placeholder="{{ __('e.g. Fresh Beef Chaap off the grill — Rd 11 corner') }}"
                       class="flex-1 min-w-[220px] rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs py-1.5">
                <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white font-bold transition">
                    {{ __('Broadcast') }}
                </button>
                @if (filled($profile->live_announcement))
                    <button type="submit" name="clear_announcement" value="1" class="px-3 py-1.5 rounded-xl border border-slate-300 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 font-semibold transition">
                        {{ __('Clear') }}
                    </button>
                @endif
            </form>
        </section>

        <div id="vendor-orders-list" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($orders as $order)
                @php
                    $badgeCls = match ($order->status) {
                        'queued' => 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
                        'preparing' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300',
                        'ready' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
                        'picked_up' => 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300',
                        default => 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
                    };
                @endphp
                <div class="p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                    <div class="space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono font-extrabold text-base text-slate-900 dark:text-slate-100">{{ $order->token_code }}</span>
                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold {{ $badgeCls }}">{{ $order->statusLabel() }}</span>
                            <span class="text-xs px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300">
                                {{ $order->paymentMethodLabel() }}
                            </span>
                            @if ($order->estimated_minutes)
                                <span class="text-xs text-indigo-600 dark:text-indigo-400 font-semibold">~{{ $order->estimated_minutes }} {{ __('min') }}</span>
                            @endif
                        </div>

                        <div class="text-xs text-slate-600 dark:text-slate-400">
                            {{ __('Customer') }}: <strong class="text-slate-800 dark:text-slate-200">{{ $order->user?->name ?? __('Customer') }}</strong>
                            · {{ $order->created_at->diffForHumans() }}
                            · <strong class="text-slate-900 dark:text-slate-100">৳{{ number_format($order->total_bdt) }}</strong>
                        </div>

                        <div class="flex flex-wrap gap-1.5 text-xs">
                            @foreach ($order->items_json ?? [] as $item)
                                <span class="px-2 py-0.5 rounded-md bg-slate-50 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300">
                                    {{ $item['qty'] }}× {{ $item['name'] }} (৳{{ number_format($item['line_total_bdt']) }})
                                </span>
                            @endforeach
                        </div>

                        @if ($order->notes)
                            <div class="text-xs text-slate-500 dark:text-slate-400 italic">{{ __('Note') }}: {{ $order->notes }}</div>
                        @endif
                    </div>

                    @if (! in_array($order->status, ['picked_up', 'cancelled'], true))
                        <div class="flex flex-wrap items-center gap-2 text-xs shrink-0">
                            @if ($order->status === 'queued')
                                <form method="POST" action="{{ route('vendor.orders.status', $order) }}" class="inline-flex items-center gap-1">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="status" value="preparing">
                                    <input type="number" name="estimated_minutes" min="1" max="120" value="{{ $order->estimated_minutes ?? 10 }}" class="w-14 rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs py-1 px-1.5" title="{{ __('ETA minutes') }}">
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white font-bold">{{ __('Start Preparing') }}</button>
                                </form>
                            @endif

                            @if (in_array($order->status, ['queued', 'preparing'], true))
                                <form method="POST" action="{{ route('vendor.orders.status', $order) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="status" value="ready">
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-bold">{{ __('Mark Ready') }}</button>
                                </form>
                            @endif

                            @if (in_array($order->status, ['preparing', 'ready'], true))
                                <form method="POST" action="{{ route('vendor.orders.status', $order) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="status" value="picked_up">
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-900 dark:bg-amber-600 hover:opacity-90 text-white font-bold">{{ __('Mark Picked Up') }}</button>
                                </form>
                            @endif

                            <form method="POST" action="{{ route('vendor.orders.status', $order) }}">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="status" value="cancelled">
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 font-semibold">{{ __('Cancel') }}</button>
                            </form>
                        </div>
                    @endif
                </div>
            @empty
                <div class="p-8 text-center text-xs text-slate-500 dark:text-slate-400">{{ __('No quick pickup queue tokens yet.') }}</div>
            @endforelse
        </div>

        <div>{{ $orders->links() }}</div>
    </div>

    @push('scripts')
        <script>
            (function () {
                const listEl = document.getElementById('vendor-orders-list');
                const activeCountEl = document.getElementById('vendor-active-count');
                const navBadgeEl = document.getElementById('vendor-queue-badge');
                if (!listEl) return;

                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                const badgeCls = status => ({
                    queued: 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
                    preparing: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300',
                    ready: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
                    picked_up: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300',
                }[status] || 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300');

                let lastFingerprint = '';

                async function pollVendorQueue() {
                    if (document.hidden) return;
                    // Do not interrupt if vendor is typing an ETA
                    const ae = document.activeElement;
                    if (ae && listEl.contains(ae) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(ae.tagName)) return;

                    try {
                        const res = await fetch(@json(route('vendor.orders.live')), {
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json' }
                        });
                        if (!res.ok) return;
                        const data = await res.json();
                        const orders = Array.isArray(data.orders) ? data.orders : [];
                        const activeCount = Number(data.active_count || 0);

                        if (activeCountEl) activeCountEl.textContent = String(activeCount);
                        if (navBadgeEl) {
                            navBadgeEl.textContent = String(activeCount);
                            navBadgeEl.classList.toggle('hidden', activeCount <= 0);
                        }

                        const fp = `${activeCount}::` + orders.map(o => `${o.id}:${o.status}:${o.estimated_minutes || ''}`).join('|');
                        if (fp === lastFingerprint) return;
                        lastFingerprint = fp;

                        if (!orders.length) {
                            listEl.innerHTML = `<div class="p-8 text-center text-xs text-slate-500 dark:text-slate-400">${esc(@json(__('No quick pickup queue tokens yet.')))}</div>`;
                            return;
                        }

                        listEl.innerHTML = orders.map(o => {
                            const itemsHtml = (o.items || []).map(it =>
                                `<span class="px-2 py-0.5 rounded-md bg-slate-50 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300">${Number(it.qty || 0)}× ${esc(it.name)} (৳${Number(it.line_total_bdt || 0).toLocaleString()})</span>`
                            ).join('');
                            const etaHtml = o.estimated_minutes
                                ? `<span class="text-xs text-indigo-600 dark:text-indigo-400 font-semibold">~${Number(o.estimated_minutes)} ${esc(@json(__('min')))}</span>`
                                : '';
                            const noteHtml = o.notes
                                ? `<div class="text-xs text-slate-500 dark:text-slate-400 italic">${esc(@json(__('Note')))}: ${esc(o.notes)}</div>`
                                : '';

                            let actionsHtml = '';
                            if (!['picked_up', 'cancelled'].includes(o.status)) {
                                actionsHtml = `<div class="flex flex-wrap items-center gap-2 text-xs shrink-0">
                                    ${o.status === 'queued' ? `<form method="POST" action="${esc(o.status_url)}" class="inline-flex items-center gap-1"><input type="hidden" name="_token" value="${esc(csrf)}"><input type="hidden" name="_method" value="PATCH"><input type="hidden" name="status" value="preparing"><input type="number" name="estimated_minutes" min="1" max="120" value="${Number(o.estimated_minutes || 10)}" class="w-14 rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs py-1 px-1.5" title="${esc(@json(__('ETA minutes')))}"><button type="submit" class="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white font-bold">${esc(@json(__('Start Preparing')))}</button></form>` : ''}
                                    ${['queued', 'preparing'].includes(o.status) ? `<form method="POST" action="${esc(o.status_url)}"><input type="hidden" name="_token" value="${esc(csrf)}"><input type="hidden" name="_method" value="PATCH"><input type="hidden" name="status" value="ready"><button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-bold">${esc(@json(__('Mark Ready')))}</button></form>` : ''}
                                    ${['preparing', 'ready'].includes(o.status) ? `<form method="POST" action="${esc(o.status_url)}"><input type="hidden" name="_token" value="${esc(csrf)}"><input type="hidden" name="_method" value="PATCH"><input type="hidden" name="status" value="picked_up"><button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-900 dark:bg-amber-600 hover:opacity-90 text-white font-bold">${esc(@json(__('Mark Picked Up')))}</button></form>` : ''}
                                    <form method="POST" action="${esc(o.status_url)}"><input type="hidden" name="_token" value="${esc(csrf)}"><input type="hidden" name="_method" value="PATCH"><input type="hidden" name="status" value="cancelled"><button type="submit" class="px-2.5 py-1.5 rounded-lg border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 font-semibold">${esc(@json(__('Cancel')))}</button></form>
                                </div>`;
                            }

                            return `<div class="p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                                <div class="space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-mono font-extrabold text-base text-slate-900 dark:text-slate-100">${esc(o.token_code)}</span>
                                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold ${badgeCls(o.status)}">${esc(o.status_label)}</span>
                                        <span class="text-xs px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300">${esc(o.payment_method_label)}</span>
                                        ${etaHtml}
                                    </div>
                                    <div class="text-xs text-slate-600 dark:text-slate-400">
                                        ${esc(@json(__('Customer')))}: <strong class="text-slate-800 dark:text-slate-200">${esc(o.customer_name)}</strong>
                                        · ${esc(o.created_at_human)}
                                        · <strong class="text-slate-900 dark:text-slate-100">৳${Number(o.total_bdt || 0).toLocaleString()}</strong>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5 text-xs">${itemsHtml}</div>
                                    ${noteHtml}
                                </div>
                                ${actionsHtml}
                            </div>`;
                        }).join('');
                    } catch (e) { /* ignore transient poll errors */ }
                }

                setInterval(pollVendorQueue, 6000);
            })();
        </script>
    @endpush
@endcomponent
