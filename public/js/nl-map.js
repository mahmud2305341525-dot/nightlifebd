/* NightLifeBD map helpers (OpenFreeMap WebGL vector Fiord Night / Liberty Street + Esri Satellite Hybrid & raster fallback) */
window.NL = window.NL || {};
NL.DHAKA = [23.7806, 90.4075];
NL.colors = { safe: '#16a34a', moderate: '#d97706', caution: '#dc2626', unrated: '#64748b' };

NL.hasTomTomTiles = function () {
    const meta = document.querySelector('meta[name="nl-map-tiles"]');
    return meta ? meta.content === '1' : false;
};

NL.supportsVectorMaps = function () {
    if (typeof L === 'undefined' || typeof L.maplibreGL !== 'function' || typeof maplibregl === 'undefined') {
        return false;
    }
    try {
        const canvas = document.createElement('canvas');
        return !!(window.WebGLRenderingContext && (
            canvas.getContext('webgl2')
            || canvas.getContext('webgl')
            || canvas.getContext('experimental-webgl')
        ));
    } catch (e) {
        return false;
    }
};

NL.polishNightVectorStyle = function (glMap) {
    if (!glMap || !glMap.getStyle() || !glMap.getLayer('highway_major_inner')) {
        return;
    }
    const setPaint = (id, prop, val) => {
        try {
            if (glMap.getLayer(id)) {
                glMap.setPaintProperty(id, prop, val);
            }
        } catch (e) { /* ignore incompatible layer properties */ }
    };

    // Subtle building footprints at zoom 12+
    setPaint('building', 'fill-color', '#1a2742');
    setPaint('building', 'fill-opacity', 0.52);

    // Clear luminous midnight navigation road hierarchy
    setPaint('highway_motorway_casing', 'line-color', '#364d73');
    setPaint('highway_motorway_inner', 'line-color', '#6384b8');
    setPaint('highway_motorway_subtle', 'line-color', 'rgba(99, 132, 184, 0.5)');

    setPaint('highway_major_casing', 'line-color', '#283956');
    setPaint('highway_major_inner', 'line-color', '#4f6b99');
    setPaint('highway_major_subtle', 'line-color', 'rgba(79, 107, 153, 0.48)');

    setPaint('highway_minor', 'line-color', '#3b5173');
    setPaint('highway_path', 'line-color', '#2c3e5a');

    // Crisp road & Dhaka neighborhood labels with dark halo
    ['highway_name_other', 'highway_ref', 'place_town', 'place_city', 'place_city_large'].forEach(id => {
        setPaint(id, 'text-color', '#e2e8f0');
        setPaint(id, 'text-halo-color', '#0b1120');
        setPaint(id, 'text-halo-width', 1.5);
    });
    setPaint('place_suburb', 'text-color', '#cbd5e1');
    setPaint('place_suburb', 'text-halo-color', '#0b1120');
};

NL.createRasterFallbackViews = function (paneName) {
    const perfOpts = { updateWhenIdle: true, keepBuffer: 2, pane: paneName || 'tilePane' };
    return {
        night: () => L.layerGroup([
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}', Object.assign({
                maxZoom: 20,
                maxNativeZoom: 16,
                attribution: 'Tiles &copy; Esri &mdash; Esri, HERE, Garmin, OpenStreetMap contributors'
            }, perfOpts)),
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}', Object.assign({
                maxZoom: 20,
                maxNativeZoom: 16,
                zIndex: 2
            }, perfOpts))
        ]),
        street: () => L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', Object.assign({
            maxZoom: 20,
            maxNativeZoom: 18,
            attribution: 'Tiles &copy; Esri &mdash; Source: Esri, HERE, Garmin, OpenStreetMap contributors'
        }, perfOpts)),
        satellite: () => L.layerGroup([
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', Object.assign({
                maxZoom: 20,
                maxNativeZoom: 18,
                attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics'
            }, perfOpts)),
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', Object.assign({
                maxZoom: 20,
                maxNativeZoom: 18,
                zIndex: 2
            }, perfOpts)),
            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', Object.assign({
                maxZoom: 20,
                maxNativeZoom: 18,
                zIndex: 3
            }, perfOpts))
        ])
    };
};

