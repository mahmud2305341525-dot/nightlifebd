<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="font-bold text-xl text-slate-900 dark:text-slate-100">🧾 {{ __('My Quick Pickup Tokens') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Track live preparation progress at street food carts so you do not have to wait curbside late at night.') }}</p>
            </div>
            <a href="{{ route('vendors.index', ['live' => 1]) }}" class="px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold">{{ __('Browse Live Vendors') }}</a>
        </div>
    </x-slot>

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-4">
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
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
                <div class="p-4 flex flex-wrap items-center justify-between gap-4">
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
</x-app-layout>
