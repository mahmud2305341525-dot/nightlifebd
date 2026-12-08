<x-app-layout>
    @include('partials.leaflet')
    @push('head')
        <style>
            .nl-cc-scroll::-webkit-scrollbar { width: 5px; height: 5px; }
            .nl-cc-scroll::-webkit-scrollbar-track { background: transparent; }
            .nl-cc-scroll::-webkit-scrollbar-thumb { background: rgba(148, 163, 184, 0.3); border-radius: 9999px; }
            #heatmap-shell .leaflet-container { border-radius: 0 !important; }
        </style>
    @endpush

    <div id="heatmap-shell" class="relative w-full min-h-[calc(100vh-3.5rem)] lg:h-[calc(100vh-3.5rem)] flex flex-col lg:flex-row bg-slate-950 text-slate-100 overflow-hidden">

        {{-- Mobile Command Drawer Toggle --}}
        <button id="mobile-drawer-btn" type="button"
            class="lg:hidden fixed bottom-20 right-4 z-[600] px-4 py-2.5 rounded-full bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold shadow-2xl border border-indigo-400/50 flex items-center gap-2">
            <span>🛡️</span>
            <span id="mobile-drawer-label">{{ __('Command Panel') }}</span>
        </button>

        {{-- Left Docked Glass Sidebar (370px on desktop, slide-up drawer on mobile) --}}
        <aside id="cc-sidebar"
            class="fixed inset-x-0 bottom-0 h-[76vh] lg:static lg:h-full w-full lg:w-[375px] shrink-0 z-[550] bg-slate-900/95 backdrop-blur-xl border-t lg:border-t-0 lg:border-r border-slate-800 flex flex-col transition-transform duration-200 translate-y-full lg:translate-y-0">

            {{-- Brand + Search + Near Me Header --}}
            <div class="p-3.5 border-b border-slate-800/90 space-y-2.5 shrink-0">
                <div class="flex items-center justify-between gap-2">
                    <div class="min-w-0">
                        <h1 class="text-sm font-extrabold tracking-tight text-white flex items-center gap-1.5 truncate">
                            <span>🛡️</span>
                            <span>{{ __('Dhaka Night-Safety Command Center') }}</span>
                        </h1>
                        <p class="text-[11px] text-slate-400 truncate">{{ __('Live spatial intelligence, safe corridors & zone audit') }}</p>
                    </div>
                    <button id="cc-mobile-close" type="button" class="lg:hidden text-slate-400 hover:text-white px-2 py-1 rounded-lg hover:bg-slate-800 text-xs font-bold">✕</button>
                </div>

                {{-- Search + Near Me --}}
                <div class="relative flex gap-1.5">
                    <div class="relative flex-1 min-w-0">
                        <span class="absolute inset-y-0 left-2.5 flex items-center text-slate-400 text-xs pointer-events-none">🔍</span>
                        <input id="cc-search" type="text" autocomplete="off" maxlength="120"
                            placeholder="{{ __('Search Dhaka area, safe haven, or road…') }}"
                            class="w-full pl-8 pr-3 py-2 rounded-xl bg-slate-950/90 border border-slate-700/80 text-xs text-slate-100 placeholder-slate-400 focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <button id="btn-near-me" type="button"
                        class="px-3 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold shrink-0 inline-flex items-center gap-1 shadow-sm transition"
                        title="{{ __('Inspect your current GPS location') }}">
                        <span>📍</span>
                        <span>{{ __('Near Me') }}</span>
                    </button>

                    {{-- Instant Search Dropdown --}}
                    <div id="cc-search-results" class="hidden absolute left-0 right-0 top-full mt-1.5 z-50 rounded-xl bg-slate-900 border border-slate-700 shadow-2xl divide-y divide-slate-800 max-h-56 overflow-y-auto text-xs nl-cc-scroll"></div>
                </div>

                {{-- One-Tap Mode Presets --}}
                <div class="grid grid-cols-3 gap-1.5 text-[11px]">
                    <button type="button" id="preset-solo"
                        class="preset-btn py-1.5 px-2 rounded-xl border border-slate-700/80 bg-slate-800/80 text-slate-200 hover:border-emerald-500 font-semibold transition flex items-center justify-center gap-1 truncate">
                        <span>🌙</span><span>{{ __('Solo Night Mode') }}</span>
                    </button>
                    <button type="button" id="preset-commute"
                        class="preset-btn py-1.5 px-2 rounded-xl border border-slate-700/80 bg-slate-800/80 text-slate-200 hover:border-sky-500 font-semibold transition flex items-center justify-center gap-1 truncate">
                        <span>🚦</span><span>{{ __('Commute & Traffic') }}</span>
                    </button>
                    <button type="button" id="preset-heat"
                        class="preset-btn py-1.5 px-2 rounded-xl border border-indigo-500 bg-indigo-600/90 text-white font-semibold transition flex items-center justify-center gap-1 truncate shadow-sm">
                        <span>🔥</span><span>{{ __('Risk Heatmap') }}</span>
                    </button>
                </div>

                {{-- 3-Tab Switcher --}}
                <div class="grid grid-cols-3 gap-1 bg-slate-950/80 p-1 rounded-xl border border-slate-800 text-[11px] font-bold">
                    <button type="button" class="cc-tab py-1.5 rounded-lg bg-slate-800 text-white shadow-sm transition" data-tab="areas">
                        🏆 {{ __('Dhaka Areas') }}
                    </button>
                    <button type="button" class="cc-tab py-1.5 rounded-lg text-slate-400 hover:text-slate-200 transition" data-tab="audit">
                        🎯 {{ __('Zone Audit') }}
                    </button>
                    <button type="button" class="cc-tab py-1.5 rounded-lg text-slate-400 hover:text-slate-200 transition" data-tab="feed">
                        📡 {{ __('Live Feed') }}
                    </button>
                </div>
            </div>

            {{-- Tab Body Container --}}
            <div class="flex-1 overflow-y-auto p-3.5 space-y-3 nl-cc-scroll">

                {{-- TAB 1: Dhaka Areas Leaderboard --}}
                <div id="panel-areas" class="cc-panel space-y-2.5">
                    <div class="flex items-center justify-between text-[11px] text-slate-400">
                        <span>{{ __('9 Dhaka neighborhoods ranked by live corridor safety') }}</span>
                        <span id="areas-count" class="font-mono text-slate-500">9</span>
                    </div>
                    <div id="leaderboard-list" class="space-y-2">
                        <div class="text-xs text-slate-400 text-center py-6">{{ __('Loading neighborhood safety scores…') }}</div>
                    </div>
                </div>

                {{-- TAB 2: Zone Safety Audit (Inspector) --}}
                <div id="panel-audit" class="cc-panel hidden space-y-3">
                    <div id="audit-empty" class="rounded-2xl border border-dashed border-slate-700 bg-slate-950/50 p-5 text-center space-y-2">
                        <div class="text-2xl">🎯</div>
                        <div class="text-xs font-bold text-slate-200">{{ __('Click anywhere on the map or tap Near Me') }}</div>
                        <p class="text-[11px] text-slate-400">{{ __('Inspect local safety score, dark spots, verified incidents, and nearest police/hospital/MRT lifelines.') }}</p>
                    </div>

                    <div id="audit-content" class="hidden space-y-3">
                        {{-- Score Header + Verdict --}}
                        <div class="rounded-2xl bg-slate-950/80 border border-slate-800 p-3.5 space-y-2.5">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="text-[10px] font-bold uppercase tracking-wider text-indigo-400">{{ __('Zone Safety Audit') }}</div>
                                    <h2 id="zi-area" class="text-base font-extrabold text-white truncate">Dhaka</h2>
                                    <div id="zi-coords" class="text-[11px] font-mono text-slate-400"></div>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <div class="text-right">
                                        <div class="text-xl font-extrabold tabular-nums text-white leading-none"><span id="zi-score">--</span><span class="text-[10px] text-slate-400">/100</span></div>
                                        <span id="zi-risk-pill" class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold border"></span>
                                    </div>
                                    <div id="zi-grade" class="w-10 h-10 rounded-xl flex items-center justify-center text-lg font-black border">A</div>
                                </div>
                            </div>

                            <p id="zi-verdict" class="text-xs text-slate-300 leading-relaxed bg-slate-900/90 rounded-xl p-2.5 border border-slate-800/80"></p>

                            {{-- Adjustable Radar Radius --}}
                            <div class="flex items-center justify-between gap-2 pt-0.5">
                                <span class="text-[11px] text-slate-400 font-semibold">{{ __('Audit Radius') }}</span>
                                <div class="inline-flex bg-slate-900 rounded-lg p-0.5 border border-slate-800 text-[11px] font-bold">
                                    @foreach (['0.5' => '500m', '1.2' => '1.2km', '2.0' => '2km'] as $rVal => $rLabel)
                                        <button type="button" class="radius-btn px-2 py-0.5 rounded-md transition {{ $rVal === '1.2' ? 'bg-indigo-600 text-white' : 'text-slate-400 hover:text-white' }}" data-radius="{{ $rVal }}">{{ $rLabel }}</button>
                                    @endforeach
                                </div>
                            </div>
                        </div>

                        {{-- Mini Counters --}}
                        <div class="grid grid-cols-4 gap-1.5 text-center text-xs">
                            <div class="bg-slate-950/70 border border-slate-800 rounded-xl p-2">
                                <div id="zi-c-reports" class="font-extrabold text-rose-400 tabular-nums">0</div>
                                <div class="text-[10px] text-slate-400">{{ __('Reports') }}</div>
                            </div>
                            <div class="bg-slate-950/70 border border-slate-800 rounded-xl p-2">
                                <div id="zi-c-dark" class="font-extrabold text-amber-400 tabular-nums">0</div>
                                <div class="text-[10px] text-slate-400">{{ __('Dark Spots') }}</div>
                            </div>
                            <div class="bg-slate-950/70 border border-slate-800 rounded-xl p-2">
                                <div id="zi-c-vendors" class="font-extrabold text-orange-400 tabular-nums">0</div>
                                <div class="text-[10px] text-slate-400">{{ __('Stalls') }}</div>
                            </div>
                            <div class="bg-slate-950/70 border border-slate-800 rounded-xl p-2">
                                <div id="zi-c-havens" class="font-extrabold text-emerald-400 tabular-nums">0</div>
                                <div class="text-[10px] text-slate-400">{{ __('Havens') }}</div>
                            </div>
                        </div>

                        {{-- Nearest Lifelines 2x2 Grid --}}
                        <div class="space-y-1.5">
                            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-400">{{ __('Nearest Lifelines') }}</div>
                            <div class="grid grid-cols-2 gap-1.5 text-xs" id="zi-lifelines"></div>
                        </div>

                        {{-- Risk Breakdown Chips & Recent Items --}}
                        <div class="space-y-1.5">
                            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-400">{{ __('Local Risk Breakdown') }}</div>
                            <div id="zi-categories" class="flex flex-wrap gap-1"></div>
                            <div id="zi-recent-items" class="space-y-1.5 pt-1"></div>
                        </div>

                        {{-- Prominent Action Buttons --}}
                        <div class="grid grid-cols-2 gap-2 pt-1">
                            <a id="zi-route-link" href="{{ route('route.index') }}" class="text-center py-2.5 px-3 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold shadow-sm transition">
                                🧭 {{ __('Plan Safe Route Here') }}
                            </a>
                            <a id="zi-report-link" href="{{ route('reports.create') }}" class="text-center py-2.5 px-3 rounded-xl border border-slate-700 bg-slate-800 hover:bg-slate-700 text-slate-100 text-xs font-bold transition">
                                📝 {{ __('Report Issue Here') }}
                            </a>
                        </div>
                    </div>
                </div>

                {{-- TAB 3: Live Feed --}}
                <div id="panel-feed" class="cc-panel hidden space-y-2.5">
                    <div class="flex items-center justify-between gap-2 text-xs">
                        <span class="text-slate-400 text-[11px]">{{ __('Latest hazards, dark spots & news') }}</span>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer text-[11px] text-slate-300 select-none">
                            <input id="feed-viewport-filter" type="checkbox" class="accent-indigo-500 rounded w-3.5 h-3.5">
                            <span>{{ __('Filter to Map View') }}</span>
                        </label>
                    </div>
                    <div id="live-feed-list" class="space-y-2">
                        <div class="text-xs text-slate-400 text-center py-6">{{ __('Loading live safety feed…') }}</div>
                    </div>
                </div>
            </div>
        </aside>

        {{-- Full-Height Map Canvas --}}
        <div class="relative flex-1 h-[calc(100vh-3.5rem)] lg:h-full min-h-[540px]">
            <div id="map" class="w-full h-full z-0"></div>

            {{-- Top Floating Pill Bar (Category Chips + KPI Mini-Badges + Layers Dropdown) --}}
            <div class="absolute top-3 left-14 right-3 xl:right-[260px] z-[450] flex flex-wrap items-center gap-1.5 pointer-events-none">
                <div class="pointer-events-auto inline-flex flex-wrap items-center gap-1 bg-slate-900/90 backdrop-blur-md border border-slate-700/80 rounded-2xl p-1 shadow-xl text-[11px]">
                    @foreach ([
                        'all' => __('All Risks'),
                        'lighting' => __('Dark Spots'),
                        'harassment' => __('Harassment'),
                        'theft' => __('Theft'),
                        'traffic' => __('Traffic/News'),
                    ] as $catKey => $catLabel)
                        <button type="button"
                            class="cat-btn px-2.5 py-1 rounded-xl font-semibold transition {{ $catKey === 'all' ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-300 hover:text-white hover:bg-slate-800' }}"
                            data-category="{{ $catKey }}">
                            {{ $catLabel }}
                        </button>
                    @endforeach
                </div>

                {{-- Mini KPI Badges --}}
                <div class="pointer-events-auto hidden md:inline-flex items-center gap-2 bg-slate-900/90 backdrop-blur-md border border-slate-700/80 rounded-2xl px-3 py-1.5 shadow-xl text-[11px] font-bold">
                    <span class="text-cyan-400" title="{{ __('Hotspots') }}">🔥 <span id="kpi-hotspots">--</span></span>
                    <span class="text-amber-400" title="{{ __('Dark Spots') }}">🌑 <span id="kpi-darkspots">--</span></span>
                    <span class="text-emerald-400" title="{{ __('Safe Havens') }}">🛡️ <span id="kpi-havens">--</span></span>
                    <span class="text-orange-400" title="{{ __('Live Vendors') }}">🛒 <span id="kpi-vendors">--</span></span>
                    <span id="risk-badge" class="ml-1 px-2 py-0.5 rounded-full text-[10px] border bg-slate-800 text-slate-300 border-slate-700">● {{ __('Loading…') }}</span>
                </div>

                {{-- Layer Toggle Dropdown --}}
                <div class="relative pointer-events-auto">
                    <button id="btn-layers-menu" type="button"
                        class="px-3 py-1.5 rounded-2xl bg-slate-900/90 backdrop-blur-md border border-slate-700/80 text-slate-200 hover:text-white text-[11px] font-bold shadow-xl inline-flex items-center gap-1.5">
                        <span>🗂️</span>
                        <span>{{ __('Layers') }}</span>
                        <span class="text-[9px] text-slate-400">▾</span>
                    </button>
                    <div id="layers-popover" class="hidden absolute left-0 mt-1.5 w-52 rounded-2xl bg-slate-900/95 backdrop-blur-xl border border-slate-700/90 shadow-2xl p-3 space-y-2 text-xs text-slate-200 z-50">
                        <label class="flex items-center justify-between gap-2 cursor-pointer select-none">
                            <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full bg-rose-500"></span> {{ __('Heat Cloud') }}</span>
                            <input type="checkbox" id="toggle-incidents" checked class="accent-indigo-500 w-3.5 h-3.5">
                        </label>
                        <label class="flex items-center justify-between gap-2 cursor-pointer select-none">
                            <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span> {{ __('Safe Haven Auras') }}</span>
                            <input type="checkbox" id="toggle-auras" checked class="accent-emerald-500 w-3.5 h-3.5">
                        </label>
                        <label class="flex items-center justify-between gap-2 cursor-pointer select-none">
                            <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full bg-emerald-400"></span> {{ __('Safe Havens') }}</span>
                            <input type="checkbox" id="toggle-havens" checked class="accent-emerald-500 w-3.5 h-3.5">
                        </label>
                        <label class="flex items-center justify-between gap-2 cursor-pointer select-none">
                            <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full bg-amber-400"></span> {{ __('Dark spots') }}</span>
                            <input type="checkbox" id="toggle-darkspots" checked class="accent-amber-500 w-3.5 h-3.5">
                        </label>
                        <label class="flex items-center justify-between gap-2 cursor-pointer select-none">
                            <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full bg-orange-500"></span> {{ __('Live Street Vendors') }}</span>
                            <input type="checkbox" id="toggle-vendors" checked class="accent-orange-500 w-3.5 h-3.5">
                        </label>
                        <label class="flex items-center justify-between gap-2 cursor-pointer select-none">
                            <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full bg-sky-400"></span> {{ __('Live News Advisories') }}</span>
                            <input type="checkbox" id="toggle-news" checked class="accent-sky-500 w-3.5 h-3.5">
                        </label>
                        @if (!empty($trafficEnabled))
                            <div class="pt-1 border-t border-slate-800">
                                <button type="button" id="toggle-traffic" class="w-full py-1.5 px-2.5 rounded-xl border border-slate-700 bg-slate-800 hover:bg-slate-700 font-semibold text-left text-[11px] transition">
                                    🚦 {{ __('Live Traffic') }}: {{ __('Off') }}
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Bottom-Left Compact Visual Legend --}}
            <div class="hidden sm:block absolute bottom-5 left-3 z-[450] bg-slate-900/90 backdrop-blur-md rounded-2xl shadow-xl p-3 text-[11px] space-y-2 border border-slate-700/80 text-slate-200 pointer-events-none">
                <div class="flex items-center gap-2">
                    <span class="w-3 h-3 rounded-full bg-emerald-500/25 border border-emerald-400 border-dashed inline-block"></span>
                    <span class="font-semibold text-emerald-300">{{ __('350m Safe Haven Aura') }}</span>
                </div>
                <div class="space-y-1">
                    <div class="w-40 h-2 rounded-full" style="background: linear-gradient(to right, #06b6d4, #f59e0b, #f97316, #ef4444);"></div>
                    <div class="flex justify-between text-[10px] text-slate-400 font-medium">
                        <span>{{ __('Low') }}</span>
                        <span>{{ __('Moderate') }}</span>
                        <span>{{ __('High Caution') }}</span>
                    </div>
                </div>
            </div>

            {{-- Bottom-Center Floating Time-of-Night Scrubber --}}
            <div class="absolute bottom-4 left-1/2 -translate-x-1/2 z-[450] max-w-[calc(100%-1.5rem)] bg-slate-900/90 backdrop-blur-xl border border-slate-700/80 rounded-2xl shadow-2xl p-1.5 flex items-center gap-1.5 text-[11px]">
                <div class="flex items-center gap-1 overflow-x-auto nl-cc-scroll" role="group" aria-label="{{ __('Time of Night') }}">
                    @foreach ([
                        'all' => __('All Night'),
                        'evening' => __('Evening (6–9 PM)'),
                        'late_night' => __('Late Night (9 PM–12 AM)'),
                        'after_midnight' => __('After Midnight (12–4 AM)'),
                    ] as $tbKey => $tbLabel)
                        <button type="button"
                            class="time-btn px-2.5 py-1 rounded-xl font-semibold whitespace-nowrap transition {{ $tbKey === 'all' ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-300 hover:text-white hover:bg-slate-800' }}"
                            data-bucket="{{ $tbKey }}">
                            {{ $tbLabel }}
                        </button>
                    @endforeach
                </div>
                <button id="btn-play" type="button"
                    class="px-3 py-1 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white font-bold shrink-0 inline-flex items-center gap-1 shadow-sm transition">
                    <span id="play-icon">▶</span>
                    <span id="play-label">{{ __('Play') }}</span>
                </button>
            </div>

            {{-- Loading Pill --}}
            <div id="loading" class="hidden absolute top-16 left-1/2 -translate-x-1/2 z-[460] bg-slate-900/95 border border-slate-700 rounded-full px-4 py-1.5 shadow-xl flex items-center gap-2 text-xs text-slate-200">
                <svg class="w-4 h-4 animate-spin text-indigo-400" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg>
                <span>{{ __('Updating heatmap…') }}</span>
            </div>
        </div>
    </div>

    @push('scripts')
    <script src="/js/leaflet-heat.js"></script>
    <script>
        const map = NL.map('map', NL.DHAKA, 12);

        let heatAll = null;
        let lastHeatData = null;
        let newsAdvisories = [];
        let liveVendors = [];
        let safeHavens = [];
        let areaLeaderboard = [];
        let feedItems = [];
        let activeInspectCoords = null;
        let activeRadiusKm = 1.2;

        let auraLayer = L.layerGroup().addTo(map);
        let havenLayer = L.layerGroup().addTo(map);
        let darkMarkerLayer = L.layerGroup().addTo(map);
        let newsLayer = L.layerGroup().addTo(map);
        let vendorLayer = L.layerGroup().addTo(map);
        let inspectorLayer = L.layerGroup().addTo(map);
        let markerLookup = {};
        let trafficLayer = null, trafficOn = false;

        let activeTimeBucket = 'all';
        let activeCategory = 'all';
        let showHeat = true, showAuras = true, showHavens = true, showDarkSpots = true, showNews = true, showVendors = true;
        let playing = false, playTimer = null, playIdx = 0;
        const playSequence = ['evening', 'late_night', 'after_midnight'];

        const loading = document.getElementById('loading');
        const riskBadge = document.getElementById('risk-badge');
        const sidebar = document.getElementById('cc-sidebar');
        let drawerOpen = false;

        function setMobileDrawer(open) {
            drawerOpen = open;
            if (!sidebar) return;
            sidebar.classList.toggle('translate-y-full', !open);
            sidebar.classList.toggle('translate-y-0', open);
            if (typeof map._nlSyncSize === 'function') map._nlSyncSize();
        }
        document.getElementById('mobile-drawer-btn')?.addEventListener('click', () => setMobileDrawer(!drawerOpen));
        document.getElementById('cc-mobile-close')?.addEventListener('click', () => setMobileDrawer(false));

        // Tab Switching
        function switchTab(tabKey) {
            document.querySelectorAll('.cc-tab').forEach(btn => {
                const on = btn.dataset.tab === tabKey;
                btn.className = 'cc-tab py-1.5 rounded-lg transition ' + (on ? 'bg-slate-800 text-white shadow-sm' : 'text-slate-400 hover:text-slate-200');
            });
            document.querySelectorAll('.cc-panel').forEach(p => {
                p.classList.toggle('hidden', p.id !== 'panel-' + tabKey);
            });
            if (window.innerWidth < 1024 && tabKey === 'audit') {
                setMobileDrawer(true);
            }
        }
        document.querySelectorAll('.cc-tab').forEach(btn => {
            btn.addEventListener('click', () => switchTab(btn.dataset.tab));
        });

        // Layers Dropdown Toggle
        const layersBtn = document.getElementById('btn-layers-menu');
        const layersPopover = document.getElementById('layers-popover');
        layersBtn?.addEventListener('click', e => {
            e.stopPropagation();
            layersPopover.classList.toggle('hidden');
        });
        document.addEventListener('click', e => {
            if (layersPopover && !layersPopover.contains(e.target) && !layersBtn.contains(e.target)) {
                layersPopover.classList.add('hidden');
            }
        });

        // Heat styling & zoom-adaptive radius/blur
        function heatStyleForZoom(z) {
            if (z <= 11) return { radius: 22, blur: 18 };
            if (z === 12) return { radius: 28, blur: 22 };
            if (z === 13) return { radius: 34, blur: 25 };
            if (z === 14) return { radius: 40, blur: 28 };
            return { radius: 46, blur: 32 };
        }
        map.on('zoomend', () => {
            if (heatAll && typeof heatAll.setOptions === 'function') {
                heatAll.setOptions(heatStyleForZoom(map.getZoom()));
                heatAll.redraw();
            }
        });

        function renderSafeHavensAndAuras() {
            auraLayer.clearLayers();
            havenLayer.clearLayers();
            if (showAuras && safeHavens.length) {
                safeHavens.forEach(h => {
                    L.circle([h.lat, h.lng], {
                        radius: 350,
                        color: '#10b981',
                        weight: 1,
                        dashArray: '4 4',
                        fillColor: '#10b981',
                        fillOpacity: 0.10,
                        interactive: false,
                    }).addTo(auraLayer);
                });
            }
            if (showHavens && safeHavens.length) {
                const metaMap = {
                    police: { emoji: '🛡️', cls: '' },
                    hospital: { emoji: '✚', cls: 'is-hospital' },
                    pharmacy: { emoji: '💊', cls: 'is-pharmacy' },
                    transit_hub: { emoji: '🚇', cls: 'is-transit' },
                };
                safeHavens.forEach(h => {
                    const meta = metaMap[h.type] || { emoji: '🛡️', cls: '' };
                    const havenPopup = document.createElement('div');
                    havenPopup.className = 'text-xs space-y-0.5';
                    const havenTitle = document.createElement('div');
                    havenTitle.className = 'font-bold text-white';
                    havenTitle.textContent = `${meta.emoji} ${String(h.name || '')}`;
                    const havenSub = document.createElement('div');
                    havenSub.className = 'text-emerald-300';
                    havenSub.textContent = String(h.address || h.type || '');
                    havenPopup.appendChild(havenTitle);
                    havenPopup.appendChild(havenSub);

                    const mkr = L.marker([h.lat, h.lng], {
                        icon: L.divIcon({
                            className: '',
                            html: `<div class="nl-haven-pin ${meta.cls}" title="${NL.esc(h.name)}">${meta.emoji}</div>`,
                            iconSize: [24, 24],
                            iconAnchor: [12, 12],
                            popupAnchor: [0, -12],
                        }),
                    }).bindPopup(havenPopup).addTo(havenLayer);
                    markerLookup[`haven-${h.id}`] = mkr;
                });
            }
        }

        function renderLiveVendors() {
            vendorLayer.clearLayers();
            if (!showVendors || !liveVendors.length) return;
            liveVendors.forEach(v => {
                const routeUrl = `{{ route('route.index') }}?dest_lat=${encodeURIComponent(v.lat)}&dest_lng=${encodeURIComponent(v.lng)}&dest_name=${encodeURIComponent(v.stall_name)}`;
                const safeVendorUrl = NL.safeUrl(v.url, true);

                const popup = document.createElement('div');
                popup.style.minWidth = '200px';
                popup.style.fontSize = '12px';

                const titleEl = document.createElement('div');
                titleEl.style.fontWeight = '700';
                titleEl.style.color = '#fbbf24';
                titleEl.style.marginBottom = '2px';
                titleEl.textContent = '🛒 ' + String(v.stall_name || '');
                popup.appendChild(titleEl);

                const typeEl = document.createElement('div');
                typeEl.style.color = '#cbd5e1';
                typeEl.style.marginBottom = '4px';
                typeEl.textContent = String(v.type_label || '') + (v.area_label ? ' · ' + String(v.area_label) : '');
                popup.appendChild(typeEl);

                const metaEl = document.createElement('div');
                metaEl.style.fontSize = '11px';
                metaEl.style.color = '#94a3b8';
                metaEl.style.marginBottom = '6px';
                metaEl.textContent = (v.live_until_human ? @json(__('Open until')) + ' ' + String(v.live_until_human) : '')
                    + (v.crowd_level ? ' · ' + String(v.crowd_level) : '');
                popup.appendChild(metaEl);

                const actionsEl = document.createElement('div');
                actionsEl.style.display = 'flex';
                actionsEl.style.gap = '10px';
                if (safeVendorUrl) {
                    const menuLink = document.createElement('a');
                    menuLink.href = safeVendorUrl;
                    menuLink.style.color = '#fbbf24';
                    menuLink.style.fontWeight = '700';
                    menuLink.style.textDecoration = 'underline';
                    menuLink.textContent = @json(__('Menu & Deals'));
                    actionsEl.appendChild(menuLink);
                }
                const safeRouteLink = document.createElement('a');
                safeRouteLink.href = routeUrl;
                safeRouteLink.style.color = '#818cf8';
                safeRouteLink.style.fontWeight = '700';
                safeRouteLink.style.textDecoration = 'underline';
                safeRouteLink.textContent = @json(__('Safe Route'));
                actionsEl.appendChild(safeRouteLink);
                popup.appendChild(actionsEl);

                const mkr = L.circleMarker([v.lat, v.lng], {
                    radius: 8, color: '#d97706', fillColor: '#f59e0b', fillOpacity: 0.92, weight: 2,
                }).bindPopup(popup).addTo(vendorLayer);
                markerLookup[`vendor-${v.id}`] = mkr;
            });
        }

        function renderNewsAdvisories() {
            newsLayer.clearLayers();
            if (!showNews || !newsAdvisories.length) return;
            newsAdvisories.forEach(item => {
                const safeHref = NL.safeUrl(item.source_url, false);

                const popup = document.createElement('div');
                popup.style.minWidth = '210px';
                popup.style.fontSize = '12px';

                const catEl = document.createElement('div');
                catEl.style.fontWeight = '700';
                catEl.style.color = '#38bdf8';
                catEl.style.marginBottom = '2px';
                catEl.textContent = '📰 ' + String(item.category_label || 'Advisory') + (item.area_name ? ' · ' + String(item.area_name) : '');
                popup.appendChild(catEl);

                const titleEl = document.createElement('div');
                titleEl.style.fontWeight = '600';
                titleEl.style.marginBottom = '4px';
                titleEl.style.color = '#f1f5f9';
                titleEl.textContent = String(item.title || '');
                popup.appendChild(titleEl);

                if (item.summary) {
                    const sumEl = document.createElement('div');
                    sumEl.style.color = '#cbd5e1';
                    sumEl.style.marginBottom = '4px';
                    sumEl.textContent = String(item.summary);
                    popup.appendChild(sumEl);
                }

                const footEl = document.createElement('div');
                footEl.style.fontSize = '11px';
                footEl.style.color = '#94a3b8';
                footEl.style.display = 'flex';
                footEl.style.justifyContent = 'space-between';
                footEl.style.gap = '8px';

                const srcSpan = document.createElement('span');
                srcSpan.textContent = String(item.source_name || '') + (item.published_human ? ' · ' + String(item.published_human) : '');
                footEl.appendChild(srcSpan);

                if (safeHref) {
                    const srcLink = document.createElement('a');
                    srcLink.href = safeHref;
                    srcLink.target = '_blank';
                    srcLink.rel = 'noopener noreferrer';
                    srcLink.style.color = '#818cf8';
                    srcLink.style.fontWeight = '600';
                    srcLink.style.textDecoration = 'underline';
                    srcLink.textContent = @json(__('Source')) + ' ↗';
                    footEl.appendChild(srcLink);
                }
                popup.appendChild(footEl);

                const mkr = L.circleMarker([item.lat, item.lng], {
                    radius: 8, color: '#0284c7', fillColor: '#38bdf8', fillOpacity: 0.9, weight: 2,
                }).bindPopup(popup).addTo(newsLayer);
                markerLookup[`news-${item.id}`] = mkr;
            });
        }

        function renderDarkSpotMarkers(spots) {
            darkMarkerLayer.clearLayers();
            if (!showDarkSpots || !spots.length) return;
            spots.forEach((d, i) => {
                const darkPopup = document.createElement('div');
                darkPopup.className = 'text-xs font-semibold text-amber-300';
                darkPopup.textContent = '🌑 ' + String(@json(__('Dark spot')));
                const mkr = L.circleMarker([d.lat, d.lng], {
                    radius: 5, color: '#b45309', fillColor: '#fbbf24', fillOpacity: 0.85, weight: 1.5,
                }).bindPopup(darkPopup).addTo(darkMarkerLayer);
                markerLookup[`dark-${i}`] = mkr;
            });
        }

        function drawHeatFromData(data) {
            const pts = [];
            const dark = data.dark_spots || [];

            if (showHeat) {
                if (showDarkSpots) {
                    (data.points || []).forEach(p => pts.push(p));
                } else {
                    const limit = Math.max(0, (data.points || []).length - dark.length);
                    (data.points || []).slice(0, limit).forEach(p => pts.push(p));
                }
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

            const avg = pts.length ? pts.reduce((s, p) => s + (p[2] || 0), 0) / pts.length : 0;
            const rs = !pts.length
                ? { label: @json(__('Protected View')), cls: 'bg-emerald-950/80 text-emerald-300 border-emerald-700' }
                : avg < 0.28
                    ? { label: '🟢 ' + @json(__('Low Risk')), cls: 'bg-emerald-950/80 text-emerald-300 border-emerald-700' }
                    : avg < 0.56
                        ? { label: '🟡 ' + @json(__('Moderate Risk')), cls: 'bg-amber-950/80 text-amber-300 border-amber-700' }
                        : { label: '🔴 ' + @json(__('High Risk')), cls: 'bg-rose-950/80 text-rose-300 border-rose-700' };

            riskBadge.textContent = rs.label;
            riskBadge.className = `ml-1 px-2 py-0.5 rounded-full text-[10px] border ${rs.cls}`;
        }

        function renderLeaderboard() {
            const box = document.getElementById('leaderboard-list');
            if (!box) return;
            document.getElementById('areas-count').textContent = String(areaLeaderboard.length);
            if (!areaLeaderboard.length) {
                box.innerHTML = `<div class="text-xs text-slate-400 text-center py-4">${NL.esc(@json(__('No neighborhood data available.')))}</div>`;
                return;
            }
            const gradeCls = g => ({
                A: 'bg-emerald-950 text-emerald-300 border-emerald-700',
                B: 'bg-cyan-950 text-cyan-300 border-cyan-700',
                C: 'bg-amber-950 text-amber-300 border-amber-700',
            }[g] || 'bg-rose-950 text-rose-300 border-rose-700');
            const barCls = s => s >= 75 ? 'bg-emerald-500' : s >= 55 ? 'bg-amber-400' : 'bg-rose-500';

            box.innerHTML = areaLeaderboard.map((a, idx) => `
                <button type="button" data-area-idx="${idx}"
                    class="area-card w-full text-left rounded-2xl bg-slate-950/80 hover:bg-slate-800/80 border border-slate-800 hover:border-indigo-500/70 p-3 space-y-2 transition">
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-xs font-bold text-white truncate">${idx + 1}. ${NL.esc(a.name)}</div>
                            <div class="text-[10px] text-slate-400 mt-0.5">
                                ⚠️ ${Number(a.reports_count)} · 🌑 ${Number(a.dark_spots_count)} · 🛒 ${Number(a.live_vendors_count)} · 🛡️ ${Number(a.havens_count)}
                            </div>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <span class="text-xs font-extrabold tabular-nums text-slate-200">${Number(a.safety_score)}/100</span>
                            <span class="w-7 h-7 rounded-lg border flex items-center justify-center text-xs font-black ${gradeCls(a.grade)}">${NL.esc(a.grade)}</span>
                        </div>
                    </div>
                    <div class="w-full h-1.5 rounded-full bg-slate-800 overflow-hidden">
                        <div class="h-full rounded-full ${barCls(a.safety_score)}" style="width:${Math.max(6, Math.min(100, Number(a.safety_score)))}%"></div>
                    </div>
                </button>
            `).join('');

            box.querySelectorAll('.area-card').forEach(btn => {
                btn.addEventListener('click', () => {
                    const a = areaLeaderboard[parseInt(btn.dataset.areaIdx, 10)];
                    if (!a) return;
                    map.flyTo([a.lat, a.lng], 14, { duration: 0.7 });
                    inspectZone(a.lat, a.lng);
                });
            });
        }

        function renderLiveFeed() {
            const box = document.getElementById('live-feed-list');
            if (!box) return;
            const filterViewport = document.getElementById('feed-viewport-filter')?.checked;
            const bounds = filterViewport ? map.getBounds() : null;
            const visible = feedItems.filter(it => !bounds || bounds.contains([it.lat, it.lng]));

            if (!visible.length) {
                box.innerHTML = `<div class="text-xs text-slate-400 text-center py-6">${NL.esc(@json(__('No feed alerts match the current filter.')))}</div>`;
                return;
            }
            const kindBadge = k => ({
                news: { icon: '📰', cls: 'text-sky-300 bg-sky-950/70 border-sky-800' },
                dark_spot: { icon: '🌑', cls: 'text-amber-300 bg-amber-950/70 border-amber-800' },
            }[k] || { icon: '⚠️', cls: 'text-rose-300 bg-rose-950/70 border-rose-800' });

            box.innerHTML = visible.map((it, idx) => {
                const kb = kindBadge(it.kind);
                return `<button type="button" data-feed-idx="${idx}"
                    class="feed-card w-full text-left rounded-2xl bg-slate-950/80 hover:bg-slate-800/80 border border-slate-800 hover:border-indigo-500/70 p-3 space-y-1.5 transition">
                    <div class="flex items-center justify-between gap-2 text-[10px]">
                        <span class="px-2 py-0.5 rounded-full border font-bold ${kb.cls}">${kb.icon} ${NL.esc(it.category_label || it.category)}</span>
                        <span class="text-slate-400">${NL.esc(it.area)} · ${NL.esc(it.time_ago)}</span>
                    </div>
                    <div class="text-xs font-semibold text-slate-100 leading-snug">${NL.esc(it.title)}</div>
                </button>`;
            }).join('');

            box.querySelectorAll('.feed-card').forEach(btn => {
                btn.addEventListener('click', () => {
                    const it = visible[parseInt(btn.dataset.feedIdx, 10)];
                    if (!it) return;
                    map.flyTo([it.lat, it.lng], 15, { duration: 0.65 });
                    const existing = markerLookup[it.id];
                    if (existing && typeof existing.openPopup === 'function') {
                        existing.openPopup();
                    } else {
                        const feedPopup = document.createElement('div');
                        feedPopup.className = 'text-xs font-semibold text-slate-100';
                        feedPopup.textContent = String(it.title || '');
                        L.popup().setLatLng([it.lat, it.lng]).setContent(feedPopup).openOn(map);
                    }
                    if (window.innerWidth < 1024) setMobileDrawer(false);
                });
            });
        }

        document.getElementById('feed-viewport-filter')?.addEventListener('change', renderLiveFeed);
        map.on('moveend', () => {
            if (document.getElementById('feed-viewport-filter')?.checked) renderLiveFeed();
        });

        async function loadHeatmap() {
            loading.classList.remove('hidden');
            try {
                const params = new URLSearchParams({ time_bucket: activeTimeBucket, category: activeCategory });
                const res = await fetch(`{{ route('api.heat', absolute: false) }}?${params.toString()}`);
                const data = await res.json();
                lastHeatData = data;
                markerLookup = {};
                newsAdvisories = data.news_advisories || [];
                liveVendors = data.live_vendors || [];
                safeHavens = data.safe_havens || [];
                areaLeaderboard = data.area_leaderboard || [];
                feedItems = data.feed || [];

                if (data.summary) {
                    document.getElementById('kpi-hotspots').textContent = String(data.summary.hotspot_count ?? 0);
                    document.getElementById('kpi-darkspots').textContent = String(data.summary.dark_spot_count ?? 0);
                    document.getElementById('kpi-havens').textContent = String(data.summary.safe_haven_count ?? 0);
                    document.getElementById('kpi-vendors').textContent = String(data.summary.live_vendor_count ?? 0);
                }

                drawHeatFromData(data);
                renderSafeHavensAndAuras();
                renderDarkSpotMarkers(data.dark_spots || []);
                renderNewsAdvisories();
                renderLiveVendors();
                renderLeaderboard();
                renderLiveFeed();
            } catch (err) {
                console.error('Heatmap load error:', err);
                riskBadge.textContent = '❌ ' + @json(__('Error loading data'));
            } finally {
                loading.classList.add('hidden');
            }
        }

        // Zone Inspector
        const riskLabels = {
            safe: { text: @json(__('Safe')), cls: 'bg-emerald-950 text-emerald-300 border-emerald-700', gradeCls: 'bg-emerald-950/90 text-emerald-300 border-emerald-600' },
            moderate: { text: @json(__('Moderate')), cls: 'bg-amber-950 text-amber-300 border-amber-700', gradeCls: 'bg-cyan-950/90 text-cyan-300 border-cyan-600' },
            caution: { text: @json(__('Caution')), cls: 'bg-orange-950 text-orange-300 border-orange-700', gradeCls: 'bg-amber-950/90 text-amber-300 border-amber-600' },
            high_risk: { text: @json(__('High Risk')), cls: 'bg-rose-950 text-rose-300 border-rose-700', gradeCls: 'bg-rose-950/90 text-rose-300 border-rose-600' },
        };

        async function inspectZone(lat, lng, radiusKm) {
            activeInspectCoords = [lat, lng];
            if (radiusKm != null) activeRadiusKm = Number(radiusKm);

            inspectorLayer.clearLayers();
            L.circle([lat, lng], {
                radius: activeRadiusKm * 1000,
                color: '#22d3ee',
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

            switchTab('audit');
            document.getElementById('audit-empty').classList.add('hidden');
            document.getElementById('audit-content').classList.remove('hidden');
            document.getElementById('zi-area').textContent = @json(__('Inspecting zone…'));
            document.getElementById('zi-coords').textContent = `${lat.toFixed(4)}, ${lng.toFixed(4)} · ${activeRadiusKm} km`;

            try {
                const res = await fetch(`{{ route('api.heat.inspect', absolute: false) }}?lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}&radius_km=${encodeURIComponent(activeRadiusKm)}`);
                if (!res.ok) {
                    document.getElementById('zi-area').textContent = @json(__('Outside Dhaka inspection bounds'));
                    return;
                }
                const z = await res.json();
                document.getElementById('zi-area').textContent = z.area_label || 'Dhaka';
                document.getElementById('zi-coords').textContent = `${Number(z.lat).toFixed(4)}, ${Number(z.lng).toFixed(4)} · ${z.radius_km} km`;
                document.getElementById('zi-score').textContent = String(z.safety_score);
                document.getElementById('zi-verdict').textContent = z.verdict || '';

                const rl = riskLabels[z.risk_level] || riskLabels.moderate;
                const pill = document.getElementById('zi-risk-pill');
                pill.textContent = rl.text;
                pill.className = `inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold border ${rl.cls}`;

                const gradeEl = document.getElementById('zi-grade');
                gradeEl.textContent = z.grade || 'B';
                gradeEl.className = `w-10 h-10 rounded-xl flex items-center justify-center text-lg font-black border ${rl.gradeCls}`;

                document.getElementById('zi-c-reports').textContent = String(z.counts?.reports ?? 0);
                document.getElementById('zi-c-dark').textContent = String(z.counts?.dark_spots ?? 0);
                document.getElementById('zi-c-vendors').textContent = String(z.counts?.live_vendors ?? 0);
                document.getElementById('zi-c-havens').textContent = String(z.counts?.safe_havens ?? 0);

                // Nearest Lifelines 2x2 grid
                const fmtDist = m => m >= 1000 ? `${(m / 1000).toFixed(1)} km` : `${Math.round(m)} m`;
                const lifelineDefs = [
                    ['police', '🛡️', @json(__('Police Station'))],
                    ['hospital', '✚', @json(__('24/7 Hospital'))],
                    ['transit', '🚇', @json(__('MRT / Transit'))],
                    ['live_vendor', '🛒', @json(__('Live Street Stall'))],
                ];
                const lifelinesBox = document.getElementById('zi-lifelines');
                lifelinesBox.innerHTML = lifelineDefs.map(([key, icon, label]) => {
                    const item = z.nearest ? z.nearest[key] : null;
                    if (!item) {
                        return `<div class="rounded-xl bg-slate-950/50 border border-slate-800/80 p-2 opacity-60">
                            <div class="text-[10px] text-slate-400 font-semibold">${icon} ${NL.esc(label)}</div>
                            <div class="text-[11px] text-slate-500 mt-0.5">${NL.esc(@json(__('None nearby')))}</div>
                        </div>`;
                    }
                    return `<button type="button" data-l-lat="${item.lat}" data-l-lng="${item.lng}" data-l-name="${NL.esc(item.name)}"
                        class="lifeline-btn text-left rounded-xl bg-slate-950/90 hover:bg-slate-800 border border-slate-800 hover:border-emerald-500/60 p-2 transition">
                        <div class="flex items-center justify-between gap-1 text-[10px] text-emerald-400 font-bold">
                            <span>${icon} ${NL.esc(label)}</span>
                            <span class="font-mono">${fmtDist(item.distance_m)}</span>
                        </div>
                        <div class="text-[11px] font-semibold text-slate-100 truncate mt-0.5">${NL.esc(item.name)}</div>
                    </button>`;
                }).join('');

                lifelinesBox.querySelectorAll('.lifeline-btn').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const la = parseFloat(btn.dataset.lLat), ln = parseFloat(btn.dataset.lLng);
                        map.flyTo([la, ln], 16, { duration: 0.6 });
                        const lifelinePopup = document.createElement('div');
                        lifelinePopup.className = 'text-xs font-bold text-white';
                        lifelinePopup.textContent = String(btn.dataset.lName || '');
                        L.popup().setLatLng([la, ln]).setContent(lifelinePopup).openOn(map);
                    });
                });

                const breakdown = z.category_breakdown || [];
                document.getElementById('zi-categories').innerHTML = breakdown.length
                    ? breakdown.map(c => `<span class="px-2 py-0.5 rounded-full bg-slate-800 border border-slate-700 text-slate-300 text-[10px] font-semibold">${NL.esc(c.label)} (${Number(c.count)})</span>`).join('')
                    : `<span class="text-[11px] text-slate-400">${NL.esc(@json(__('No verified incidents in this radius.')))}</span>`;

                const recent = z.recent_items || [];
                document.getElementById('zi-recent-items').innerHTML = recent.map(r => `
                    <div class="rounded-xl bg-slate-950/70 border border-slate-800 px-2.5 py-2 text-[11px] flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <span class="font-bold text-indigo-300">${NL.esc(r.category_label)}</span>
                            <div class="text-slate-300 truncate">${NL.esc(r.title)}</div>
                        </div>
                        <span class="text-[10px] text-slate-400 font-mono shrink-0">${fmtDist(r.distance_m)}</span>
                    </div>
                `).join('');

                document.getElementById('zi-route-link').href = `{{ route('route.index') }}?dest_lat=${encodeURIComponent(z.lat)}&dest_lng=${encodeURIComponent(z.lng)}&dest_name=${encodeURIComponent(z.area_label || 'Dhaka')}`;
                document.getElementById('zi-report-link').href = `{{ route('reports.create') }}?lat=${encodeURIComponent(z.lat)}&lng=${encodeURIComponent(z.lng)}`;
            } catch (e) {
                console.error('Zone inspect error:', e);
            }
        }

        // Radius selector buttons
        document.querySelectorAll('.radius-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                activeRadiusKm = parseFloat(btn.dataset.radius);
                document.querySelectorAll('.radius-btn').forEach(b => {
                    const on = parseFloat(b.dataset.radius) === activeRadiusKm;
                    b.className = 'radius-btn px-2 py-0.5 rounded-md transition ' + (on ? 'bg-indigo-600 text-white' : 'text-slate-400 hover:text-white');
                });
                if (activeInspectCoords) inspectZone(activeInspectCoords[0], activeInspectCoords[1], activeRadiusKm);
            });
        });

        map.on('click', e => inspectZone(e.latlng.lat, e.latlng.lng));

        // Near Me GPS button
        document.getElementById('btn-near-me')?.addEventListener('click', async () => {
            try {
                const pos = await NL.locate();
                map.flyTo([pos.lat, pos.lng], 15, { duration: 0.7 });
                inspectZone(pos.lat, pos.lng);
            } catch (err) {
                alert(@json(__('Could not read your location. Click the map instead.')));
            }
        });

        // Search box (instant local match across areas + havens + vendors + geocoder fallback)
        const searchInput = document.getElementById('cc-search');
        const searchBox = document.getElementById('cc-search-results');

        function showSearchMatches(q) {
            const term = q.trim().toLowerCase();
            if (!term) {
                searchBox.classList.add('hidden');
                searchBox.innerHTML = '';
                return;
            }
            const candidates = [
                ...areaLeaderboard.map(a => ({ name: a.name, sub: `${@json(__('Area'))} · ${a.safety_score}/100`, lat: a.lat, lng: a.lng })),
                ...safeHavens.map(h => ({ name: h.name, sub: h.type.replace('_', ' '), lat: h.lat, lng: h.lng })),
                ...liveVendors.map(v => ({ name: v.stall_name, sub: v.area_label || @json(__('Live Vendor')), lat: v.lat, lng: v.lng })),
            ].filter(c => c.name.toLowerCase().includes(term)).slice(0, 7);

            if (!candidates.length) {
                searchBox.innerHTML = `<button type="button" id="cc-geocode-trigger" class="w-full text-left px-3 py-2 text-indigo-300 hover:bg-slate-800 font-semibold">🔍 ${NL.esc(@json(__('Search Dhaka map for')))} "${NL.esc(q)}"</button>`;
                searchBox.classList.remove('hidden');
                document.getElementById('cc-geocode-trigger')?.addEventListener('click', () => runGeocodeSearch(q));
                return;
            }

            searchBox.innerHTML = candidates.map((c, i) => `
                <button type="button" data-sr-idx="${i}" class="sr-item w-full text-left px-3 py-2 hover:bg-slate-800 flex items-center justify-between gap-2">
                    <span class="font-semibold text-slate-100 truncate">${NL.esc(c.name)}</span>
                    <span class="text-[10px] text-slate-400 shrink-0">${NL.esc(c.sub)}</span>
                </button>
            `).join('');
            searchBox.classList.remove('hidden');

            searchBox.querySelectorAll('.sr-item').forEach(btn => {
                btn.addEventListener('click', () => {
                    const c = candidates[parseInt(btn.dataset.srIdx, 10)];
                    searchBox.classList.add('hidden');
                    searchInput.value = c.name;
                    map.flyTo([c.lat, c.lng], 15, { duration: 0.7 });
                    inspectZone(c.lat, c.lng);
                });
            });
        }

        async function runGeocodeSearch(q) {
            try {
                const res = await NL.post(@json(route('route.geocode')), { q });
                if (res.ok && res.data && Array.isArray(res.data.results) && res.data.results.length) {
                    const r = res.data.results[0];
                    searchBox.classList.add('hidden');
                    map.flyTo([r.lat, r.lng], 15, { duration: 0.7 });
                    inspectZone(r.lat, r.lng);
                }
            } catch (e) { /* ignore if guest/vendor restricted */ }
        }

        searchInput?.addEventListener('input', () => showSearchMatches(searchInput.value));
        searchInput?.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const firstBtn = searchBox.querySelector('.sr-item');
                if (firstBtn) firstBtn.click();
                else if (searchInput.value.trim().length >= 2) runGeocodeSearch(searchInput.value.trim());
            }
        });

        // One-Tap Mode Presets
        function setLayerState(opts) {
            showHeat = !!opts.heat;
            showAuras = !!opts.auras;
            showHavens = !!opts.havens;
            showDarkSpots = !!opts.dark;
            showVendors = !!opts.vendors;
            showNews = !!opts.news;

            const syncChk = (id, val) => { const el = document.getElementById(id); if (el) el.checked = val; };
            syncChk('toggle-incidents', showHeat);
            syncChk('toggle-auras', showAuras);
            syncChk('toggle-havens', showHavens);
            syncChk('toggle-darkspots', showDarkSpots);
            syncChk('toggle-vendors', showVendors);
            syncChk('toggle-news', showNews);

            if (opts.traffic !== undefined && document.getElementById('toggle-traffic')) {
                if (opts.traffic !== trafficOn) document.getElementById('toggle-traffic').click();
            }

            if (lastHeatData) {
                drawHeatFromData(lastHeatData);
                renderSafeHavensAndAuras();
                renderDarkSpotMarkers(lastHeatData.dark_spots || []);
                renderLiveVendors();
                renderNewsAdvisories();
            }
        }

        function highlightPreset(activeId) {
            document.querySelectorAll('.preset-btn').forEach(btn => {
                const on = btn.id === activeId;
                btn.className = 'preset-btn py-1.5 px-2 rounded-xl border font-semibold transition flex items-center justify-center gap-1 truncate ' + (
                    on ? 'border-indigo-500 bg-indigo-600/90 text-white shadow-sm' : 'border-slate-700/80 bg-slate-800/80 text-slate-200 hover:border-indigo-400'
                );
            });
        }

        document.getElementById('preset-solo')?.addEventListener('click', () => {
            highlightPreset('preset-solo');
            setLayerState({ heat: false, auras: true, havens: true, dark: true, vendors: true, news: true, traffic: false });
        });
        document.getElementById('preset-commute')?.addEventListener('click', () => {
            highlightPreset('preset-commute');
            setLayerState({ heat: false, auras: false, havens: true, dark: false, vendors: false, news: true, traffic: true });
        });
        document.getElementById('preset-heat')?.addEventListener('click', () => {
            highlightPreset('preset-heat');
            setLayerState({ heat: true, auras: true, havens: true, dark: true, vendors: true, news: true, traffic: false });
        });

        // Individual layer checkboxes
        document.getElementById('toggle-incidents')?.addEventListener('change', e => { showHeat = e.target.checked; if (lastHeatData) drawHeatFromData(lastHeatData); });
        document.getElementById('toggle-auras')?.addEventListener('change', e => { showAuras = e.target.checked; renderSafeHavensAndAuras(); });
        document.getElementById('toggle-havens')?.addEventListener('change', e => { showHavens = e.target.checked; renderSafeHavensAndAuras(); });
        document.getElementById('toggle-darkspots')?.addEventListener('change', e => {
            showDarkSpots = e.target.checked;
            if (lastHeatData) { drawHeatFromData(lastHeatData); renderDarkSpotMarkers(lastHeatData.dark_spots || []); }
        });
        document.getElementById('toggle-vendors')?.addEventListener('change', e => { showVendors = e.target.checked; renderLiveVendors(); });
        document.getElementById('toggle-news')?.addEventListener('change', e => { showNews = e.target.checked; renderNewsAdvisories(); });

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

        // Category pills
        document.querySelectorAll('.cat-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                activeCategory = btn.dataset.category;
                document.querySelectorAll('.cat-btn').forEach(b => {
                    const on = b.dataset.category === activeCategory;
                    b.className = 'cat-btn px-2.5 py-1 rounded-xl font-semibold transition ' + (on ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-300 hover:text-white hover:bg-slate-800');
                });
                loadHeatmap();
            });
        });

        // Time-of-Night buttons + Play Night
        function setTimeBucket(bucket) {
            activeTimeBucket = bucket;
            document.querySelectorAll('.time-btn').forEach(btn => {
                const on = btn.dataset.bucket === bucket;
                btn.className = 'time-btn px-2.5 py-1 rounded-xl font-semibold whitespace-nowrap transition ' + (on ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-300 hover:text-white hover:bg-slate-800');
            });
            loadHeatmap();
        }
        document.querySelectorAll('.time-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                if (playing) stopPlay();
                setTimeBucket(btn.dataset.bucket);
            });
        });

        const btnPlay = document.getElementById('btn-play');
        const playIcon = document.getElementById('play-icon');
        const playLabel = document.getElementById('play-label');
        function stopPlay() {
            playing = false;
            clearInterval(playTimer);
            playIcon.textContent = '▶';
            playLabel.textContent = @json(__('Play'));
            btnPlay.classList.remove('bg-rose-600', 'hover:bg-rose-500');
            btnPlay.classList.add('bg-indigo-600', 'hover:bg-indigo-500');
        }
        btnPlay?.addEventListener('click', () => {
            if (playing) { stopPlay(); return; }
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

        loadHeatmap();
    </script>
    @endpush
</x-app-layout>
