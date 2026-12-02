<x-app-layout>
    <div class="max-w-3xl mx-auto p-4">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
            <h1 class="text-xl font-bold text-slate-800 dark:text-slate-100">
                {{ match ($status) {
                    'approved' => __('Approved venues'),
                    'rejected' => __('Rejected venues'),
                    default => __('Pending venues'),
                } }}
            </h1>
            <nav aria-label="{{ __('Venue status filters') }}" class="flex gap-2 text-sm">
                @foreach (['pending', 'approved', 'rejected'] as $filter)
                    <a href="{{ route('admin.venues', ['status' => $filter]) }}"
                        aria-current="{{ $status === $filter ? 'page' : 'false' }}"
                        class="rounded-full border px-3 py-1 {{ $status === $filter ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200' }}">
                        {{ __(ucfirst($filter)) }}
                    </a>
                @endforeach
            </nav>
        </div>
        @forelse ($venues as $v)
            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm p-4 mb-2 flex justify-between items-center gap-3 text-slate-800 dark:text-slate-200">
                <div class="text-sm"><b class="text-slate-900 dark:text-slate-100">{{ $v->name }}</b> - {{ $v->area }} ({{ $v->category }})<div class="text-xs text-slate-500 dark:text-slate-400">{{ __('by') }} {{ $v->owner?->name ?? '-' }} · {{ $v->lat }}, {{ $v->lng }}</div></div>
                @if ($status === 'pending')
                    <div class="flex gap-2">
                        <form method="POST" action="{{ route('admin.venues.approve', $v) }}">@csrf <button class="bg-green-600 hover:bg-green-500 text-white px-3 py-1 rounded text-sm transition">{{ __('Approve') }}</button></form>
                        <form method="POST" action="{{ route('admin.venues.reject', $v) }}">@csrf <button class="bg-red-600 hover:bg-red-500 text-white px-3 py-1 rounded text-sm transition">{{ __('Reject') }}</button></form>
                    </div>
                @else
                    <span class="rounded-full bg-slate-100 px-2 py-1 text-xs text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ __(ucfirst($status)) }}</span>
                @endif
            </div>
        @empty
            <p class="text-slate-600 dark:text-slate-400">{{ $status === 'pending' ? __('No pending venues.') : __('No venues found.') }}</p>
        @endforelse
        @if (method_exists($venues, 'links'))
            <div class="mt-4">{{ $venues->links() }}</div>
        @endif
    </div>
</x-app-layout>
