<x-app-layout><div class="max-w-5xl mx-auto p-4">
<h1 class="text-xl font-bold mb-4">{{ __('Venue owners') }}</h1>
@forelse($profiles as $profile)
<div class="bg-white dark:bg-slate-900 border rounded-xl p-4 mb-3 flex flex-wrap gap-3 items-center">
<div class="flex-1"><b>{{ $profile->business_name }}</b><div class="text-xs text-slate-500">{{ $profile->user->name }} · {{ $profile->user->email }} · {{ $profile->phone }}</div></div>
<span class="text-xs">{{ ucfirst($profile->verification_status) }}</span>
<form method="POST" action="{{ route('admin.owners.approve',$profile->user) }}">@csrf<button class="px-3 py-1 rounded bg-emerald-600 text-white text-xs">{{ __('Approve') }}</button></form>
<form method="POST" action="{{ route('admin.owners.reject',$profile->user) }}" class="flex gap-1">@csrf<input name="reason" required maxlength="255" placeholder="{{ __('Rejection reason') }}" class="text-xs rounded"><button class="px-3 py-1 rounded bg-red-600 text-white text-xs">{{ __('Reject') }}</button></form>
</div>
@empty<p>{{ __('No venue owner profiles.') }}</p>@endforelse
{{ $profiles->links() }}
</div></x-app-layout>
