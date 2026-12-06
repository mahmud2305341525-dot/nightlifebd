@push('head')
    <meta name="nl-map-tiles" content="{{ filled(config('services.tomtom.key')) ? '1' : '0' }}">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
@endpush
@push('scripts')
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="/js/nl-map.js?v=5"></script>
@endpush
