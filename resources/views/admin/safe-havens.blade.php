<x-app-layout><div class="max-w-5xl mx-auto p-4"><h1 class="text-xl font-bold mb-4">{{ __('Safe havens') }}</h1>
<form method="POST" action="{{ route('admin.safe-havens.store') }}" class="grid md:grid-cols-3 gap-2 border rounded p-4 mb-4">@csrf
@foreach(['name'=>'Name','type'=>'Type','address'=>'Address','lat'=>'Latitude','lng'=>'Longitude','phone'=>'Phone','source'=>'Source'] as $field=>$label)<input name="{{ $field }}" placeholder="{{ __($label) }}" required="{{ in_array($field,['name','type','address','lat','lng']) ? 'required' : '' }}" class="rounded text-sm"></input>@endforeach
<button class="bg-indigo-600 text-white rounded px-3 py-2 text-sm">{{ __('Add') }}</button></form>
@foreach($havens as $haven)<div class="border rounded p-3 mb-2 bg-white dark:bg-slate-900"><b>{{ $haven->name }}</b> · {{ $haven->address }}</div>@endforeach
</div></x-app-layout>
