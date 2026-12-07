@php
    $isLive = $profile->isCurrentlyLive();
    $selectedBadges = old('safety_badges', $profile->safety_badges ?? []);
    $showMap = $showLiveMap ?? false;
    $concertRadar = collect($concertRadarEvents ?? []);
    $topConcerts = collect($closestConcerts ?? []);
    $initialLat = (float) old('live_lat', $profile->live_lat ?? ($presets[$profile->service_area]['lat'] ?? 23.7809));
    $initialLng = (float) old('live_lng', $profile->live_lng ?? ($presets[$profile->service_area]['lng'] ?? 90.4071));
    $selectedPrep = (int) old('prep_time_minutes', $profile->prep_time_minutes ?? 10);
    $quickSpots = [
        'Banani' => ['preset' => 'Banani', 'lat' => 23.7937, 'lng' => 90.4066],
        'Dhanmondi' => ['preset' => 'Dhanmondi', 'lat' => 23.7461, 'lng' => 90.3742],
        'Mohammadpur' => ['preset' => 'Mohammadpur', 'lat' => 23.7662, 'lng' => 90.3589],
        'Gulshan 2' => ['preset' => 'Gulshan', 'lat' => 23.7946, 'lng' => 90.4143],
        'Uttara' => ['preset' => 'Uttara', 'lat' => 23.8759, 'lng' => 90.3795],
        'Old Dhaka' => ['preset' => 'Old Dhaka', 'lat' => 23.7104, 'lng' => 90.4074],
    ];
@endphp

