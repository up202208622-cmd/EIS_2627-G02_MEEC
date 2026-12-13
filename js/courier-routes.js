// Courier page – "Route planner" (WP2, Rafael).
// Uses apiRequest() from users.js and Leaflet (vendor/leaflet).
//   GET  /courier/routes/available      orders already accepted and paid, not yet in a route
//   POST /courier/routes/preview        capacity check + stops + OSRM geometry (nothing is saved)
//   POST /courier/routes                creates the route
//   GET  /courier/routes[/{id}]         list / details
//   POST /courier/routes/{id}/start     DELETE /courier/routes/{id}  (planned routes only)
// Needs in courier.html: <div id="routes-root"></div> inside <section id="routes">.
(function () {
    'use strict';
    var root = document.getElementById('routes-root');
    if (!root) { return; }

    var PORTO = [41.1579, -8.6291];
    var st = { vehicles: [], orders: [], routes: [], vehicleId: '', selected: {}, preview: null, map: null, layer: null, busy: false };

    function el(tag, attrs, children) {
        var n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'text') { n.textContent = attrs[k]; }
            else if (k === 'class') { n.className = attrs[k]; }
            else { n.setAttribute(k, attrs[k]); }
        });
        (children || []).forEach(function (c) { if (c) { n.appendChild(c); } });
        return n;
    }
    function fmt(n, d) { return Number(n).toLocaleString('pt-PT', { minimumFractionDigits: d || 0, maximumFractionDigits: d === undefined ? 1 : d }); }

    // ---------- Skeleton ----------
    root.innerHTML =
        '<div class="rt-grid">' +
        '<div class="rt-col">' +
        '<section class="panel" aria-labelledby="rt-new-title"><h2 id="rt-new-title">Plan a route</h2>' +
        '<p class="rt-status" id="rt-status" role="status" aria-live="polite"></p>' +
        '<div class="field"><label for="rt-vehicle">Vehicle</label><select id="rt-vehicle"></select>' +
        '<p class="field-help" id="rt-vehicle-help"></p></div>' +
        '<fieldset class="field"><legend>Orders to include</legend><ul class="order-list" id="rt-orders"></ul>' +
        '<p class="empty" id="rt-orders-empty" hidden>No paid orders are waiting for a route. Accept an offer first.</p></fieldset>' +
        '<div class="rt-load" id="rt-load" hidden>' +
        '<div><div class="rt-meter-head"><span id="rt-w-l">Weight</span><span class="rt-meter-text" id="rt-w-t"></span></div>' +
        '<div class="rt-track"><div class="rt-fill" id="rt-w" role="progressbar" aria-labelledby="rt-w-l" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div></div></div>' +
        '<div><div class="rt-meter-head"><span id="rt-v-l">Volume</span><span class="rt-meter-text" id="rt-v-t"></span></div>' +
        '<div class="rt-track"><div class="rt-fill" id="rt-v" role="progressbar" aria-labelledby="rt-v-l" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div></div></div></div>' +
        '<p class="field-error" id="rt-error" hidden></p>' +
        '<div class="route-actions"><button class="btn btn-primary" id="rt-create" type="button" disabled>Create route</button>' +
        '<button class="btn btn-ghost" id="rt-clear" type="button">Clear selection</button></div>' +
        '</section>' +
        '<section class="panel" aria-labelledby="rt-list-title"><h2 id="rt-list-title">My routes</h2>' +
        '<ul class="rt-routes" id="rt-routes"></ul><p class="empty" id="rt-routes-empty" hidden>You have no routes yet.</p></section>' +
        '</div>' +
        '<aside class="rt-col rt-side" aria-label="Route map"><section class="panel"><h2>Map</h2>' +
        '<div class="map-wrap"><div id="rt-map" class="map" role="group" aria-label="Map with the stops of the route"></div>' +
        '<p class="map-note" id="rt-map-note" hidden>The map could not be loaded. Check your Internet connection.</p></div>' +
        '<dl class="rt-summary-box is-empty" id="rt-box" aria-live="polite">' +
        '<div><dt>Distance</dt><dd id="rt-box-km">–</dd></div><div><dt>Estimated time</dt><dd id="rt-box-min">–</dd></div></dl>' +
        '<p class="rt-summary-note" id="rt-box-note">Select orders to see the distance and time.</p>' +
        '<ol class="rt-stops" id="rt-stops"></ol><p class="field-help" id="rt-map-caption"></p></section></aside></div>';

    var $ = function (id) { return document.getElementById(id); };

    function say(text, kind) {
        // Pop-up fixo no topo: o aviso vê-se onde quer que a pessoa esteja na página.
        $('rt-status').textContent = '';
        notify(text, kind);
    }
    function showError(text) { var e = $('rt-error'); e.textContent = text || ''; e.hidden = !text; }
    function errText(e) {
        if (e && e.fields) {
            var k = Object.keys(e.fields);
            if (k.length) { return e.fields[k[0]]; }
        }
        return (e && e.message) || 'Something went wrong. Try again.';
    }

    // ---------- Data ----------
    async function loadAll() {
        try {
            var r = await Promise.all([
                apiRequest('GET', '/courier/vehicles'),
                apiRequest('GET', '/courier/routes/available'),
                apiRequest('GET', '/courier/routes')
            ]);
            st.vehicles = r[0].vehicles || [];
            st.orders = r[1].orders || [];
            st.routes = r[2].routes || [];
            // forget selections that are no longer available
            Object.keys(st.selected).forEach(function (id) {
                if (!st.orders.some(function (o) { return String(o.id) === id; })) { delete st.selected[id]; }
            });
        } catch (e) {
            say(e.status === 0 ? 'The server is not reachable. Start Apache and MySQL in XAMPP.' : errText(e), 'error');
        }
        renderVehicles(); renderOrders(); renderRoutes(); refreshPreview();
    }

    function renderVehicles() {
        var sel = $('rt-vehicle');
        sel.innerHTML = '';
        sel.appendChild(el('option', { value: '', text: 'Select a vehicle…' }));
        st.vehicles.forEach(function (v) {
            var o = el('option', { value: v.id, text: v.license_plate + ' · ' + v.model + ' (' + v.vehicle_type.name + ')' + (v.usable ? '' : ' – not usable') });
            if (!v.usable) { o.disabled = true; }
            sel.appendChild(o);
        });
        sel.value = st.vehicleId;
        var v = currentVehicle();
        $('rt-vehicle-help').textContent = v
            ? 'Limit: ' + fmt(v.vehicle_type.max_weight_kg) + ' kg and ' + fmt(v.vehicle_type.max_vol_m3, 2) + ' m³.'
            : 'Only vehicles approved by Staff, with valid insurance and inspection, can be used.';
    }
    function currentVehicle() {
        return st.vehicles.filter(function (v) { return String(v.id) === String(st.vehicleId); })[0] || null;
    }

    function renderOrders() {
        var ul = $('rt-orders');
        ul.innerHTML = '';
        $('rt-orders-empty').hidden = st.orders.length > 0;
        st.orders.forEach(function (o) {
            var id = 'rt-o-' + o.id;
            var cb = el('input', { type: 'checkbox', id: id, value: o.id });
            cb.checked = !!st.selected[o.id];
            cb.addEventListener('change', function () {
                if (cb.checked) { st.selected[o.id] = true; } else { delete st.selected[o.id]; }
                refreshPreview();
            });
            var label = el('label', { for: id, class: 'rt-order' }, [
                cb,
                el('span', {}, [
                    el('strong', { text: 'Order #' + o.id }),
                    el('span', { class: 'rt-order-meta', text: fmt(o.trip_km) + ' km · ' + fmt(o.weight_kg) + ' kg · ' + fmt(o.volume_m3, 2) + ' m³' })
                ])
            ]);
            ul.appendChild(el('li', {}, [label]));
        });
    }

    function renderRoutes() {
        var ul = $('rt-routes');
        ul.innerHTML = '';
        $('rt-routes-empty').hidden = st.routes.length > 0;
        st.routes.forEach(function (r) {
            var li = el('li', { class: 'rt-route' });
            function fact(label, value) { return el('div', {}, [el('dt', { text: label }), el('dd', { text: value })]); }
            var head = el('button', { type: 'button', class: 'rt-route-open' }, [
                el('span', { class: 'rt-route-head' }, [
                    el('strong', { text: 'Route #' + r.id }),
                    el('span', { class: 'badge badge-' + r.status, text: r.status.replace('_', ' ') })
                ]),
                el('span', { class: 'rt-route-vehicle', text: r.vehicle.model + ' (' + r.vehicle.type + ') · ' + r.vehicle.license_plate }),
                el('dl', { class: 'rt-facts' }, [
                    fact('Orders', String(r.orders_count)),
                    fact('Distance', '≈ ' + fmt(r.distance_km) + ' km'),
                    fact('Weight', fmt(r.weight_kg) + ' kg'),
                    fact('Volume', fmt(r.volume_m3, 2) + ' m³')
                ])
            ]);
            head.addEventListener('click', function () { openRoute(r.id); });
            li.appendChild(head);
            ul.appendChild(li);
        });
    }

    // ---------- Preview ----------
    function selectedIds() { return Object.keys(st.selected).map(Number).sort(function (a, b) { return a - b; }); }

    var previewSeq = 0;
    async function refreshPreview() {
        var ids = selectedIds();
        var v = currentVehicle();
        st.preview = null;
        showError('');
        $('rt-create').disabled = true;
        $('rt-load').hidden = !v;
        if (!v || !ids.length) {
            updateLoad(v, null);
            drawStops(null);
            return;
        }
        var mine = ++previewSeq;
        try {
            var data = await apiRequest('POST', '/courier/routes/preview', { vehicle_id: v.id, order_ids: ids });
            if (mine !== previewSeq) { return; }
            st.preview = data.preview;
            updateLoad(v, data.preview.capacity);
            var p = data.preview;
            $('rt-create').disabled = !p.capacity.fits;
            if (!p.capacity.fits) { showError(overMessage(p.capacity)); }
            drawStops(p);
        } catch (e) {
            if (mine !== previewSeq) { return; }
            if (e.code === 'ROUTE_OVER_CAPACITY') { showError(errText(e)); }
            else { showError(errText(e)); }
            updateLoad(v, null);
            drawStops(null);
        }
    }
    function overMessage(c) {
        var what = (c.exceeded || []).join(' and the ');
        return 'These orders do not fit in this vehicle: the ' + what + (c.exceeded && c.exceeded.length > 1 ? ' are' : ' is') + ' over the limit. Remove an order or pick a larger vehicle.';
    }
    function setMeter(id, textId, used, max, unit, digits) {
        var pct = max > 0 ? (used / max) * 100 : 0;
        var bar = $(id), text = $(textId);
        bar.style.width = Math.min(100, pct) + '%';
        bar.setAttribute('aria-valuenow', String(Math.min(100, Math.round(pct))));
        bar.className = 'rt-fill' + (pct > 100 ? ' over' : (pct >= 80 ? ' warn' : ''));
        text.textContent = fmt(used, digits) + ' / ' + fmt(max, digits) + ' ' + unit + ' · ' + fmt(pct, 0) + '%' + (pct > 100 ? ' – over the limit' : '');
        text.className = 'rt-meter-text' + (pct > 100 ? ' over' : '');
    }
    function updateLoad(v, c) {
        if (!v) { return; }
        setMeter('rt-w', 'rt-w-t', c ? c.weight_kg : 0, v.vehicle_type.max_weight_kg, 'kg', 1);
        setMeter('rt-v', 'rt-v-t', c ? c.volume_m3 : 0, v.vehicle_type.max_vol_m3, 'm³', 2);
    }

    // ---------- Map ----------
    function initMap() {
        if (typeof L === 'undefined') { $('rt-map-note').hidden = false; return; }
        st.map = L.map('rt-map', { scrollWheelZoom: false }).setView(PORTO, 12);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
        }).addTo(st.map);
        st.layer = L.layerGroup().addTo(st.map);
    }
    function drawStops(r) {
        var list = $('rt-stops');
        list.innerHTML = '';
        if (st.layer) { st.layer.clearLayers(); }
        var box = $('rt-box');
        if (!r || !r.stops || !r.stops.length) {
            box.className = 'rt-summary-box is-empty';
            $('rt-box-km').textContent = '–'; $('rt-box-min').textContent = '–';
            $('rt-box-note').textContent = 'Select orders to see the distance and time.';
            $('rt-map-caption').textContent = '';
            return;
        }
        box.className = 'rt-summary-box';
        $('rt-box-km').innerHTML = ''; $('rt-box-km').appendChild(document.createTextNode(fmt(r.distance_km) + ' '));
        $('rt-box-km').appendChild(el('small', { text: 'km' }));
        $('rt-box-min').innerHTML = ''; $('rt-box-min').appendChild(document.createTextNode(fmt(r.duration_min, 0) + ' '));
        $('rt-box-min').appendChild(el('small', { text: 'min' }));
        $('rt-box-note').textContent = r.source === 'estimate'
            ? 'Estimate in a straight line: the road routing service did not answer.'
            : 'Along the roads, from the first pick-up to the last drop-off.';
        var pts = [];
        r.stops.forEach(function (s) {
            var text = (s.type === 'pickup' ? 'Pick up' : 'Deliver') + ' order #' + s.order_id;
            list.appendChild(el('li', { class: 'rt-stop rt-' + s.type, text: text }));
            var p = [s.lat, s.long];
            pts.push(p);
            if (st.map) {
                L.marker(p, { icon: L.divIcon({ className: '', html: '<span class="rt-pin rt-pin-' + s.type + '">' + s.seq + '</span>', iconSize: [28, 28], iconAnchor: [14, 14] }) })
                    .addTo(st.layer).bindPopup(text);
            }
        });
        if (st.map) {
            var line = (r.geometry && r.geometry.length) ? r.geometry : pts;
            L.polyline(line, { color: '#0b7a75', weight: 4, dashArray: r.source === 'estimate' ? '6 8' : null }).addTo(st.layer);
            st.map.invalidateSize();
            st.map.fitBounds(L.latLngBounds(line).pad(0.2));
        }
        $('rt-map-caption').textContent = r.source === 'estimate'
            ? 'Straight-line estimate (road routing unavailable).'
            : 'Road route from OpenStreetMap data (OSRM).';
    }

    // ---------- Actions ----------
    async function run(fn) {
        if (st.busy) { return; }
        st.busy = true;
        try { await fn(); } catch (e) { say(errText(e), 'error'); showError(e.code === 'ROUTE_OVER_CAPACITY' ? errText(e) : ''); }
        st.busy = false;
    }
    async function openRoute(id) {
        await run(async function () {
            var d = (await apiRequest('GET', '/courier/routes/' + id)).route;
            drawStops(d);
            renderRouteActions(d);
        });
    }
    function renderRouteActions(d) {
        var box = $('rt-stops');
        var row = el('li', { class: 'rt-actions' });
        row.appendChild(el('strong', { text: 'Route #' + d.id + ' · ' + d.status.replace('_', ' ') }));
        if (d.status === 'planned') {
            var go = el('button', { type: 'button', class: 'btn btn-primary fleet-btn-sm', text: 'Start route' });
            go.addEventListener('click', function () {
                run(async function () { await apiRequest('POST', '/courier/routes/' + d.id + '/start'); say('Route #' + d.id + ' started.'); await loadAll(); document.dispatchEvent(new Event('routes:changed')); });
            });
            var no = el('button', { type: 'button', class: 'btn btn-outline fleet-btn-sm', text: 'Cancel route' });
            no.addEventListener('click', function () {
                run(async function () { await apiRequest('DELETE', '/courier/routes/' + d.id); say('Route cancelled. The orders are available again.'); drawStops(null); await loadAll(); document.dispatchEvent(new Event('routes:changed')); });
            });
            row.appendChild(go); row.appendChild(no);
        }
        box.insertBefore(row, box.firstChild);
    }

    $('rt-vehicle').addEventListener('change', function (e) { st.vehicleId = e.target.value; renderVehicles(); refreshPreview(); });
    $('rt-clear').addEventListener('click', function () { st.selected = {}; renderOrders(); refreshPreview(); });
    $('rt-create').addEventListener('click', function () {
        var v = currentVehicle();
        run(async function () {
            var d = (await apiRequest('POST', '/courier/routes', { vehicle_id: v.id, order_ids: selectedIds() })).route;
            say('Route #' + d.id + ' created. Start it when you leave.');
            st.selected = {};
            await loadAll();
            document.dispatchEvent(new Event('routes:changed'));
            drawStops(d); renderRouteActions(d);
        });
    });

    document.addEventListener('fleet:order-assigned', loadAll);   // Miguel's offers
    function onShow() { if (window.location.hash === '#routes') { if (st.map) { st.map.invalidateSize(); } loadAll(); } }
    window.addEventListener('hashchange', onShow);

    initMap();
    loadAll();
    onShow();
})();