NL.createBaseViewFactories = function (paneName, onVectorError) {
    const raster = NL.createRasterFallbackViews(paneName);
    const useVector = NL.supportsVectorMaps();

    const makeVectorLayer = (styleUrl, isNight) => {
        const glLayer = L.maplibreGL({
            style: styleUrl,
            interactive: false,
            pane: paneName || 'tilePane'
        });

        glLayer.getAttribution = function () {
            return '&copy; <a href="https://openfreemap.org" target="_blank" rel="noopener">OpenFreeMap</a> &copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>';
        };

        const origOnAdd = glLayer.onAdd;
        glLayer.onAdd = function (map) {
            origOnAdd.call(this, map);
            const glMap = this.getMaplibreMap();
            if (!glMap) return;

            let failed = false;
            glMap.once('style.load', () => {
                if (isNight) {
                    NL.polishNightVectorStyle(glMap);
                }
                try { glMap.resize(); } catch (e) { /* ignore */ }
            });
            glMap.on('error', err => {
                if (failed) return;
                // Only fall back to raster if the style itself fails to load, not minor glyph/tile blips
                if (err && err.error && /style|Failed to fetch/i.test(String(err.error.message || '')) && typeof onVectorError === 'function') {
                    failed = true;
                    onVectorError(isNight ? 'night' : 'street');
                }
            });
        };

        return glLayer;
    };

    return {
        night: () => useVector ? makeVectorLayer('https://tiles.openfreemap.org/styles/fiord', true) : raster.night(),
        street: () => useVector ? makeVectorLayer('https://tiles.openfreemap.org/styles/liberty', false) : raster.street(),
        satellite: raster.satellite
    };
};

NL.createBaseViews = function () {
    const raster = NL.createRasterFallbackViews('tilePane');
    return {
        night: raster.night(),
        street: raster.street(),
        satellite: raster.satellite()
    };
};

NL.tileLayer = function () {
    return NL.createRasterFallbackViews('tilePane').night();
};

