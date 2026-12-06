@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Quick Pickup Queue') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Manage incoming customer pickup tokens and mark orders Preparing, Ready for Pickup, or Picked Up.') }}</p>
    @endslot

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-5">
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
@endcomponent
