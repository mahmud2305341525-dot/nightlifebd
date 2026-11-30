<x-app-layout><div class="max-w-5xl mx-auto p-4"><h1 class="text-xl font-bold mb-4">{{ __('Report appeals') }}</h1>
@foreach($appeals as $appeal)<div class="border rounded-xl p-4 mb-3 bg-white dark:bg-slate-900"><p>{{ $appeal->reason }}</p><p class="text-xs text-slate-500">{{ ucfirst($appeal->status) }}</p>
<div class="mt-2 flex gap-2"><form method="POST" action="{{ route('admin.appeals.approve',$appeal) }}">@csrf<button class="px-3 py-1 bg-emerald-600 text-white rounded text-xs">{{ __('Approve') }}</button></form><form method="POST" action="{{ route('admin.appeals.reject',$appeal) }}">@csrf<button class="px-3 py-1 bg-slate-600 text-white rounded text-xs">{{ __('Reject') }}</button></form></div></div>@endforeach
</div></x-app-layout>
