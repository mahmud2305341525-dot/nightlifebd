<x-app-layout>
    @include('partials.leaflet')
    <x-slot name="header">
        <h2 class="font-semibold text-xl">{{ __('24/7 Safe Havens — Nearest Police, Hospitals & Pharmacies') }}</h2>
        <p class="text-sm text-slate-500">{{ __('All help points are open 24/7. In a life-threatening emergency, call 999 first. ETA estimated at Dhaka traffic speed (~20 km/h).') }}</p>
    </x-slot>
    <div class="max-w-6xl mx-auto p-4 grid md:grid-cols-2 gap-4">
        <div class="space-y-3">
            {{-- Emergency call --}}
            <a href="tel:999" class="flex items-center justify-center gap-2 rounded-xl bg-red-600 hover:bg-red-500 text-white py-3.5 font-bold text-lg shadow-md transition">
                📞 {{ __('Call 999 (Police / Ambulance / Fire)') }}
            </a>

            {{-- Type filters --}}
            <div class="flex gap-2 text-sm flex-wrap">
                <button data-t="" class="flt px-3 py-1.5 rounded-full border bg-slate-900 text-white font-semibold">{{ __('All') }}</button>
                <button data-t="police" class="flt px-3 py-1.5 rounded-full border bg-white font-semibold">🚓 {{ __('Police') }}</button>
                <button data-t="hospital" class="flt px-3 py-1.5 rounded-full border bg-white font-semibold">🏥 {{ __('Hospital') }}</button>
                <button data-t="pharmacy" class="flt px-3 py-1.5 rounded-full border bg-white font-semibold">💊 {{ __('24/7 Pharmacy') }}</button>
            </div>

            <p id="msg" class="text-sm text-slate-500">{{ __('Finding your location…') }}</p>

            {{-- Stats bar --}}
            <div id="stats" class="hidden grid grid-cols-3 gap-2 text-center text-xs">
                <div class="bg-blue-50 border border-blue-200 rounded-lg py-2">
                    <div id="ct-police" class="text-lg font-bold text-blue-700">—</div>
                    <div class="text-blue-600">{{ __('Police') }}</div>
                </div>
                <div class="bg-red-50 border border-red-200 rounded-lg py-2">
                    <div id="ct-hospital" class="text-lg font-bold text-red-700">—</div>
                    <div class="text-red-600">{{ __('Hospitals') }}</div>
                </div>
                <div class="bg-green-50 border border-green-200 rounded-lg py-2">
                    <div id="ct-pharmacy" class="text-lg font-bold text-green-700">—</div>
                    <div class="text-green-600">{{ __('Pharmacies') }}</div>
                </div>
            </div>

            <ul id="list" class="bg-white rounded-xl shadow-sm divide-y text-sm"></ul>

            <div class="pt-2 space-y-2">
                <h3 class="text-sm font-bold text-slate-800 dark:text-slate-200 flex items-center gap-1.5">
                    <span>🛒</span>
                    <span>{{ __('Live Street Vendors Nearby') }}</span>
                </h3>
                <ul id="vendor-list" class="bg-white dark:bg-slate-900 rounded-xl shadow-sm border border-slate-200 dark:border-slate-800 divide-y dark:divide-slate-800 text-sm"></ul>
            </div>
        </div>
        <div id="map" style="height:560px" class="rounded-2xl border border-slate-300 dark:border-slate-700/80 z-0 shadow-sm"></div>
    </div>
    @push('scripts')
        <script>
            const map = NL.map('map', NL.DHAKA, 12);
            let me = null, type = '', layer = L.layerGroup().addTo(map), vendorLayer = L.layerGroup().addTo(map), allItems = [];

            // Colour-coded circle icons per type
            const typeColor = { police: '#2563eb', hospital: '#dc2626', pharmacy: '#16a34a' };
            const typeEmoji = { police: '🚓', hospital: '🏥', pharmacy: '💊' };

            function makeIcon(t) {
                const c = typeColor[t] || '#64748b';
                return L.divIcon({
                    className: '',
                    html: `<div style="background:${c};width:22px;height:22px;border-radius:50%;border:3px solid white;box-shadow:0 2px 6px #0004"></div>`,
                    iconSize: [22, 22], iconAnchor: [11, 11]
                });
            }

            async function load() {
                if (!me) return;
                const r = await fetch(`{{ route('api.nearest', absolute: false) }}?lat=${me.lat}&lng=${me.lng}${type ? '&type=' + type : ''}`);
                allItems = await r.json();
                renderList(allItems);

                const vr = await fetch(`{{ route('api.nearest-vendors', absolute: false) }}?lat=${me.lat}&lng=${me.lng}`);
                const vendors = await vr.json();
                renderVendors(vendors);
            }

            function renderVendors(vendors) {
                vendorLayer.clearLayers();
                const list = document.getElementById('vendor-list');
                list.innerHTML = '';
                if (!vendors.length) {
                    list.innerHTML = `<li class="p-3 text-xs text-slate-500">${@json(__('No live street vendors nearby right now.'))}</li>`;
                    return;
                }
                vendors.forEach(v => {
                    const vendorPopup = document.createElement('div');
                    const vpStrong = document.createElement('strong');
                    vpStrong.textContent = '🛒 ' + String(v.stall_name || '');
                    vendorPopup.appendChild(vpStrong);
                    vendorPopup.appendChild(document.createElement('br'));
                    vendorPopup.appendChild(document.createTextNode(String(v.type_label || '') + ' · ' + (Number(v.distance_m) / 1000).toFixed(1) + ' km'));

                    L.circleMarker([v.lat, v.lng], {
                        radius: 7,
                        color: '#d97706',
                        fillColor: '#f59e0b',
                        fillOpacity: 0.9,
                        weight: 2,
                    }).addTo(vendorLayer).bindPopup(vendorPopup);

                    const li = document.createElement('li');
                    li.className = 'p-3 flex justify-between items-center gap-2 text-xs';

                    const left = document.createElement('div');
                    left.className = 'min-w-0';
                    const safeVendorUrl = NL.safeUrl(v.url, true);
                    if (safeVendorUrl) {
                        const a = document.createElement('a');
                        a.href = safeVendorUrl;
                        a.className = 'font-bold text-amber-700 dark:text-amber-400 hover:underline truncate block';
                        a.textContent = '🛒 ' + String(v.stall_name || '');
                        left.appendChild(a);
                    } else {
                        const span = document.createElement('span');
                        span.className = 'font-bold text-amber-700 dark:text-amber-400 truncate block';
                        span.textContent = '🛒 ' + String(v.stall_name || '');
                        left.appendChild(span);
                    }
                    const meta = document.createElement('div');
                    meta.className = 'text-slate-500';
                    meta.textContent = String(v.type_label || '') + ' · ' + String(v.area_label || '');
                    left.appendChild(meta);

                    const right = document.createElement('div');
                    right.className = 'text-right shrink-0';
                    const dist = document.createElement('div');
                    dist.className = 'font-bold';
                    dist.textContent = (Number(v.distance_m) / 1000).toFixed(1) + ' km';
                    right.appendChild(dist);
                    if (v.live_until) {
                        const until = document.createElement('div');
                        until.className = 'text-slate-400';
                        until.textContent = @json(__('Until')) + ' ' + String(v.live_until);
                        right.appendChild(until);
                    }

                    li.appendChild(left);
                    li.appendChild(right);
                    list.appendChild(li);
                });
            }

            function renderList(items) {
                layer.clearLayers();
                const list = document.getElementById('list'); list.innerHTML = '';
                const stats = document.getElementById('stats');

                if (!items.length) {
                    list.innerHTML = '<li class="p-3 text-slate-500">{{ __("No help points found. Run: php artisan db:seed --class=SafeHavenSeeder") }}</li>';
                    return;
                }

                // Update type counts
                const counts = { police: 0, hospital: 0, pharmacy: 0 };
                items.forEach(h => { if (counts[h.type] !== undefined) counts[h.type]++; });
                document.getElementById('ct-police').textContent = counts.police;
                document.getElementById('ct-hospital').textContent = counts.hospital;
                document.getElementById('ct-pharmacy').textContent = counts.pharmacy;
                stats.classList.remove('hidden');

                // Render markers + list
                items.slice(0, 10).forEach(h => {
                    const popup = document.createElement('div');
                    const pStrong = document.createElement('strong');
                    pStrong.textContent = String(h.name || '');
                    popup.appendChild(pStrong);
                    popup.appendChild(document.createElement('br'));
                    popup.appendChild(document.createTextNode(String(h.type || '') + (h.phone ? ' · ' + String(h.phone) : '')));
                    popup.appendChild(document.createElement('br'));
                    popup.appendChild(document.createTextNode((Number(h.distance_m) / 1000).toFixed(1) + ' km · ~' + Math.round(Number(h.eta_min) || 1) + ' min'));

                    L.marker([h.lat, h.lng], { icon: makeIcon(h.type) }).addTo(layer)
                        .bindPopup(popup);

                    const li = document.createElement('li');
                    li.className = 'p-3 flex justify-between gap-2 hover:bg-slate-50 transition';
                    const color = typeColor[h.type] || '#64748b';

                    const leftWrap = document.createElement('div');
                    leftWrap.className = 'flex gap-3 items-start min-w-0';
                    const emojiSpan = document.createElement('span');
                    emojiSpan.className = 'text-xl flex-shrink-0';
                    emojiSpan.textContent = typeEmoji[h.type] || '📍';
                    leftWrap.appendChild(emojiSpan);

                    const infoWrap = document.createElement('div');
                    infoWrap.className = 'min-w-0';
                    const nameEl = document.createElement('div');
                    nameEl.className = 'font-semibold truncate';
                    nameEl.style.color = color;
                    nameEl.textContent = String(h.name || '');
                    infoWrap.appendChild(nameEl);

                    const metaEl = document.createElement('div');
                    metaEl.className = 'text-xs text-slate-500';
                    metaEl.appendChild(document.createTextNode(String(h.type || '')));
                    if (h.phone) {
                        const cleanTel = String(h.phone).replace(/[^0-9+]/g, '');
                        metaEl.appendChild(document.createTextNode(' · '));
                        if (cleanTel) {
                            const telLink = document.createElement('a');
                            telLink.href = 'tel:' + cleanTel;
                            telLink.className = 'text-indigo-600 underline';
                            telLink.textContent = String(h.phone);
                            metaEl.appendChild(telLink);
                        } else {
                            metaEl.appendChild(document.createTextNode(String(h.phone)));
                        }
                    }
                    infoWrap.appendChild(metaEl);
                    leftWrap.appendChild(infoWrap);

                    const rightWrap = document.createElement('div');
                    rightWrap.className = 'text-right text-xs flex-shrink-0 space-y-1';
                    const distDiv = document.createElement('div');
                    distDiv.className = 'font-bold';
                    distDiv.textContent = (Number(h.distance_m) / 1000).toFixed(1) + ' km';
                    rightWrap.appendChild(distDiv);
                    const etaDiv = document.createElement('div');
                    etaDiv.className = 'text-slate-500';
                    etaDiv.textContent = '~' + Math.round(Number(h.eta_min) || 1) + ' min';
                    rightWrap.appendChild(etaDiv);

                    const routeParams = new URLSearchParams({
                        from_lat: String(me.lat),
                        from_lng: String(me.lng),
                        to_lat: String(h.lat),
                        to_lng: String(h.lng),
                        venue_name: String(h.name || ''),
                    });
                    const routeLink = document.createElement('a');
                    routeLink.className = 'route-link inline-block text-xs bg-indigo-50 text-indigo-700 px-2 py-0.5 rounded font-semibold hover:bg-indigo-100 transition';
                    routeLink.href = `{{ route('route.index', absolute: false) }}?${routeParams.toString()}`;
                    routeLink.textContent = @json(__('View route'));
                    rightWrap.appendChild(routeLink);

                    li.appendChild(leftWrap);
                    li.appendChild(rightWrap);
                    list.appendChild(li);
                });
            }

            document.querySelectorAll('.flt').forEach(b => b.onclick = () => {
                document.querySelectorAll('.flt').forEach(x => { x.classList.remove('bg-slate-900', 'text-white'); x.classList.add('bg-white'); });
                b.classList.add('bg-slate-900', 'text-white'); b.classList.remove('bg-white');
                type = b.dataset.t; load();
            });

            NL.locate().then(p => {
                me = p;
                document.getElementById('msg').textContent = @json(__('Showing the 10 nearest 24/7 safe havens to your location.'));
                map.setView([p.lat, p.lng], 14);
                L.circleMarker([p.lat, p.lng], { radius: 10, color: '#7c3aed', fillColor: '#a78bfa', fillOpacity: .9, weight: 3 }).addTo(map).bindPopup(@json(__('📍 You are here')));
                load();
            }).catch(() => {
                me = { lat: NL.DHAKA[0], lng: NL.DHAKA[1] };
                document.getElementById('msg').textContent = @json(__('Location unavailable — showing help points near central Dhaka. Enable location for nearest results.'));
                load();
            });
        </script>
    @endpush
</x-app-layout>
