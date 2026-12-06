<x-app-layout>
    @include('partials.leaflet')
    @push('head')
        <style>
            .nl-cmd-pill { transition: all 160ms ease; }
            @keyframes heatPulse { 0%,100%{opacity:1} 50%{opacity:.65} }
            .heat-loading { animation: heatPulse .8s infinite; }
        </style>
    @endpush

    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-semibold text-xl text-slate-800 dark:text-slate-100">🛡️ {{ __('Dhaka Night-Safety Command Map') }}</h2>
                <p class="text-sm text-slate-500 dark:text-slate-400">{{ __('Tap anywhere on the map to inspect local safety score, verified corridors, dark spots, live stalls, and nearest 24/7 help points.') }}</p>
            </div>
            <span id="risk-badge" class="border rounded-full px-3 py-1 text-xs font-bold bg-slate-900/90 text-slate-100 border-slate-700">● {{ __('Loading…') }}</span>
        </div>
    </x-slot>

    <div class="max-w-7xl mx-auto p-4 space-y-3">

        {{-- Top KPI Strip --}}
        <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 text-xs">
            <div class="bg-slate-900/95 border border-slate-800 rounded-xl px-3.5 py-2.5 flex items-center justify-between shadow-sm">
                <span class="text-slate-400 font-medium">🔥 {{ __('Hotspots') }}</span>
                <span id="kpi-hotspots" class="text-base font-extrabold text-cyan-400 tabular-nums">--</span>
            </div>
            <div class="bg-slate-900/95 border border-slate-800 rounded-xl px-3.5 py-2.5 flex items-center justify-between shadow-sm">
                <span class="text-slate-400 font-medium">🌑 {{ __('Dark Spots') }}</span>
                <span id="kpi-darkspots" class="text-base font-extrabold text-amber-400 tabular-nums">--</span>
            </div>
            <div class="bg-slate-900/95 border border-slate-800 rounded-xl px-3.5 py-2.5 flex items-center justify-between shadow-sm">
                <span class="text-slate-400 font-medium">🛡️ {{ __('Safe Havens') }}</span>
                <span id="kpi-havens" class="text-base font-extrabold text-emerald-400 tabular-nums">--</span>
            </div>
            <div class="bg-slate-900/95 border border-slate-800 rounded-xl px-3.5 py-2.5 flex items-center justify-between shadow-sm">
                <span class="text-slate-400 font-medium">🛒 {{ __('Live Vendors') }}</span>
                <span id="kpi-vendors" class="text-base font-extrabold text-orange-400 tabular-nums">--</span>
            </div>
            <div class="col-span-2 sm:col-span-1 bg-slate-900/95 border border-slate-800 rounded-xl px-3.5 py-2.5 flex items-center justify-between shadow-sm">
                <span class="text-slate-400 font-medium">📰 {{ __('News Advisories') }}</span>
                <span id="kpi-news" class="text-base font-extrabold text-sky-400 tabular-nums">--</span>
            </div>
        </div>

        {{-- Command Control Panel --}}
        <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-4 space-y-3">

            {{-- Neighborhood Quick-Jump Pills --}}
            <div class="flex items-center gap-1.5 flex-wrap text-xs">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:text-slate-500 mr-1">📍 {{ __('Quick Jump') }}:</span>
                @php
                    $dhakaHubs = [
                        ['Dhanmondi', 23.7461, 90.3742],
                        ['Banani', 23.7937, 90.4066],
                        ['Gulshan', 23.7925, 90.4152],
                        ['Uttara', 23.8759, 90.3795],
                        ['Mohammadpur', 23.7662, 90.3586],
                        ['Old Dhaka', 23.7104, 90.4074],
                        ['Mirpur', 23.8069, 90.3687],
                        ['Shahbagh / TSC', 23.7336, 90.3955],
                    ];
                @endphp
                @foreach ($dhakaHubs as [$hubName, $hubLat, $hubLng])
                    <button type="button"
                        class="hub-btn nl-cmd-pill px-2.5 py-1 rounded-full border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/80 text-slate-700 dark:text-slate-200 hover:border-indigo-500 hover:text-indigo-600 dark:hover:text-indigo-300 font-semibold"
                        data-hub="{{ $hubName }}"
                        data-lat="{{ $hubLat }}"
                        data-lng="{{ $hubLng }}">
                        {{ __($hubName) }}
                    </button>
                @endforeach
            </div>

            {{-- Time-of-Night Scrubber + Play Night --}}
            <div class="flex flex-wrap items-center justify-between gap-3 pt-1 border-t border-slate-100 dark:border-slate-800">
                <div class="flex items-center gap-1.5 flex-wrap text-xs" role="group" aria-label="{{ __('Time of Night') }}">
                    @foreach ([
                        'all' => __('All Night'),
                        'evening' => __('Evening (6–9 PM)'),
                        'late_night' => __('Late Night (9 PM–12 AM)'),
                        'after_midnight' => __('After Midnight (12–4 AM)'),
                    ] as $tbKey => $tbLabel)
                        <button type="button"
                            class="time-btn nl-cmd-pill px-3 py-1.5 rounded-xl font-semibold border {{ $tbKey === 'all' ? 'bg-indigo-600 text-white border-indigo-500 shadow-sm' : 'bg-slate-50 dark:bg-slate-800/80 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-indigo-400' }}"
                            data-bucket="{{ $tbKey }}">
                            {{ $tbLabel }}
                        </button>
                    @endforeach
                </div>

                <button id="btn-play" type="button"
                    class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold shadow-sm transition shrink-0">
                    <span id="play-icon">▶</span>
                    <span id="play-label">{{ __('Play Night') }}</span>
                </button>
            </div>

            {{-- Risk Category Filter Chips + Map Overlays --}}
            <div class="flex flex-wrap items-center justify-between gap-3 pt-1 border-t border-slate-100 dark:border-slate-800 text-xs">
                <div class="flex items-center gap-1.5 flex-wrap" role="group" aria-label="{{ __('Risk Category') }}">
                    @foreach ([
                        'all' => __('All Risks'),
                        'lighting' => __('Dark Spots / Lighting'),
                        'harassment' => __('Harassment'),
                        'theft' => __('Theft / Snatching'),
                        'traffic' => __('Traffic & News'),
                    ] as $catKey => $catLabel)
                        <button type="button"
                            class="cat-btn nl-cmd-pill px-2.5 py-1 rounded-full font-semibold border {{ $catKey === 'all' ? 'bg-slate-900 dark:bg-indigo-950/80 text-white dark:text-indigo-200 border-slate-700 dark:border-indigo-600' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-indigo-400' }}"
                            data-category="{{ $catKey }}">
                            {{ $catLabel }}
                        </button>
                    @endforeach
                </div>

                <div class="flex flex-wrap items-center gap-3 text-slate-700 dark:text-slate-300">
                    <label class="flex items-center gap-1.5 cursor-pointer select-none">
                        <input type="checkbox" id="toggle-incidents" checked class="accent-red-500 w-3.5 h-3.5">
                        <span class="w-2.5 h-2.5 rounded-full bg-red-500 inline-block"></span> {{ __('Incidents') }}
                    </label>
                    <label class="flex items-center gap-1.5 cursor-pointer select-none">
                        <input type="checkbox" id="toggle-darkspots" checked class="accent-amber-500 w-3.5 h-3.5">
                        <span class="w-2.5 h-2.5 rounded-full bg-amber-400 inline-block"></span> {{ __('Dark spots') }}
                    </label>
                    <label class="flex items-center gap-1.5 cursor-pointer select-none">
                        <input type="checkbox" id="toggle-news" checked class="accent-sky-500 w-3.5 h-3.5">
                        <span class="w-2.5 h-2.5 rounded-full bg-sky-500 inline-block"></span> {{ __('Live News Advisories') }}
                    </label>
                    <label class="flex items-center gap-1.5 cursor-pointer select-none">
                        <input type="checkbox" id="toggle-vendors" checked class="accent-amber-600 w-3.5 h-3.5">
                        <span class="w-2.5 h-2.5 rounded-full bg-amber-600 inline-block"></span> {{ __('Live Street Vendors') }}
                    </label>
                    @if (!empty($trafficEnabled))
                        <button type="button" id="toggle-traffic" class="px-2.5 py-1 rounded-md border border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 font-semibold text-slate-700 dark:text-slate-200 hover:bg-indigo-50 dark:hover:bg-indigo-950/50 transition">
                            🚦 {{ __('Live Traffic') }}: {{ __('Off') }}
                        </button>
                    @endif
                    <span id="point-count" class="text-slate-400 dark:text-slate-500 tabular-nums"></span>
                </div>
            </div>
        </div>

        {{-- Command Map Canvas --}}
        <div class="relative">
            <div id="map" style="height:590px" class="rounded-2xl border border-slate-300 dark:border-slate-700/80 z-0 shadow-sm"></div>

            {{-- Click-Anywhere Zone Safety Briefing Card --}}
            <div id="zone-inspector" class="hidden absolute bottom-3 right-3 z-[500] w-80 max-w-[calc(100%-1.5rem)] bg-slate-900/95 backdrop-blur-md text-slate-100 rounded-2xl border border-slate-700/80 shadow-2xl p-4 space-y-3 text-xs">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="text-[10px] font-bold uppercase tracking-wider text-indigo-400">{{ __('Zone Safety Briefing') }}</div>
                        <div id="zi-area" class="text-sm font-bold text-white truncate">Dhaka</div>
                        <div id="zi-coords" class="text-[11px] font-mono text-slate-400"></div>
                    </div>
                    <button type="button" id="zi-close" class="text-slate-400 hover:text-white px-1.5 py-0.5 rounded-md hover:bg-slate-800" aria-label="{{ __('Close') }}">✕</button>
                </div>

                <div class="flex items-center justify-between gap-2 bg-slate-800/80 border border-slate-700/70 rounded-xl px-3 py-2">
                    <div>
                        <div class="text-[10px] text-slate-400 uppercase font-semibold">{{ __('Zone Score') }}</div>
                        <div class="text-xl font-extrabold tabular-nums text-white"><span id="zi-score">--</span><span class="text-xs font-normal text-slate-400">/100</span></div>
                    </div>
                    <span id="zi-risk-pill" class="px-2.5 py-1 rounded-full text-[11px] font-bold border"></span>
                </div>

                <div class="grid grid-cols-4 gap-1.5 text-center">
                    <div class="bg-slate-800/70 rounded-lg p-1.5">
                        <div id="zi-c-reports" class="font-bold text-rose-400 tabular-nums">0</div>
                        <div class="text-[10px] text-slate-400">{{ __('Reports') }}</div>
                    </div>
                    <div class="bg-slate-800/70 rounded-lg p-1.5">
                        <div id="zi-c-dark" class="font-bold text-amber-400 tabular-nums">0</div>
                        <div class="text-[10px] text-slate-400">{{ __('Dark') }}</div>
                    </div>
                    <div class="bg-slate-800/70 rounded-lg p-1.5">
                        <div id="zi-c-vendors" class="font-bold text-orange-400 tabular-nums">0</div>
                        <div class="text-[10px] text-slate-400">{{ __('Vendors') }}</div>
                    </div>
                    <div class="bg-slate-800/70 rounded-lg p-1.5">
                        <div id="zi-c-news" class="font-bold text-sky-400 tabular-nums">0</div>
                        <div class="text-[10px] text-slate-400">{{ __('News') }}</div>
                    </div>
                </div>

                <div id="zi-categories" class="flex flex-wrap gap-1"></div>

                <div id="zi-haven-box" class="bg-emerald-950/40 border border-emerald-800/60 rounded-xl p-2.5 space-y-0.5">
                    <div class="text-[10px] font-bold uppercase tracking-wider text-emerald-400">🛡️ {{ __('Nearest 24/7 Safe Haven') }}</div>
                    <div id="zi-haven-name" class="font-bold text-slate-100 truncate"></div>
                    <div id="zi-haven-meta" class="text-[11px] text-emerald-300"></div>
                </div>

                <div class="grid grid-cols-2 gap-2 pt-0.5">
                    <a id="zi-route-link" href="{{ route('route.index') }}" class="text-center py-2 px-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white font-bold transition">
                        🧭 {{ __('Plan Safe Route Here') }}
                    </a>
                    <a id="zi-report-link" href="{{ route('reports.create') }}" class="text-center py-2 px-2.5 rounded-xl border border-slate-600 bg-slate-800 hover:bg-slate-700 text-slate-100 font-bold transition">
                        📝 {{ __('Report Issue Here') }}
                    </a>
                </div>
            </div>

            {{-- Dark-Glass Intensity Legend --}}
            <div class="absolute bottom-4 left-4 z-[500] bg-slate-900/90 backdrop-blur-md rounded-xl shadow-lg p-3 text-xs space-y-2 border border-slate-700/80 text-slate-200 pointer-events-none">
                <div class="font-bold text-slate-100">{{ __('Intensity Legend') }}</div>
                <div class="w-40 h-2.5 rounded-full" style="background: linear-gradient(to right, #06b6d4, #f59e0b, #f97316, #ef4444);"></div>
                <div class="flex justify-between text-[10px] text-slate-400 font-medium">
                    <span>{{ __('Low') }}</span>
                    <span>{{ __('Moderate') }}</span>
                    <span>{{ __('Elevated') }}</span>
                    <span>{{ __('High Caution') }}</span>
                </div>
            </div>

            {{-- Loading overlay --}}
            <div id="loading" class="hidden absolute inset-0 bg-slate-950/40 backdrop-blur-[2px] rounded-2xl flex items-center justify-center z-[400]">
                <div class="bg-slate-900 rounded-xl px-5 py-3 shadow-lg border border-slate-700 flex items-center gap-3">
                    <svg class="w-5 h-5 animate-spin text-indigo-400" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg>
                    <span class="text-sm font-semibold text-slate-200">{{ __('Updating heatmap…') }}</span>
                </div>
            </div>
        </div>

        {{-- Info strip --}}
        <div class="bg-gradient-to-r from-indigo-50 to-blue-50 dark:from-indigo-950/40 dark:to-blue-950/30 border border-indigo-100 dark:border-indigo-800 rounded-xl p-4 text-sm text-indigo-800 dark:text-indigo-200">
            <span class="font-bold">📊 {{ __('How risk is calculated:') }}</span>
            {{ __('Each point = severity/5 × reporter trust score × time-match factor. Click anywhere on Dhaka to inspect live safety score, nearby hazards, and closest 24/7 safe havens.') }}
        </div>
    </div>

    @push('scripts')
    <script src="/js/leaflet-heat.js"></script>
    <script>
        const map = NL.map('map', NL.DHAKA, 12);

        let heatAll = null;
        let newsAdvisories = [];
        let liveVendors = [];
        let newsLayer = L.layerGroup().addTo(map);
        let vendorLayer = L.layerGroup().addTo(map);
        let inspectorLayer = L.layerGroup().addTo(map);
        let trafficLayer = null, trafficOn = false;

        let activeTimeBucket = 'all';
        let activeCategory = 'all';
        let showIncidents = true, showDarkSpots = true, showNews = true, showVendors = true;
        let playing = false, playTimer = null;
        const playSequence = ['evening', 'late_night', 'after_midnight'];
        let playIdx = 0;

        const loading   = document.getElementById('loading');
        const countEl   = document.getElementById('point-count');
        const riskBadge = document.getElementById('risk-badge');

        function heatStyleForZoom(z) {
            if (z <= 11) return { radius: 22, blur: 18 };
            if (z === 12) return { radius: 28, blur: 22 };
            if (z === 13) return { radius: 34, blur: 25 };
            if (z === 14) return { radius: 40, blur: 28 };
            return { radius: 46, blur: 32 };
        }

        map.on('zoomend', () => {
            if (!heatAll || typeof heatAll.setOptions !== 'function') return;
            const style = heatStyleForZoom(map.getZoom());
            heatAll.setOptions(style);
            heatAll.redraw();
        });

        function renderLiveVendors() {
            vendorLayer.clearLayers();
            if (!showVendors || !liveVendors.length) return;
            liveVendors.forEach(v => {
                const routeUrl = `{{ route('route.index') }}?to_lat=${encodeURIComponent(v.lat)}&to_lng=${encodeURIComponent(v.lng)}&venue_name=${encodeURIComponent(v.stall_name)}`;
                const popupHtml = `<div style="min-width:200px;font-size:12px;">
                    <div style="font-weight:700;color:#fbbf24;margin-bottom:2px;">🛒 ${NL.esc(v.stall_name)}</div>
                    <div style="color:#cbd5e1;margin-bottom:4px;">${NL.esc(v.type_label || '')}${v.area_label ? ' · ' + NL.esc(v.area_label) : ''}</div>
                    <div style="font-size:11px;color:#94a3b8;margin-bottom:6px;">
                        ${v.live_until_human ? @json(__('Open until')) + ' ' + NL.esc(v.live_until_human) : ''}
                        ${v.crowd_level ? ' · ' + NL.esc(v.crowd_level) : ''}
                    </div>
                    <div style="display:flex;gap:10px;">
                        <a href="${NL.esc(v.url)}" style="color:#fbbf24;font-weight:700;text-decoration:underline;">${@json(__('Menu & Deals'))}</a>
                        <a href="${NL.esc(routeUrl)}" style="color:#818cf8;font-weight:700;text-decoration:underline;">${@json(__('Safe Route'))}</a>
                    </div>
                </div>`;
                L.circleMarker([v.lat, v.lng], {
                    radius: 8,
                    color: '#d97706',
                    fillColor: '#f59e0b',
                    fillOpacity: 0.92,
                    weight: 2,
                }).bindPopup(popupHtml).addTo(vendorLayer);
            });
        }

        function renderNewsAdvisories() {
            newsLayer.clearLayers();
            if (!showNews || !newsAdvisories.length) return;
            newsAdvisories.forEach(item => {
                const safeHref = (typeof item.source_url === 'string' && /^https?:\/\//i.test(item.source_url)) ? item.source_url : '#';
                const popupHtml = `<div style="min-width:210px;font-size:12px;">
                    <div style="font-weight:700;color:#38bdf8;margin-bottom:2px;">📰 ${NL.esc(item.category_label || 'Advisory')}${item.area_name ? ' · ' + NL.esc(item.area_name) : ''}</div>
                    <div style="font-weight:600;margin-bottom:4px;color:#f1f5f9;">${NL.esc(item.title)}</div>
                    ${item.summary ? `<div style="color:#cbd5e1;margin-bottom:4px;">${NL.esc(item.summary)}</div>` : ''}
                    <div style="font-size:11px;color:#94a3b8;display:flex;justify-content:space-between;gap:8px;">
                        <span>${NL.esc(item.source_name || '')}${item.published_human ? ' · ' + NL.esc(item.published_human) : ''}</span>
                        <a href="${NL.esc(safeHref)}" target="_blank" rel="noopener noreferrer" style="color:#818cf8;font-weight:600;text-decoration:underline;">${@json(__('Source'))} ↗</a>
                    </div>
                </div>`;
                L.circleMarker([item.lat, item.lng], {
                    radius: 8,
                    color: '#0284c7',
                    fillColor: '#38bdf8',
                    fillOpacity: 0.9,
                    weight: 2,
                }).bindPopup(popupHtml).addTo(newsLayer);
            });
        }

        function riskSummary(points) {
            if (!points.length) return { label: @json(__('No data')), cls: 'bg-slate-800 text-slate-300 border-slate-700' };
            const avg = points.reduce((s, p) => s + (p[2] || 0), 0) / points.length;
            if (avg < 0.28) return { label: '🟢 ' + @json(__('Low Risk')), cls: 'bg-emerald-950/80 text-emerald-300 border-emerald-700' };
            if (avg < 0.56) return { label: '🟡 ' + @json(__('Moderate Risk')), cls: 'bg-amber-950/80 text-amber-300 border-amber-700' };
            return { label: '🔴 ' + @json(__('High Risk')), cls: 'bg-rose-950/80 text-rose-300 border-rose-700' };
        }

        function updateKpis(summary) {
            if (!summary) return;
            document.getElementById('kpi-hotspots').textContent = String(summary.hotspot_count ?? 0);
            document.getElementById('kpi-darkspots').textContent = String(summary.dark_spot_count ?? 0);
            document.getElementById('kpi-havens').textContent = String(summary.safe_haven_count ?? 0);
            document.getElementById('kpi-vendors').textContent = String(summary.live_vendor_count ?? 0);
            document.getElementById('kpi-news').textContent = String(summary.news_advisory_count ?? 0);
        }

        function drawHeatFromData(data) {
            const pts = [];
            const dark = data.dark_spots || [];

            if (showIncidents && showDarkSpots) {
                (data.points || []).forEach(p => pts.push(p));
            } else if (showIncidents) {
                const limit = Math.max(0, (data.points || []).length - dark.length);
                (data.points || []).slice(0, limit).forEach(p => pts.push(p));
            } else if (showDarkSpots) {
                dark.forEach(d => pts.push([d.lat, d.lng, 0.55]));
            }

            if (!heatAll) {
                if (typeof L.heatLayer === 'function') {
                    const style = heatStyleForZoom(map.getZoom());
                    heatAll = L.heatLayer(pts, {
                        radius: style.radius,
                        blur: style.blur,
                        maxZoom: 16,
                        minOpacity: 0.35,
                        gradient: { 0.2: '#06b6d4', 0.45: '#f59e0b', 0.72: '#f97316', 1.0: '#ef4444' }
                    }).addTo(map);
                }
            } else {
                heatAll.setLatLngs(pts);
            }

            const rs = riskSummary(pts);
            riskBadge.textContent = rs.label;
            riskBadge.className = `border rounded-full px-3 py-1 text-xs font-bold ${rs.cls}`;
            countEl.textContent = pts.length + ' ' + @json(__('data points'));
        }

        let lastHeatData = null;

        async function loadHeatmap() {
            loading.classList.remove('hidden');
            try {
                const params = new URLSearchParams({
                    time_bucket: activeTimeBucket,
                    category: activeCategory,
                });
                const res = await fetch(`{{ route('api.heat') }}?${params.toString()}`);
                const data = await res.json();
                lastHeatData = data;
                newsAdvisories = data.news_advisories || [];
                liveVendors = data.live_vendors || [];

                updateKpis(data.summary);
                drawHeatFromData(data);
                renderNewsAdvisories();
                renderLiveVendors();
            } catch (err) {
                console.error('Heatmap load error:', err);
                riskBadge.textContent = '❌ ' + @json(__('Error loading data'));
            } finally {
                loading.classList.add('hidden');
            }
        }

        // Time-of-Night buttons
        function setTimeBucket(bucket) {
            activeTimeBucket = bucket;
            document.querySelectorAll('.time-btn').forEach(btn => {
                const on = btn.dataset.bucket === bucket;
                btn.className = 'time-btn nl-cmd-pill px-3 py-1.5 rounded-xl font-semibold border ' + (
                    on
                        ? 'bg-indigo-600 text-white border-indigo-500 shadow-sm'
                        : 'bg-slate-50 dark:bg-slate-800/80 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-indigo-400'
                );
            });
            loadHeatmap();
        }

        document.querySelectorAll('.time-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                if (playing) stopPlay();
                setTimeBucket(btn.dataset.bucket);
            });
        });

        // Play Night toggle (Evening -> Late Night -> After Midnight every 2.2s)
        const btnPlay = document.getElementById('btn-play');
        const playIcon = document.getElementById('play-icon');
        const playLabel = document.getElementById('play-label');

        function stopPlay() {
            playing = false;
            clearInterval(playTimer);
            playIcon.textContent = '▶';
            playLabel.textContent = @json(__('Play Night'));
            btnPlay.classList.remove('bg-rose-600', 'hover:bg-rose-500');
            btnPlay.classList.add('bg-indigo-600', 'hover:bg-indigo-500');
        }

        btnPlay.addEventListener('click', () => {
            if (playing) {
                stopPlay();
                return;
            }
            playing = true;
            playIcon.textContent = '⏸';
            playLabel.textContent = @json(__('Pause'));
            btnPlay.classList.remove('bg-indigo-600', 'hover:bg-indigo-500');
            btnPlay.classList.add('bg-rose-600', 'hover:bg-rose-500');

            playIdx = 0;
            setTimeBucket(playSequence[playIdx]);
            playTimer = setInterval(() => {
                playIdx = (playIdx + 1) % playSequence.length;
                setTimeBucket(playSequence[playIdx]);
            }, 2200);
        });

        // Risk Category chips
        document.querySelectorAll('.cat-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                activeCategory = btn.dataset.category;
                document.querySelectorAll('.cat-btn').forEach(b => {
                    const on = b.dataset.category === activeCategory;
                    b.className = 'cat-btn nl-cmd-pill px-2.5 py-1 rounded-full font-semibold border ' + (
                        on
                            ? 'bg-slate-900 dark:bg-indigo-950/80 text-white dark:text-indigo-200 border-slate-700 dark:border-indigo-600'
                            : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:border-indigo-400'
                    );
                });
                loadHeatmap();
            });
        });

        // Layer checkboxes & Traffic toggle
        document.getElementById('toggle-incidents').addEventListener('change', e => {
            showIncidents = e.target.checked;
            if (lastHeatData) drawHeatFromData(lastHeatData);
        });
        document.getElementById('toggle-darkspots').addEventListener('change', e => {
            showDarkSpots = e.target.checked;
            if (lastHeatData) drawHeatFromData(lastHeatData);
        });
        document.getElementById('toggle-news')?.addEventListener('change', e => {
            showNews = e.target.checked;
            renderNewsAdvisories();
        });
        document.getElementById('toggle-vendors')?.addEventListener('change', e => {
            showVendors = e.target.checked;
            renderLiveVendors();
        });

        const trafficBtn = document.getElementById('toggle-traffic');
        if (trafficBtn) {
            trafficBtn.addEventListener('click', () => {
                trafficOn = !trafficOn;
                if (trafficOn) {
                    if (!trafficLayer) trafficLayer = L.tileLayer('/api/traffic/tiles/{z}/{x}/{y}.png', { opacity: 0.75, maxZoom: 19, updateWhenIdle: true, keepBuffer: 1 });
                    trafficLayer.addTo(map);
                    trafficBtn.textContent = '🚦 ' + @json(__('Live Traffic')) + ': ' + @json(__('On'));
                } else {
                    if (trafficLayer) map.removeLayer(trafficLayer);
                    trafficBtn.textContent = '🚦 ' + @json(__('Live Traffic')) + ': ' + @json(__('Off'));
                }
            });
        }

        // Click-Anywhere Zone Safety Inspector
        const inspectorCard = document.getElementById('zone-inspector');
        const riskLabels = {
            safe: { text: @json(__('Safe')), cls: 'bg-emerald-950 text-emerald-300 border-emerald-700' },
            moderate: { text: @json(__('Moderate')), cls: 'bg-amber-950 text-amber-300 border-amber-700' },
            caution: { text: @json(__('Caution')), cls: 'bg-orange-950 text-orange-300 border-orange-700' },
            high_risk: { text: @json(__('High Risk')), cls: 'bg-rose-950 text-rose-300 border-rose-700' },
        };

        async function inspectZone(lat, lng) {
            inspectorLayer.clearLayers();
            L.circle([lat, lng], {
                radius: 1200,
                color: '#6366f1',
                weight: 1.5,
                dashArray: '6 6',
                fillColor: '#6366f1',
                fillOpacity: 0.08,
                interactive: false,
            }).addTo(inspectorLayer);

            L.marker([lat, lng], {
                icon: L.divIcon({
                    className: '',
                    html: '<div class="nl-step-pulse"></div>',
                    iconSize: [26, 26],
                    iconAnchor: [13, 13],
                }),
                interactive: false,
            }).addTo(inspectorLayer);

            inspectorCard.classList.remove('hidden');
            document.getElementById('zi-area').textContent = @json(__('Inspecting zone…'));
            document.getElementById('zi-coords').textContent = `${lat.toFixed(4)}, ${lng.toFixed(4)}`;

            try {
                const res = await fetch(`{{ route('api.heat.inspect') }}?lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}`);
                if (!res.ok) {
                    document.getElementById('zi-area').textContent = @json(__('Outside Dhaka inspection bounds'));
                    return;
                }
                const z = await res.json();
                document.getElementById('zi-area').textContent = z.area_label || 'Dhaka';
                document.getElementById('zi-coords').textContent = `${Number(z.lat).toFixed(4)}, ${Number(z.lng).toFixed(4)} · ${z.radius_km} km`;
                document.getElementById('zi-score').textContent = String(z.safety_score);

                const rl = riskLabels[z.risk_level] || riskLabels.moderate;
                const pill = document.getElementById('zi-risk-pill');
                pill.textContent = rl.text;
                pill.className = `px-2.5 py-1 rounded-full text-[11px] font-bold border ${rl.cls}`;

                document.getElementById('zi-c-reports').textContent = String(z.counts?.reports ?? 0);
                document.getElementById('zi-c-dark').textContent = String(z.counts?.dark_spots ?? 0);
                document.getElementById('zi-c-vendors').textContent = String(z.counts?.live_vendors ?? 0);
                document.getElementById('zi-c-news').textContent = String(z.counts?.news_advisories ?? 0);

                const catBox = document.getElementById('zi-categories');
                const breakdown = z.category_breakdown || [];
                catBox.innerHTML = breakdown.length
                    ? breakdown.map(c => `<span class="px-2 py-0.5 rounded-full bg-slate-800 border border-slate-700 text-slate-300 text-[10px] font-semibold">${NL.esc(c.label)} (${Number(c.count)})</span>`).join('')
                    : `<span class="text-[11px] text-slate-400">${NL.esc(@json(__('No recent incidents in this radius.')))}</span>`;

                const havenBox = document.getElementById('zi-haven-box');
                if (z.nearest_haven) {
                    havenBox.classList.remove('hidden');
                    document.getElementById('zi-haven-name').textContent = z.nearest_haven.name;
                    const distTxt = z.nearest_haven.distance_m >= 1000
                        ? `${(z.nearest_haven.distance_m / 1000).toFixed(1)} km`
                        : `${z.nearest_haven.distance_m} m`;
                    document.getElementById('zi-haven-meta').textContent = `${z.nearest_haven.type.replace('_', ' ')} · ${distTxt}`;
                } else {
                    havenBox.classList.add('hidden');
                }

                document.getElementById('zi-route-link').href = `{{ route('route.index') }}?dest_lat=${encodeURIComponent(z.lat)}&dest_lng=${encodeURIComponent(z.lng)}&dest_name=${encodeURIComponent(z.area_label || 'Dhaka')}`;
                document.getElementById('zi-report-link').href = `{{ route('reports.create') }}?lat=${encodeURIComponent(z.lat)}&lng=${encodeURIComponent(z.lng)}`;
            } catch (e) {
                console.error('Zone inspect error:', e);
            }
        }

        document.getElementById('zi-close').addEventListener('click', () => {
            inspectorCard.classList.add('hidden');
            inspectorLayer.clearLayers();
        });

        map.on('click', e => inspectZone(e.latlng.lat, e.latlng.lng));

        // Neighborhood Quick Jump
        document.querySelectorAll('.hub-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const lat = parseFloat(btn.dataset.lat);
                const lng = parseFloat(btn.dataset.lng);
                document.querySelectorAll('.hub-btn').forEach(b => {
                    b.classList.toggle('border-indigo-500', b === btn);
                    b.classList.toggle('bg-indigo-600', b === btn);
                    b.classList.toggle('text-white', b === btn);
                });
                map.flyTo([lat, lng], 14, { duration: 0.7 });
                inspectZone(lat, lng);
            });
        });

        loadHeatmap();
    </script>
    @endpush
</x-app-layout>