NL.map = function (id, center, zoom, opts) {
    const options = opts || {};
    const m = L.map(id, {
        minZoom: options.minZoom != null ? options.minZoom : 3,
        maxZoom: options.maxZoom != null ? options.maxZoom : 20
    }).setView(center || NL.DHAKA, zoom || 12);

    // Keep WebGL/raster base layers strictly below Traffic (tilePane: 200), Heatmap/Routes (400), Markers (600), and Pills (650)
    const basePane = m.createPane('nlBasePane');
    basePane.style.zIndex = '150';

    const rasterFallbacks = NL.createRasterFallbackViews('nlBasePane');
    const viewFactories = NL.createBaseViewFactories('nlBasePane', failedKey => {
        if (failedKey !== activeKey) return;
        if (activeLayer && m.hasLayer(activeLayer)) {
            m.removeLayer(activeLayer);
        }
        activeLayer = rasterFallbacks[failedKey]().addTo(m);
    });

    let saved = 'night';
    try {
        const stored = localStorage.getItem('nl_map_style');
        if (stored && viewFactories[stored]) saved = stored;
    } catch (e) { /* storage disabled */ }

    let activeKey = (options.style && viewFactories[options.style]) ? options.style : saved;
    let activeLayer = viewFactories[activeKey]().addTo(m);
    const switcherButtons = {};

    m._nlSyncSize = function () {
        [60, 260].forEach(delay => setTimeout(() => {
            m.invalidateSize();
            if (activeLayer && typeof activeLayer.getMaplibreMap === 'function') {
                const glMap = activeLayer.getMaplibreMap();
                if (glMap) {
                    try { glMap.resize(); } catch (err) { /* ignore */ }
                }
            }
        }, delay));
    };

    m.nlSetStyle = function (key) {
        if (!viewFactories[key] || key === activeKey) return;
        if (activeLayer && m.hasLayer(activeLayer)) {
            m.removeLayer(activeLayer);
        }
        activeKey = key;
        activeLayer = viewFactories[key]().addTo(m);
        try { localStorage.setItem('nl_map_style', key); } catch (e) { /* ignore */ }
        Object.entries(switcherButtons).forEach(([k, btn]) => {
            btn.classList.toggle('is-active', k === key);
            btn.setAttribute('aria-pressed', k === key ? 'true' : 'false');
        });
    };

    m._nlDefaultView = { center: center || NL.DHAKA, zoom: zoom || 12 };
    m._nlRouteBounds = null;

    if (!options.hideUtils) {
        const UtilsControl = L.Control.extend({
            options: { position: 'topleft' },
            onAdd: function () {
                const bar = L.DomUtil.create('div', 'leaflet-bar leaflet-control nl-map-utils');
                L.DomEvent.disableClickPropagation(bar);
                L.DomEvent.disableScrollPropagation(bar);

                const recenterBtn = L.DomUtil.create('a', '', bar);
                recenterBtn.href = '#';
                recenterBtn.setAttribute('role', 'button');
                recenterBtn.title = 'Recenter route / map';
                recenterBtn.setAttribute('aria-label', 'Recenter route / map');
                recenterBtn.textContent = '⌖';
                recenterBtn.addEventListener('click', e => {
                    e.preventDefault();
                    if (m._nlRouteBounds && typeof m._nlRouteBounds.isValid === 'function' && m._nlRouteBounds.isValid()) {
                        m.fitBounds(m._nlRouteBounds, { padding: [36, 36] });
                    } else {
                        m.setView(m._nlDefaultView.center, m._nlDefaultView.zoom);
                    }
                });

                const fsBtn = L.DomUtil.create('a', '', bar);
                fsBtn.href = '#';
                fsBtn.setAttribute('role', 'button');
                fsBtn.title = 'Toggle fullscreen map';
                fsBtn.setAttribute('aria-label', 'Toggle fullscreen map');
                fsBtn.textContent = '⛶';

                const syncSize = () => {
                    [60, 260].forEach(delay => setTimeout(() => {
                        m.invalidateSize();
                        if (activeLayer && typeof activeLayer.getMaplibreMap === 'function') {
                            const glMap = activeLayer.getMaplibreMap();
                            if (glMap) {
                                try { glMap.resize(); } catch (err) { /* ignore */ }
                            }
                        }
                    }, delay));
                };

                const updateFsUi = isFs => {
                    fsBtn.textContent = isFs ? '✕' : '⛶';
                    document.body.style.overflow = isFs ? 'hidden' : '';
                    syncSize();
                };

                fsBtn.addEventListener('click', async e => {
                    e.preventDefault();
                    const container = m.getContainer();
                    if (document.fullscreenElement === container) {
                        try { await document.exitFullscreen(); } catch (err) { container.classList.remove('nl-map-fs'); }
                        updateFsUi(false);
                        return;
                    }
                    if (container.classList.contains('nl-map-fs')) {
                        container.classList.remove('nl-map-fs');
                        updateFsUi(false);
                        return;
                    }
                    if (typeof container.requestFullscreen === 'function') {
                        try {
                            await container.requestFullscreen();
                            updateFsUi(true);
                            return;
                        } catch (err) { /* fall back to CSS fullscreen */ }
                    }
                    container.classList.add('nl-map-fs');
                    updateFsUi(true);
                });

                document.addEventListener('fullscreenchange', () => {
                    const container = m.getContainer();
                    if (document.fullscreenElement !== container && !container.classList.contains('nl-map-fs')) {
                        updateFsUi(false);
                    }
                });

                return bar;
            }
        });
        new UtilsControl().addTo(m);
    }

    if (!options.hideSwitcher) {
        const SwitcherControl = L.Control.extend({
            options: { position: 'topright' },
            onAdd: function () {
                const wrap = L.DomUtil.create('div', 'nl-map-switcher');
                wrap.setAttribute('role', 'group');
                wrap.setAttribute('aria-label', 'Map style');
                L.DomEvent.disableClickPropagation(wrap);
                L.DomEvent.disableScrollPropagation(wrap);

                const items = [
                    { key: 'night', label: '🌙 Night' },
                    { key: 'street', label: '🗺️ Street' },
                    { key: 'satellite', label: '🛰️ Satellite' }
                ];

                items.forEach(item => {
                    const btn = L.DomUtil.create('button', item.key === activeKey ? 'is-active' : '', wrap);
                    btn.type = 'button';
                    btn.dataset.style = item.key;
                    btn.textContent = item.label;
                    btn.setAttribute('aria-pressed', item.key === activeKey ? 'true' : 'false');
                    btn.addEventListener('click', () => m.nlSetStyle(item.key));
                    switcherButtons[item.key] = btn;
                });

                return wrap;
            }
        });
        new SwitcherControl().addTo(m);
    }

    setTimeout(() => {
        m.invalidateSize();
        if (activeLayer && typeof activeLayer.getMaplibreMap === 'function') {
            const glMap = activeLayer.getMaplibreMap();
            if (glMap) {
                try { glMap.resize(); } catch (e) { /* ignore */ }
            }
        }
    }, 200);
    return m;
};

