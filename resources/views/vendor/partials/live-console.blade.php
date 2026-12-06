@php
    $isLive = $profile->isCurrentlyLive();
    $selectedBadges = old('safety_badges', $profile->safety_badges ?? []);
@endphp

<section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5 space-y-4">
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
        <div class="grid md:grid-cols-3 gap-4 text-xs">
            <div>
                <label for="preset_area" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Dhaka Neighborhood Preset') }}</label>
                <select id="preset_area" name="preset_area" onchange="applyDhakaPreset(this)"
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
                <button type="button" onclick="captureVendorGps()" class="w-full py-2 px-3 rounded-xl border border-indigo-300 dark:border-indigo-700 bg-indigo-50 dark:bg-indigo-950/50 text-indigo-700 dark:text-indigo-300 font-semibold hover:bg-indigo-100 dark:hover:bg-indigo-900 transition">
                    📍 {{ __('Use My Current GPS') }}
                </button>
            </div>
        </div>

        <div class="grid sm:grid-cols-4 gap-4 text-xs">
            <div>
                <label for="live_lat" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Latitude (Dhaka)') }}</label>
                <input id="live_lat" type="number" step="0.000001" name="live_lat" value="{{ old('live_lat', $profile->live_lat ?? ($presets[$profile->service_area]['lat'] ?? 23.7461)) }}"
                       class="w-full rounded-xl border-slate-300 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 text-xs">
            </div>

            <div>
                <label for="live_lng" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">{{ __('Longitude (Dhaka)') }}</label>
                <input id="live_lng" type="number" step="0.000001" name="live_lng" value="{{ old('live_lng', $profile->live_lng ?? ($presets[$profile->service_area]['lng'] ?? 90.3742)) }}"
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
    function applyDhakaPreset(select) {
        const opt = select.options[select.selectedIndex];
        if (!opt || !opt.dataset.lat) return;
        document.getElementById('live_lat').value = opt.dataset.lat;
        document.getElementById('live_lng').value = opt.dataset.lng;
        const areaInput = document.getElementById('live_area_label');
        if (areaInput && (!areaInput.value || @json(array_keys($presets)).includes(areaInput.value))) {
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
                document.getElementById('live_lat').value = pos.coords.latitude.toFixed(6);
                document.getElementById('live_lng').value = pos.coords.longitude.toFixed(6);
                msg.textContent = @json(__('GPS coordinates updated.'));
            },
            () => {
                msg.textContent = @json(__('Location permission denied. Pick a Dhaka preset instead.'));
            },
            { enableHighAccuracy: true, timeout: 8000 }
        );
    }
</script>
@endpush
@endonce