<section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5 space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 dark:border-slate-800 pb-3">
        <div>
            <h2 class="text-base font-bold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                <span>📡</span>
                <span>{{ __('Live Shift Broadcast Console') }}</span>
            </h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                {{ __('Set your live Dhaka GPS or neighborhood check-in so nearby late-night diners can find your cart.') }}
            </p>
        </div>
        @if ($isLive)
            <div class="flex items-center gap-2">
                <span class="px-3 py-1 rounded-full text-xs font-bold bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300 border border-emerald-300 dark:border-emerald-700">
                    ● {{ __('LIVE until :t', ['t' => $profile->live_until->format('h:i A')]) }} ({{ $profile->live_until->diffForHumans() }})
                </span>
                <form method="POST" action="{{ route('vendor.live.stop') }}">
                    @csrf
                    <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-xs font-bold shadow-sm transition">
                        {{ __('Close Stall') }}
                    </button>
                </form>
            </div>
        @else
            <span class="px-3 py-1 rounded-full text-xs font-semibold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                {{ __('Offline') }}
            </span>
        @endif
    </div>

    <form method="POST" action="{{ route('vendor.live.start') }}" class="space-y-4">
        @csrf

        {{-- Quick-Jump Dhaka Spot Chips --}}
        <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <span class="font-semibold text-slate-500 dark:text-slate-400 me-1">{{ __('Quick Dhaka Spots:') }}</span>
            @foreach ($quickSpots as $chipLabel => $chipData)
                <button type="button"
                    data-quick-spot
                    data-chip-label="{{ $chipLabel }}"
                    data-preset="{{ $chipData['preset'] }}"
                    data-lat="{{ $chipData['lat'] }}"
                    data-lng="{{ $chipData['lng'] }}"
                    class="px-2.5 py-1 rounded-full border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/80 hover:border-amber-400 hover:text-amber-700 dark:hover:text-amber-300 font-semibold transition">
                    📍 {{ $chipLabel }}
                </button>
            @endforeach
        </div>

        <div class="grid md:grid-cols-3 gap-4 text-xs">
            <div>
                <label for="preset_area" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Dhaka Neighborhood Preset') }}</label>
                <select id="preset_area" name="preset_area"
                        class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
                    <option value="">-- {{ __('Select neighborhood preset') }} --</option>
                    @foreach ($presets as $areaName => $coords)
                        <option value="{{ $areaName }}"
                                data-lat="{{ $coords['lat'] }}"
                                data-lng="{{ $coords['lng'] }}"
                                @selected(old('preset_area', $profile->live_area_label ?: $profile->service_area) === $areaName)>
                            {{ $areaName }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="live_area_label" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Exact Spot / Road Landmark') }}</label>
                <input id="live_area_label" type="text" name="live_area_label" value="{{ old('live_area_label', $profile->live_area_label ?: $profile->service_area) }}"
                       placeholder="{{ __('e.g. Dhanmondi Satmasjid Rd, near 8/A') }}"
                       class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
            </div>

            <div class="flex items-end gap-2">
                <button type="button" id="capture-vendor-gps-btn" class="w-full py-2 px-3 rounded-xl border border-indigo-300 dark:border-indigo-700 bg-indigo-50 dark:bg-indigo-950/50 text-indigo-700 dark:text-indigo-300 font-semibold hover:bg-indigo-100 dark:hover:bg-indigo-900 transition">
                    📍 {{ __('Use Browser GPS') }}
                </button>
            </div>
        </div>

        @if ($showMap)
            <div class="grid lg:grid-cols-12 gap-4 items-start pt-1">
                <div class="lg:col-span-7 space-y-2">
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-semibold text-slate-700 dark:text-slate-200">🗺️ {{ __('Drag Pin or Click Map to Set Exact Cart Location') }}</span>
                        <span class="text-[11px] text-amber-600 dark:text-amber-400 font-medium">{{ __('Violet pins = Upcoming concerts') }}</span>
                    </div>
                    <div id="vendor-live-map" class="w-full h-[300px] rounded-2xl border border-slate-200 dark:border-slate-700 overflow-hidden bg-slate-950 z-0" aria-label="{{ __('Interactive stall location pin picker map') }}"></div>
                </div>

                <div class="lg:col-span-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-800/40 p-4 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">
                            🎵 {{ __('Tonight & Upcoming Crowd Hotspots') }}
                        </h3>
                        <a href="{{ route('vendor.events.index') }}" class="text-[11px] font-semibold text-amber-700 dark:text-amber-400 hover:underline">{{ __('All Events') }} →</a>
                    </div>

                    <div id="concert-radar-list" class="space-y-2.5 text-xs">
                        @forelse ($topConcerts as $concert)
                            <div class="rounded-xl border border-slate-200 dark:border-slate-700/80 bg-white dark:bg-slate-900 p-3 space-y-1.5"
                                 data-radar-lat="{{ $concert['lat'] }}"
                                 data-radar-lng="{{ $concert['lng'] }}">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="font-bold text-slate-900 dark:text-slate-100 leading-snug">{{ $concert['title'] }}</div>
                                    <span class="radar-dist shrink-0 px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300">
                                        {{ $concert['distance_km'] }} km
                                    </span>
                                </div>
                                <div class="text-[11px] text-slate-500 dark:text-slate-400">
                                    {{ $concert['area'] }} · {{ $concert['starts_at_label'] }}
                                </div>
                                <div class="flex items-center justify-between gap-2 pt-0.5">
                                    <span class="text-[11px] font-semibold {{ $concert['remaining_slots'] > 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400' }}">
                                        {{ $concert['total_slots'] > 0 ? __(':n booth slots open', ['n' => $concert['remaining_slots']]) : __('High concert footfall nearby') }}
                                    </span>
                                    <a href="{{ $concert['events_url'] }}" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-[11px] font-bold transition">
                                        {{ __('Apply for Booth') }} →
                                    </a>
                                </div>
                            </div>
                        @empty
                            <p class="text-xs text-slate-500 dark:text-slate-400 py-3">
                                {{ __('No upcoming published Dhaka concerts found right now.') }}
                            </p>
                        @endforelse
                    </div>
                </div>
            </div>
        @endif

        <div class="grid sm:grid-cols-4 gap-4 text-xs">
            <div>
                <label for="live_lat" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Latitude (Dhaka)') }}</label>
                <input id="live_lat" type="number" step="0.000001" name="live_lat" value="{{ $initialLat }}"
                       class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
            </div>

            <div>
                <label for="live_lng" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Longitude (Dhaka)') }}</label>
                <input id="live_lng" type="number" step="0.000001" name="live_lng" value="{{ $initialLng }}"
                       class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
            </div>

            <div>
                <label for="duration_hours" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Open For (Hours)') }}</label>
                <select id="duration_hours" name="duration_hours" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
                    @foreach ([2, 4, 6, 8, 10, 12] as $hrs)
                        <option value="{{ $hrs }}" @selected((int) old('duration_hours', 6) === $hrs)>{{ $hrs }} {{ __('hours') }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="live_crowd_level" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Current Crowd Level') }}</label>
                <select id="live_crowd_level" name="live_crowd_level" class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
                    @foreach ($crowdLevels as $crowdKey => $crowdLabel)
                        <option value="{{ $crowdKey }}" @selected(old('live_crowd_level', $profile->live_crowd_level ?: 'moderate') === $crowdKey)>{{ __($crowdLabel) }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        {{-- Prep-Time Pills + One-Line Stall Broadcast --}}
        <div class="grid md:grid-cols-2 gap-4 pt-1 text-xs">
            <div x-data="{ prep: {{ $selectedPrep }} }">
                <label class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">{{ __('Estimated Kitchen Prep Time') }}</label>
                <input type="hidden" name="prep_time_minutes" :value="prep">
                <div class="flex flex-wrap gap-1.5">
                    @foreach (\App\Models\VendorProfile::PREP_TIME_OPTIONS as $mins)
                        <button type="button"
                            @click="prep = {{ $mins }}"
                            :class="prep === {{ $mins }} ? 'bg-amber-600 text-white border-amber-600 shadow-sm' : 'bg-slate-50 dark:bg-slate-800 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-amber-400'"
                            class="px-3 py-1.5 rounded-full border font-bold transition">
                            ~{{ $mins }} {{ __('min') }}
                        </button>
                    @endforeach
                </div>
            </div>

            <div>
                <label for="live_announcement" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('One-Line Stall Broadcast (max 140 chars)') }}</label>
                <input id="live_announcement" type="text" name="live_announcement" maxlength="140"
                       value="{{ old('live_announcement', $profile->live_announcement) }}"
                       placeholder="{{ __('e.g. Fresh Beef Chaap off the grill — Rd 11 corner') }}"
                       class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
            </div>
        </div>

        <div>
            <div class="text-xs font-semibold text-slate-700 dark:text-slate-300 mb-2">{{ __('Tonight’s Stall Safety & Payment Badges') }}</div>
            <div class="flex flex-wrap gap-2">
                @foreach ($safetyBadges as $badgeKey => $badgeLabel)
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/70 text-xs cursor-pointer">
                        <input type="checkbox" name="safety_badges[]" value="{{ $badgeKey }}" @checked(in_array($badgeKey, $selectedBadges, true)) class="rounded text-amber-600 focus:ring-amber-500">
                        <span>{{ __($badgeLabel) }}</span>
                    </label>
                @endforeach
            </div>
        </div>

        <div class="flex items-center justify-between gap-3 pt-1">
            <span id="gps-feedback" class="text-xs text-slate-500 dark:text-slate-400"></span>
            <button type="submit" class="px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-bold text-xs shadow-sm transition">
                🟢 {{ $isLive ? __('Update Live Shift') : __('Go Live Tonight') }}
            </button>
        </div>
    </form>
</section>

@once
@push('scripts')
<script>
    window._vendorLiveMap = null;
    window._vendorPinMarker = null;

    function updateVendorRadarDistances(lat, lng) {
        const toRad = d => (d * Math.PI) / 180;
        const haversineKm = (la1, ln1, la2, ln2) => {
            const R = 6371;
            const dLat = toRad(la2 - la1);
            const dLng = toRad(ln2 - ln1);
            const a = Math.sin(dLat / 2) ** 2 + Math.cos(toRad(la1)) * Math.cos(toRad(la2)) * Math.sin(dLng / 2) ** 2;
            return (2 * R * Math.asin(Math.min(1, Math.sqrt(a)))).toFixed(1);
        };
        document.querySelectorAll('[data-radar-lat][data-radar-lng]').forEach(card => {
            const el = card.querySelector('.radar-dist');
            if (!el) return;
            const d = haversineKm(lat, lng, parseFloat(card.dataset.radarLat), parseFloat(card.dataset.radarLng));
            el.textContent = d + ' km';
        });
    }

    function moveVendorPin(lat, lng, shouldPan) {
        const la = Number(lat);
        const ln = Number(lng);
        if (!Number.isFinite(la) || !Number.isFinite(ln)) return;
        document.getElementById('live_lat').value = la.toFixed(6);
        document.getElementById('live_lng').value = ln.toFixed(6);
        if (window._vendorPinMarker) {
            window._vendorPinMarker.setLatLng([la, ln]);
        }
        if (shouldPan && window._vendorLiveMap) {
            window._vendorLiveMap.panTo([la, ln], { animate: true });
        }
        updateVendorRadarDistances(la, ln);
    }

    function syncPinFromInputs() {
        const la = parseFloat(document.getElementById('live_lat')?.value);
        const ln = parseFloat(document.getElementById('live_lng')?.value);
        moveVendorPin(la, ln, true);
    }

    function jumpToDhakaSpot(chipLabel, presetName, lat, lng) {
        const presetSelect = document.getElementById('preset_area');
        if (presetSelect && presetName) {
            presetSelect.value = presetName;
        }
        const areaInput = document.getElementById('live_area_label');
        if (areaInput) {
            areaInput.value = chipLabel;
        }
        moveVendorPin(lat, lng, true);
        const msg = document.getElementById('gps-feedback');
        if (msg) msg.textContent = chipLabel + ' ' + @json(__('selected on map.'));
    }

    function applyDhakaPreset(select) {
        const opt = select.options[select.selectedIndex];
        if (!opt || !opt.dataset.lat) return;
        moveVendorPin(opt.dataset.lat, opt.dataset.lng, true);
        const areaInput = document.getElementById('live_area_label');
        if (areaInput && (!areaInput.value || @json(array_keys($presets)).includes(areaInput.value) || areaInput.value === 'Gulshan 2')) {
            areaInput.value = opt.value;
        }
    }

    function captureVendorGps() {
        const msg = document.getElementById('gps-feedback');
        if (!navigator.geolocation) {
            msg.textContent = @json(__('Browser geolocation unavailable. Select a Dhaka preset instead.'));
            return;
        }
        msg.textContent = @json(__('Capturing GPS…'));
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                moveVendorPin(pos.coords.latitude, pos.coords.longitude, true);
                msg.textContent = @json(__('GPS coordinates updated.'));
            },
            () => {
                msg.textContent = @json(__('Location permission denied. Pick a Dhaka preset instead.'));
            },
            { enableHighAccuracy: true, timeout: 8000 }
        );
    }

    @if ($showMap)
    document.addEventListener('DOMContentLoaded', function () {
        const mapEl = document.getElementById('vendor-live-map');
        if (!mapEl || typeof NL === 'undefined' || typeof L === 'undefined') return;

        const initLat = {{ $initialLat }};
        const initLng = {{ $initialLng }};
        const map = NL.map('vendor-live-map', [initLat, initLng], 13, { style: 'night' });
        window._vendorLiveMap = map;

        const stallIcon = L.divIcon({
            className: 'nl-vendor-stall-pin',
            html: '<div style="width:30px;height:30px;border-radius:9999px;background:#f59e0b;border:3px solid #ffffff;box-shadow:0 4px 14px rgba(0,0,0,0.45);display:flex;align-items:center;justify-content:center;font-size:14px;">🛒</div>',
            iconSize: [30, 30],
            iconAnchor: [15, 15],
        });

        const marker = L.marker([initLat, initLng], { icon: stallIcon, draggable: true }).addTo(map);
        const stallTooltipEl = document.createElement('span');
        stallTooltipEl.textContent = @json($profile->stall_name);
        marker.bindTooltip(stallTooltipEl, { direction: 'top', offset: [0, -14] });
        window._vendorPinMarker = marker;

        marker.on('dragend', () => {
            const p = marker.getLatLng();
            moveVendorPin(p.lat, p.lng, false);
        });

        map.on('click', (e) => {
            moveVendorPin(e.latlng.lat, e.latlng.lng, true);
        });

        const concerts = @json($concertRadar);
        concerts.forEach(c => {
            const musicIcon = L.divIcon({
                className: 'nl-concert-radar-pin',
                html: '<div style="width:24px;height:24px;border-radius:9999px;background:#7c3aed;border:2px solid #ede9fe;box-shadow:0 2px 10px rgba(124,58,237,0.45);display:flex;align-items:center;justify-content:center;font-size:11px;">🎵</div>',
                iconSize: [24, 24],
                iconAnchor: [12, 12],
            });
            const m = L.marker([c.lat, c.lng], { icon: musicIcon }).addTo(map);
            const popup = document.createElement('div');
            popup.style.fontSize = '12px';
            popup.style.minWidth = '170px';

            const tEl = document.createElement('div');
            tEl.style.fontWeight = '700';
            tEl.style.color = '#1e293b';
            tEl.textContent = String(c.title || '');
            popup.appendChild(tEl);

            const areaEl = document.createElement('div');
            areaEl.style.color = '#475569';
            areaEl.style.marginTop = '2px';
            areaEl.textContent = String(c.area || '') + ' · ' + String(c.starts_at_label || '');
            popup.appendChild(areaEl);

            const slotEl = document.createElement('div');
            slotEl.style.color = '#6d28d9';
            slotEl.style.fontWeight = '600';
            slotEl.style.marginTop = '4px';
            slotEl.textContent = Number(c.total_slots) > 0 ? String(c.remaining_slots) + ' booth slots' : 'Crowd hotspot';
            popup.appendChild(slotEl);

            const safeEventUrl = NL.safeUrl(c.events_url, true);
            if (safeEventUrl) {
                const a = document.createElement('a');
                a.href = safeEventUrl;
                a.style.display = 'inline-block';
                a.style.marginTop = '6px';
                a.style.color = '#d97706';
                a.style.fontWeight = '700';
                a.textContent = 'Apply for Booth →';
                popup.appendChild(a);
            }

            m.bindPopup(popup);
        });
    });
    @endif

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-quick-spot]').forEach(btn => {
            btn.addEventListener('click', () => {
                jumpToDhakaSpot(
                    btn.dataset.chipLabel || '',
                    btn.dataset.preset || '',
                    parseFloat(btn.dataset.lat),
                    parseFloat(btn.dataset.lng)
                );
            });
        });
        document.getElementById('preset_area')?.addEventListener('change', function () {
            applyDhakaPreset(this);
        });
        document.getElementById('capture-vendor-gps-btn')?.addEventListener('click', captureVendorGps);
        document.getElementById('live_lat')?.addEventListener('change', syncPinFromInputs);
        document.getElementById('live_lng')?.addEventListener('change', syncPinFromInputs);
    });
</script>
@endpush
@endonce