NL.startPin = function (title) {
    return L.divIcon({
        className: '',
        html: `<div class="nl-start-pin" title="${NL.esc(title || 'Start A')}"><span class="nl-start-pin-core"></span></div>`,
        iconSize: [22, 22],
        iconAnchor: [11, 11],
        popupAnchor: [0, -12]
    });
};

NL.destPin = function (title) {
    return L.divIcon({
        className: '',
        html: `<div class="nl-dest-pin" title="${NL.esc(title || 'Destination B')}">
            <svg width="28" height="36" viewBox="0 0 28 36" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path d="M14 1C6.82 1 1 6.82 1 14C1 23.75 14 35 14 35C14 35 27 23.75 27 14C27 6.82 21.18 1 14 1Z" fill="#E11D48" stroke="#FFFFFF" stroke-width="2"/>
                <circle cx="14" cy="13.5" r="5.5" fill="#FFFFFF"/>
                <text x="14" y="16" text-anchor="middle" fill="#BE123C" font-size="8.5" font-weight="800" font-family="system-ui, sans-serif">B</text>
            </svg>
        </div>`,
        iconSize: [28, 36],
        iconAnchor: [14, 34],
        popupAnchor: [0, -32]
    });
};

NL.routePalette = {
    fastest: { inner: '#3b82f6', casing: '#1e3a8a', weight: 5, casingWeight: 9 },
    well_lit: { inner: '#8b5cf6', casing: '#4c1d95', weight: 5, casingWeight: 9 },
    safest: { inner: '#10b981', casing: '#064e3b', weight: 6, casingWeight: 10 },
};

NL.renderCorridorHavens = function (map, havens, layers) {
    if (!Array.isArray(havens) || !havens.length) return;
    const iconMeta = {
        police: { emoji: '🛡️', cls: '', label: 'Police Station' },
        hospital: { emoji: '✚', cls: 'is-hospital', label: '24/7 Hospital' },
        pharmacy: { emoji: '💊', cls: 'is-pharmacy', label: '24/7 Pharmacy' },
        transit_hub: { emoji: '🚇', cls: 'is-transit', label: 'MRT / Transit Hub' },
    };

    havens.forEach(h => {
        const meta = iconMeta[h.type] || { emoji: '🛡️', cls: '', label: h.type || 'Safe Haven' };
        const icon = L.divIcon({
            className: '',
            html: `<div class="nl-haven-pin ${meta.cls}" title="${NL.esc(h.name)}">${meta.emoji}</div>`,
            iconSize: [24, 24],
            iconAnchor: [12, 12],
            popupAnchor: [0, -12]
        });
        const popup = document.createElement('div');
        popup.className = 'text-xs space-y-0.5';

        const titleEl = document.createElement('div');
        titleEl.className = 'font-bold text-slate-100';
        titleEl.textContent = meta.emoji + ' ' + String(h.name || '');
        popup.appendChild(titleEl);

        const typeEl = document.createElement('div');
        typeEl.className = 'text-indigo-300 font-semibold';
        typeEl.textContent = String(meta.label || '');
        popup.appendChild(typeEl);

        if (h.address) {
            const addrEl = document.createElement('div');
            addrEl.className = 'text-slate-300';
            addrEl.textContent = String(h.address);
            popup.appendChild(addrEl);
        }

        layers.push(L.marker([h.lat, h.lng], { icon }).addTo(map).bindPopup(popup));
    });
};

NL.focusStep = function (map, lat, lng, instruction, layers) {
    if (!map || lat == null || lng == null) return;
    if (map._nlStepMarker && map.hasLayer(map._nlStepMarker)) {
        map.removeLayer(map._nlStepMarker);
    }
    map.setView([lat, lng], Math.max(map.getZoom(), 16), { animate: true });
    const icon = L.divIcon({
        className: '',
        html: '<div class="nl-step-pulse"></div>',
        iconSize: [26, 26],
        iconAnchor: [13, 13],
    });
    const mkr = L.marker([lat, lng], { icon }).addTo(map);
    if (instruction) {
        const popup = document.createElement('div');
        popup.className = 'text-xs font-semibold';
        popup.textContent = String(instruction);
        mkr.bindPopup(popup).openPopup();
    }
    map._nlStepMarker = mkr;
    if (Array.isArray(layers)) layers.push(mkr);
};

