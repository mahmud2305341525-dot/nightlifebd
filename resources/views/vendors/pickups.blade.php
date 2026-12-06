<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h1 class="font-bold text-xl text-slate-900 dark:text-slate-100">🧾 {{ __('My Quick Pickup Tokens') }}</h1>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-950/70 text-emerald-800 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>{{ __('Live Sync') }}</span>
                    </span>
                </div>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">{{ __('Track live preparation progress at street food carts so you do not have to wait curbside late at night.') }}</p>
            </div>
            <a href="{{ route('vendors.index', ['live' => 1]) }}" class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold">{{ __('Browse Live Vendors') }}</a>
        </div>
    </x-slot>

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-4">
        <div id="pickup-ready-toast" class="hidden rounded-xl border border-emerald-300 dark:border-emerald-700 bg-emerald-50 dark:bg-emerald-950/60 p-3.5 text-xs text-emerald-900 dark:text-emerald-200 flex items-center justify-between gap-3 shadow-sm">
            <div class="flex items-center gap-2 font-semibold" id="pickup-ready-toast-text"></div>
            <button type="button" onclick="document.getElementById('pickup-ready-toast').classList.add('hidden')" class="text-emerald-700 dark:text-emerald-300 hover:opacity-75 font-bold px-2">✕</button>
        </div>

        <div id="pickups-list" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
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
                <div class="p-4 flex flex-wrap items-center justify-between gap-4" data-pickup-id="{{ $order->id }}" data-status="{{ $order->status }}">
                    <div class="space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono font-extrabold text-base text-slate-900 dark:text-slate-100">{{ $order->token_code }}</span>
                            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold {{ $badgeCls }}">{{ $order->statusLabel() }}</span>
                            <span class="text-xs px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300">{{ $order->paymentMethodLabel() }}</span>
                            @if ($order->estimated_minutes && in_array($order->status, ['queued', 'preparing'], true))
                                <span class="text-xs font-semibold text-indigo-600 dark:text-indigo-400">~{{ $order->estimated_minutes }} {{ __('min') }}</span>
                            @endif
                        </div>

                        <div class="text-xs text-slate-600 dark:text-slate-400">
                            <a href="{{ route('vendors.show', $order->vendor_profile_id) }}" class="font-bold text-amber-700 dark:text-amber-400 hover:underline">{{ $order->vendorProfile?->stall_name }}</a>
                            · 📍 {{ $order->vendorProfile?->live_area_label ?: $order->vendorProfile?->service_area }}
                            · <strong class="text-slate-900 dark:text-slate-100">৳{{ number_format($order->total_bdt) }}</strong>
                        </div>

                        <div class="flex flex-wrap gap-1.5 text-xs">
                            @foreach ($order->items_json ?? [] as $item)
                                <span class="px-2 py-0.5 rounded-md bg-slate-50 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300">
                                    {{ $item['qty'] }}× {{ $item['name'] }}
                                </span>
                            @endforeach
                        </div>
                    </div>

                    @if ($order->status === 'queued')
                        <form method="POST" action="{{ route('pickups.cancel', $order) }}">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="px-3 py-1.5 rounded-lg border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 text-xs font-semibold">
                                {{ __('Cancel Token') }}
                            </button>
                        </form>
                    @endif
                </div>
            @empty
                <div class="p-8 text-center text-xs text-slate-500 dark:text-slate-400">{{ __('You have not reserved any quick pickup tokens yet.') }}</div>
            @endforelse
        </div>

        <div>{{ $orders->links() }}</div>
    </div>

    @push('scripts')
        <script>
            (function () {
                const listEl = document.getElementById('pickups-list');
                const toastEl = document.getElementById('pickup-ready-toast');
                const toastTxt = document.getElementById('pickup-ready-toast-text');
                if (!listEl) return;

                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                const badgeCls = status => ({
                    queued: 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
                    preparing: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300',
                    ready: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
                    picked_up: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300',
                }[status] || 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300');

                const statusMap = {};
                listEl.querySelectorAll('[data-pickup-id]').forEach(row => {
                    statusMap[row.dataset.pickupId] = row.dataset.status;
                });
                let lastFingerprint = '';

                async function pollPickups() {
                    if (document.hidden) return;
                    try {
                        const res = await fetch(@json(route('pickups.live')), {
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json' }
                        });
                        if (!res.ok) return;
                        const data = await res.json();
                        const orders = Array.isArray(data.orders) ? data.orders : [];

                        // Notify on newly Ready orders
                        orders.forEach(o => {
                            const prev = statusMap[String(o.id)];
                            if (prev && prev !== 'ready' && o.status === 'ready' && toastEl && toastTxt) {
                                toastTxt.textContent = '✅ ' + @json(__('Your pickup token is READY!')) + ` ${o.token_code} · ${o.vendor_name}`;
                                toastEl.classList.remove('hidden');
                            }
                            statusMap[String(o.id)] = o.status;
                        });

                        const fp = orders.map(o => `${o.id}:${o.status}:${o.estimated_minutes || ''}`).join('|');
                        if (fp === lastFingerprint) return;
                        lastFingerprint = fp;

                        if (!orders.length) {
                            listEl.innerHTML = `<div class="p-8 text-center text-xs text-slate-500 dark:text-slate-400">${esc(@json(__('You have not reserved any quick pickup tokens yet.')))}</div>`;
                            return;
                        }

                        listEl.innerHTML = orders.map(o => {
                            const itemsHtml = (o.items || []).map(it =>
                                `<span class="px-2 py-0.5 rounded-md bg-slate-50 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300">${Number(it.qty || 0)}× ${esc(it.name)}</span>`
                            ).join('');
                            const etaHtml = (o.estimated_minutes && ['queued', 'preparing'].includes(o.status))
                                ? `<span class="text-xs font-semibold text-indigo-600 dark:text-indigo-400">~${Number(o.estimated_minutes)} ${esc(@json(__('min')))}</span>`
                                : '';
                            const cancelHtml = o.can_cancel
                                ? `<form method="POST" action="${esc(o.cancel_url)}"><input type="hidden" name="_token" value="${esc(csrf)}"><input type="hidden" name="_method" value="PATCH"><button type="submit" class="px-3 py-1.5 rounded-lg border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 text-xs font-semibold">${esc(@json(__('Cancel Token')))}</button></form>`
                                : '';

                            return `<div class="p-4 flex flex-wrap items-center justify-between gap-4 ${o.status === 'ready' ? 'bg-emerald-50/40 dark:bg-emerald-950/20' : ''}" data-pickup-id="${o.id}" data-status="${esc(o.status)}">
                                <div class="space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-mono font-extrabold text-base text-slate-900 dark:text-slate-100">${esc(o.token_code)}</span>
                                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold ${badgeCls(o.status)}">${esc(o.status_label)}</span>
                                        <span class="text-xs px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300">${esc(o.payment_method_label)}</span>
                                        ${etaHtml}
                                    </div>
                                    <div class="text-xs text-slate-600 dark:text-slate-400">
                                        <a href="${esc(o.vendor_url)}" class="font-bold text-amber-700 dark:text-amber-400 hover:underline">${esc(o.vendor_name)}</a>
                                        · 📍 ${esc(o.area_label)}
                                        · <strong class="text-slate-900 dark:text-slate-100">৳${Number(o.total_bdt || 0).toLocaleString()}</strong>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5 text-xs">${itemsHtml}</div>
                                </div>
                                ${cancelHtml}
                            </div>`;
                        }).join('');
                    } catch (e) { /* ignore transient poll errors */ }
                }

                setInterval(pollPickups, 6000);
            })();
        </script>
    @endpush
</x-app-layout>
