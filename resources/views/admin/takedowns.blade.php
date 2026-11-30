<x-app-layout><div class="max-w-5xl mx-auto p-4"><h1 class="text-xl font-bold mb-4">{{ __('Takedown requests') }}</h1>
@foreach($requests as $item)<div class="border rounded-xl p-4 mb-3 bg-white dark:bg-slate-900"><p>{{ $item->reason }}</p><p class="text-xs text-slate-500">{{ $item->requester_email }} · {{ ucfirst($item->status) }}</p>
<div class="mt-2 flex gap-2"><form method="POST" action="{{ route('admin.takedowns.accept',$item) }}">@csrf<button class="px-3 py-1 bg-red-600 text-white rounded text-xs">{{ __('Accept') }}</button></form><form method="POST" action="{{ route('admin.takedowns.reject',$item) }}">@csrf<button class="px-3 py-1 bg-slate-600 text-white rounded text-xs">{{ __('Reject') }}</button></form></div></div>@endforeach
</div></x-app-layout>
