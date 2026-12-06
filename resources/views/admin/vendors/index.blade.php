<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="font-bold text-xl text-slate-900 dark:text-slate-100">🛒 {{ __('Street & Pop-Up Vendor Moderation') }}</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Approve, reject, or suspend street vendors and moderate event booth applications.') }}</p>
            </div>
            <a href="{{ route('admin.dashboard') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 text-xs font-semibold">{{ __('Admin Dashboard') }}</a>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <form method="GET" class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-4 shadow-sm flex flex-wrap gap-3 items-end text-xs">
            <div class="flex-1 min-w-[200px]">
                <label class="block font-semibold mb-1">{{ __('Search') }}</label>
                <input type="text" name="q" value="{{ request('q') }}" placeholder="{{ __('Stall name, area, email') }}" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
            </div>
            <div>
                <label class="block font-semibold mb-1">{{ __('Status') }}</label>
                <select name="status" class="rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs">
                    <option value="">{{ __('All') }}</option>
                    @foreach (['pending', 'approved', 'rejected', 'suspended'] as $st)
                        <option value="{{ $st }}" @selected(request('status') === $st)>{{ __(ucfirst($st)) }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="px-4 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ __('Filter') }}</button>
        </form>

        <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($vendors as $vendor)
                <div class="p-4 flex flex-wrap items-center justify-between gap-4">
                    <div class="space-y-1">
                        <div class="font-bold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                            <span>{{ $vendor->stall_name }}</span>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300">
                                {{ __(ucfirst($vendor->verification_status)) }}
                            </span>
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">
                            {{ $vendor->typeLabel() }} · {{ $vendor->service_area }} · {{ $vendor->user?->name }} ({{ $vendor->user?->email }}) · {{ $vendor->phone }}
                        </div>
                        @if ($vendor->rejection_reason)
                            <div class="text-xs text-rose-600 dark:text-rose-400">{{ __('Note') }}: {{ $vendor->rejection_reason }}</div>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        @if ($vendor->verification_status !== 'approved')
                            <form method="POST" action="{{ route('admin.vendors.approve', $vendor) }}">
                                @csrf
                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-bold">{{ __('Approve') }}</button>
                            </form>
                        @endif

                        <form method="POST" action="{{ route('admin.vendors.reject', $vendor) }}" class="flex items-center gap-1">
                            @csrf
                            <input type="text" name="reason" required placeholder="{{ __('Reject reason') }}" class="rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs w-36">
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-500 text-white font-bold">{{ __('Reject') }}</button>
                        </form>

                        <form method="POST" action="{{ route('admin.vendors.suspend', $vendor) }}" class="flex items-center gap-1">
                            @csrf
                            <input type="text" name="reason" required placeholder="{{ __('Suspend reason') }}" class="rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs w-36">
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-500 text-white font-bold">{{ __('Suspend') }}</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="p-6 text-center text-xs text-slate-500">{{ __('No vendor applications found.') }}</div>
            @endforelse
        </section>

        <div>{{ $vendors->links() }}</div>

        <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5 space-y-3">
            <h2 class="font-bold text-base text-slate-900 dark:text-slate-100">{{ __('Event Vendor Booth Applications') }}</h2>
            <div class="divide-y divide-slate-100 dark:divide-slate-800 text-xs">
                @forelse ($booths as $booth)
                    <div class="py-3 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <div class="font-bold text-slate-900 dark:text-slate-100">
                                {{ $booth->vendorProfile?->stall_name }} → {{ $booth->event?->title }}
                            </div>
                            <div class="text-slate-500 dark:text-slate-400">
                                {{ __('Pass') }}: <span class="font-mono">{{ $booth->pass_code }}</span> · {{ __('Status') }}: {{ __(ucfirst($booth->status)) }} · {{ __('Fee') }}: ৳{{ number_format($booth->fee_bdt) }}
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($booth->status === 'pending')
                                <form method="POST" action="{{ route('admin.vendors.booths.approve', $booth) }}">
                                    @csrf
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white font-bold">{{ __('Approve Booth') }}</button>
                                </form>
                                <form method="POST" action="{{ route('admin.vendors.booths.reject', $booth) }}">
                                    @csrf
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-600 text-white font-bold">{{ __('Reject Booth') }}</button>
                                </form>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="py-4 text-slate-500">{{ __('No event booth applications yet.') }}</p>
                @endforelse
            </div>
        </section>
    </div>
</x-app-layout>