NL.highlightRoute = function (routeLayers, key, cardSelector) {
    Object.entries(routeLayers).forEach(([k, entry]) => {
        const active = k === key;
        if (entry.casing) {
            entry.casing.setStyle({
                opacity: active ? 0.9 : 0.25,
                weight: active ? (entry.casingWeight + 1) : 5
            });
            if (active) entry.casing.bringToFront();
        }
        if (entry.line) {
            entry.line.setStyle({
                opacity: active ? 0.98 : 0.35,
                weight: active ? (entry.weight + 1) : 3
            });
            if (active) entry.line.bringToFront();
        }
        if (entry.flow) {
            entry.flow.setStyle({ opacity: active ? 0.9 : 0 });
            if (active) entry.flow.bringToFront();
        }
        if (entry.pill) {
            const el = entry.pill.getElement();
            if (el) el.style.opacity = active ? '1' : '0.45';
        }
    });

    if (cardSelector) {
        document.querySelectorAll(cardSelector).forEach(c => {
            const match = c.dataset.key === key;
            c.classList.toggle('ring-2', match);
            c.classList.toggle('ring-indigo-500', match);
            c.classList.toggle('shadow-lg', match);
        });
    }
};

NL.renderRoutes = function (map, d, routeLayers, layers, routeLabels, cardSelector, onSelect) {
    // 1. Background alternative routes
    (d.routes || []).forEach((rt, i) => {
        if (i === d.fastest || i === d.safest || i === d.well_lit || !rt.coords || !rt.coords.length) return;
        const altCasing = L.polyline(rt.coords, {
            color: '#334155', weight: 6, opacity: 0.28, lineCap: 'round', lineJoin: 'round'
        }).addTo(map);
        const altLine = L.polyline(rt.coords, {
            color: '#94a3b8', weight: 3.5, opacity: 0.55, lineCap: 'round', lineJoin: 'round'
        }).addTo(map);
        layers.push(altCasing, altLine);
    });

    // 2. Primary routes in z-order (safest last so it sits on top)
    const seenIndices = new Set();
    ['fastest', 'well_lit', 'safest'].forEach(key => {
        const idx = d[key];
        if (idx === undefined || idx === null) return;
        const rt = d.routes[idx];
        if (!rt || !rt.coords || !rt.coords.length) return;

        const pal = NL.routePalette[key] || NL.routePalette.fastest;
        const isDefault = key === 'safest';
        const casing = L.polyline(rt.coords, {
            color: pal.casing,
            weight: pal.casingWeight,
            opacity: isDefault ? 0.9 : 0.45,
            lineCap: 'round',
            lineJoin: 'round'
        }).addTo(map);

        const line = L.polyline(rt.coords, {
            color: pal.inner,
            weight: pal.weight,
            opacity: isDefault ? 0.98 : 0.65,
            lineCap: 'round',
            lineJoin: 'round'
        }).addTo(map);

        const flow = L.polyline(rt.coords, {
            color: '#a7f3d0',
            weight: 2.5,
            opacity: isDefault ? 0.9 : 0,
            dashArray: '8 12',
            className: 'nl-route-flow',
            interactive: false,
            lineCap: 'round',
            lineJoin: 'round'
        }).addTo(map);

        const labelText = (routeLabels && routeLabels[key]) || key;
        line.bindPopup(NL.popupText(labelText));
        line.on('click', () => {
            NL.highlightRoute(routeLayers, key, cardSelector);
            if (typeof onSelect === 'function') onSelect(key);
        });

        let pill = null;
        const isDominatedDup = !isDefault && (idx === d.safest || seenIndices.has(idx));
        if (!isDominatedDup) {
            seenIndices.add(idx);
            const mid = rt.coords[Math.floor(rt.coords.length / 2)];
            if (mid) {
                const dur = Math.round(rt.duration_min != null ? Number(rt.duration_min) : (Number(rt.duration_s || 0) / 60));
                const dist = (rt.distance_km != null ? Number(rt.distance_km) : (Number(rt.distance_m || 0) / 1000)).toFixed(1);
                pill = L.tooltip({
                    permanent: true,
                    direction: 'center',
                    interactive: true,
                    className: 'nl-eta-pill' + (key === 'safest' ? ' is-safest' : '')
                })
                    .setLatLng(mid)
                    .setContent(`${dur} min · ${dist} km`)
                    .addTo(map);
                layers.push(pill);
            }
        }

        routeLayers[key] = {
            casing,
            line,
            flow,
            pill,
            weight: pal.weight,
            casingWeight: pal.casingWeight,
            getBounds: () => line.getBounds()
        };
        layers.push(casing, line, flow);
    });

    // 3. Corridor safe havens along the safest/selected route
    const havens = Array.isArray(d.corridor_havens) && d.corridor_havens.length
        ? d.corridor_havens
        : ((d.routes[d.safest] && d.routes[d.safest].corridor_havens) || (d.routes[d.safest] && d.routes[d.safest].haven_list) || []);
    NL.renderCorridorHavens(map, havens, layers);

    // 4. Highlight safest initially & cache route bounds for Recenter utility button
    const primary = routeLayers.safest || routeLayers.fastest || null;
    if (routeLayers.safest) {
        NL.highlightRoute(routeLayers, 'safest', cardSelector);
    }
    if (primary && typeof primary.getBounds === 'function') {
        map._nlRouteBounds = primary.getBounds();
    }

    return primary;
};

