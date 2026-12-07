<x-app-layout><div class="max-w-5xl mx-auto p-4"><h1 class="text-xl font-bold mb-4">{{ __('Safe havens') }}</h1>
<form method="POST" action="{{ route('admin.safe-havens.store') }}" class="grid md:grid-cols-3 gap-2 border rounded p-4 mb-4 bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800">@csrf
<input name="name" placeholder="{{ __('Name') }}" maxlength="255" required class="rounded text-sm">
<select name="type" required class="rounded text-sm">
@foreach(\App\Models\SafeHaven::TYPES as $type)
<option value="{{ $type }}">{{ __(ucfirst(str_replace('_', ' ', $type))) }}</option>
@endforeach
</select>
<input name="lat" type="number" step="any" placeholder="{{ __('Latitude') }}" required class="rounded text-sm">
<input name="lng" type="number" step="any" placeholder="{{ __('Longitude') }}" required class="rounded text-sm">
<input name="phone" placeholder="{{ __('Phone') }}" maxlength="30" class="rounded text-sm">
<input name="source" placeholder="{{ __('Source') }}" maxlength="30" class="rounded text-sm">
<button class="bg-indigo-600 text-white rounded px-3 py-2 text-sm md:col-span-3">{{ __('Add') }}</button></form>
@foreach($havens as $haven)<div class="border rounded p-3 mb-2 bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800 text-sm"><b>{{ $haven->name }}</b> · {{ $haven->type }} · {{ number_format((float) $haven->lat, 4) }}, {{ number_format((float) $haven->lng, 4) }}@if($haven->phone) · {{ $haven->phone }}@endif</div>@endforeach
</div></x-app-layout>
