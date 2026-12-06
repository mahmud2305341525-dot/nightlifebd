@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Stall Menu (BDT)') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Manage itemized prices and tap In-Stock / Sold Out in one click.') }}</p>
    @endslot

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <form method="POST" action="{{ route('vendor.menu.store') }}" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-sm grid sm:grid-cols-5 gap-3 items-end text-xs">
            @csrf
            <div class="sm:col-span-2">
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Item Name') }} *</label>
                <input type="text" name="name" required placeholder="{{ __('e.g. Beef Chaap + Luchi') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
            </div>
            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Category') }}</label>
                <input type="text" name="category" placeholder="{{ __('e.g. Grill / Tea') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
            </div>
            <div>
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Price (BDT)') }} *</label>
                <input type="number" name="price_bdt" min="1" required placeholder="180" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
            </div>
            <div>
                <button type="submit" class="w-full py-2.5 px-4 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-bold">{{ __('+ Add Item') }}</button>
            </div>
            <label class="sm:col-span-5 inline-flex items-center gap-2 text-slate-600 dark:text-slate-300">
                <input type="checkbox" name="is_featured" value="1" class="rounded text-amber-600">
                <span>{{ __('Feature as signature item') }}</span>
            </label>
        </form>

        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($items as $item)
                <div class="p-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="font-bold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                            <span>{{ $item->name }}</span>
                            @if ($item->is_featured)
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 dark:bg-amber-950 text-amber-800 dark:text-amber-300">{{ __('Featured') }}</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">
                            {{ $item->category ?: __('General') }} · ৳{{ number_format($item->price_bdt) }}
                        </div>
                    </div>

                    <div class="flex items-center gap-2 text-xs">
                        <form method="POST" action="{{ route('vendor.menu.toggle', $item) }}">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="px-3 py-1.5 rounded-lg font-bold {{ $item->is_available ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-200 text-slate-700 dark:bg-slate-800 dark:text-slate-300' }}">
                                {{ $item->is_available ? __('In-Stock') : __('Sold Out') }}
                            </button>
                        </form>

                        <form method="POST" action="{{ route('vendor.menu.destroy', $item) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40">
                                {{ __('Delete') }}
                            </button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="p-6 text-center text-xs text-slate-500 dark:text-slate-400">{{ __('No menu items added yet.') }}</div>
            @endforelse
        </div>
    </div>
@endcomponent