NL.popupText = function (text) {
    const span = document.createElement('span');
    span.textContent = String(text == null ? '' : text);
    return span;
};

NL.popupVenue = function (venue) {
    const box = document.createElement('div');
    const title = document.createElement('strong');
    title.textContent = String(venue && venue.name != null ? venue.name : '');
    box.appendChild(title);
    box.appendChild(document.createElement('br'));

    const meta = document.createElement('span');
    meta.textContent = String(venue && venue.area ? venue.area : '') + ' · ' + String(venue && venue.badge ? venue.badge : 'unrated');
    box.appendChild(meta);
    box.appendChild(document.createElement('br'));

    const link = document.createElement('a');
    const venueId = Number.parseInt(venue && venue.id, 10);
    link.href = Number.isFinite(venueId) ? '/venues/' + venueId : '/venues';
    link.textContent = 'Details';
    box.appendChild(link);

    return box;
};

NL.dot = function (map, lat, lng, color, content) {
    const c = L.circleMarker([lat, lng], { radius: 9, color: color, fillColor: color, fillOpacity: 0.85, weight: 2 }).addTo(map);
    if (content instanceof Node) {
        c.bindPopup(content);
    } else if (content != null && content !== '') {
        // Wrap arbitrary string content in a text node so Leaflet never interprets HTML payloads.
        c.bindPopup(NL.popupText(content));
    }
    return c;
};

NL.csrf = function () {
    const el = document.querySelector('meta[name="csrf-token"]');
    return el ? el.content : '';
};

NL.post = async function (url, body) {
    const r = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': NL.csrf() },
        body: JSON.stringify(body || {})
    });
    let data = null;
    try { data = await r.json(); } catch (e) { /* not json */ }
    return { ok: r.ok, status: r.status, data: data };
};

NL.esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
};

NL.safeUrl = function (url, allowRelative) {
    if (typeof url !== 'string') {
        return null;
    }
    if (/[\u0000-\u001F\u007F\\]/.test(url)) {
        return null;
    }
    const trimmed = url.trim();
    if (!trimmed) {
        return null;
    }
    if (allowRelative && trimmed.startsWith('/') && !trimmed.startsWith('//')) {
        try {
            const parsed = new URL(trimmed, window.location.origin);
            if (
                parsed.origin === window.location.origin &&
                (parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
                !parsed.pathname.startsWith('//')
            ) {
                return parsed.pathname + parsed.search + parsed.hash;
            }
        } catch (e) {
            return null;
        }
        return null;
    }
    if (!/^https?:\/\//i.test(trimmed)) {
        return null;
    }
    try {
        const parsed = new URL(trimmed);
        if ((parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.username || parsed.password) {
            return null;
        }
        return parsed.href;
    } catch (e) {
        return null;
    }
};

NL.locate = function () {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            return reject(new Error('Geolocation not supported in this browser.'));
        }
        navigator.geolocation.getCurrentPosition(
            p => resolve({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy }),
            err => {
                if (err && err.code === 1) {
                    return reject(err);
                }
                navigator.geolocation.getCurrentPosition(
                    p2 => resolve({ lat: p2.coords.latitude, lng: p2.coords.longitude, accuracy: p2.coords.accuracy }),
                    err2 => reject(err2 || err),
                    { enableHighAccuracy: false, timeout: 8000, maximumAge: 300000 }
                );
            },
            { enableHighAccuracy: true, timeout: 5000, maximumAge: 30000 }
        );
    });
};
