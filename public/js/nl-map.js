/* NightLifeBD map helpers (Leaflet + Carto Voyager / OpenStreetMap fallback, no API key needed) */
window.NL = window.NL || {};
NL.DHAKA = [23.7806, 90.4075];
NL.colors = { safe: '#16a34a', moderate: '#d97706', caution: '#dc2626', unrated: '#64748b' };

NL.tileLayer = function () {
    const primary = L.tileLayer('https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png', {
        subdomains: 'abcd',
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors &copy; <a href="https://carto.com/attributions">CARTO</a>'
    });

    let switchedToFallback = false;
    primary.on('tileerror', function () {
        if (switchedToFallback || !this._map) {
            return;
        }
        switchedToFallback = true;
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(this._map);
    });

    return primary;
};

NL.map = function (id, center, zoom) {
    const m = L.map(id).setView(center || NL.DHAKA, zoom || 12);
    NL.tileLayer().addTo(m);
    setTimeout(() => m.invalidateSize(), 200);
    return m;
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
