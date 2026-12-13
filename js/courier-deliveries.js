// Courier page – "My deliveries" and "Completed orders" (WP2/WP5, Rafael).
// Uses apiRequest() from users.js and Leaflet (vendor/leaflet). Replaces the Sprint 1 sample data.
//   GET  /courier/routes                 my routes (to find the one in progress)
//   GET  /courier/routes/{id}            stops, vehicle, distance, one status per order
//   GET  /courier/routes/available       orders I accepted that are not in a route yet
//   POST /orders/{id}/epod  {code, pod}  confirms the delivery: the 6-digit code the client holds + the e-POD (signature or photo)
//   GET  /courier/orders/completed       history
// Needs in courier.html: <div id="deliveries-root"></div> and <div id="history-root"></div>.
(function () {
    'use strict';
    var root = document.getElementById('deliveries-root');
    var historyRoot = document.getElementById('history-root');
    if (!root) { return; }

    var PORTO = [41.1579, -8.6291];
    var st = { route: null, planned: 0, plannedList: [], waiting: 0, map: null, layer: null, busy: false, loaded: false };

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
    function $(id) { return document.getElementById(id); }
    function fmt(n, d) {
        return Number(n).toLocaleString('pt-PT', { minimumFractionDigits: d || 0, maximumFractionDigits: d === undefined ? 1 : d });
    }
    function euros(n) { return Number(n).toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' }); }
    function dateTime(iso) {
        if (!iso) { return '–'; }
        var d = new Date(String(iso).replace(' ', 'T'));
        if (isNaN(d.getTime())) { return String(iso); }
        return d.toLocaleDateString('en-GB') + ' ' + d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    }
    function say(text, kind) {
        var s = $('cd-status');
        s.textContent = text || '';
        s.className = 'rt-status' + (kind ? ' is-' + kind : '');
    }

    // ---------- Skeleton ----------
    root.innerHTML =
        '<div class="cd-grid">' +
        '<div class="cd-col">' +
        '<p class="rt-status" id="cd-status" role="status" aria-live="polite"></p>' +
        '<section class="panel" aria-labelledby="cd-active-title"><h2 id="cd-active-title">Route in progress</h2>' +
        '<div id="cd-active"><p class="empty">Loading…</p></div></section>' +
        '<section class="panel" aria-labelledby="cd-next-title"><h2 id="cd-next-title">Waiting for you</h2>' +
        '<div id="cd-next"></div></section>' +
        '</div>' +
        '<aside class="cd-side" aria-label="Route map"><section class="panel" aria-labelledby="cd-map-title"><h2 id="cd-map-title">Map</h2>' +
        '<div class="map-wrap"><div id="cd-map" class="map" role="group" aria-label="Map with the stops of the route in progress"></div>' +
        '<p class="map-note" id="cd-map-note" hidden>The map could not be loaded. Check your Internet connection.</p></div>' +
        '<p class="field-help" id="cd-map-caption">Start a route to see it here.</p></section></aside>' +
        '</div>';

    function initMap() {
        if (st.map || typeof L === 'undefined') {
            if (typeof L === 'undefined') { $('cd-map-note').hidden = false; }
            return;
        }
        st.map = L.map('cd-map').setView(PORTO, 12);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19, attribution: '&copy; OpenStreetMap'
        }).addTo(st.map);
        st.layer = L.layerGroup().addTo(st.map);
    }

    // ---------- Data ----------
    async function load() {
        try {
            var list = (await apiRequest('GET', '/courier/routes')).routes || [];
            var active = list.filter(function (r) { return r.status === 'in_progress'; })[0] || null;
            st.plannedList = list.filter(function (r) { return r.status === 'planned'; });
            st.planned = st.plannedList.length;
            st.waiting = ((await apiRequest('GET', '/courier/routes/available')).orders || []).length;
            st.route = active ? (await apiRequest('GET', '/courier/routes/' + active.id)).route : null;
            st.loaded = true;
        } catch (err) {
            say('Could not load your deliveries: ' + err.message, 'error');
            return;
        }
        render();
    }

    // ---------- Rendering ----------
    function stopLabel(s) { return (s.type === 'pickup' ? 'Pick up' : 'Deliver') + ' order #' + s.order_id; }

    function render() {
        renderActive();
        renderNext();
        drawMap();
    }

    function renderActive() {
        var box = $('cd-active');
        box.innerHTML = '';
        var r = st.route;
        if (!r) {
            box.appendChild(el('p', { class: 'empty', text: 'You have no route in progress.' }));
            return;
        }
        var orders = {};
        r.orders.forEach(function (o) { orders[o.id] = o; });
        var done = r.orders.filter(function (o) { return o.status === 'Completed'; }).length;

        box.appendChild(el('div', { class: 'cd-route-head' }, [
            el('strong', { text: 'Route #' + r.id }),
            el('span', { class: 'badge badge-in_progress', text: 'in progress' }),
            el('span', { class: 'cd-vehicle', text: r.vehicle.model + ' · ' + r.vehicle.license_plate })
        ]));

        var pct = r.orders.length ? Math.round((done / r.orders.length) * 100) : 0;
        box.appendChild(el('div', { class: 'cd-progress' }, [
            el('div', { class: 'rt-meter-head' }, [
                el('span', { id: 'cd-prog-l', text: 'Delivered' }),
                el('span', { class: 'rt-meter-text', text: done + ' of ' + r.orders.length + ' orders' })
            ]),
            el('div', { class: 'rt-track' }, [
                (function () {
                    var f = el('div', { class: 'rt-fill', role: 'progressbar', 'aria-labelledby': 'cd-prog-l', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(pct) });
                    f.style.width = pct + '%';
                    return f;
                })()
            ])
        ]));

        box.appendChild(el('dl', { class: 'rt-summary-box' }, [
            el('div', {}, [el('dt', { text: 'Distance' }), el('dd', { text: fmt(r.distance_km) + ' km' })]),
            el('div', {}, [el('dt', { text: 'Estimated time' }), el('dd', { text: fmt(r.duration_min, 0) + ' min' })])
        ]));

        var ol = el('ol', { class: 'cd-stops', 'aria-label': 'Stops of the route, in order' });
        r.stops.forEach(function (s) {
            var o = orders[s.order_id];
            var delivered = o && o.status === 'Completed';
            var li = el('li', { class: 'cd-stop cd-' + s.type + (delivered ? ' is-done' : '') });
            li.appendChild(el('div', { class: 'cd-stop-line' }, [
                el('span', { class: 'cd-stop-n', text: String(s.seq), 'aria-hidden': 'true' }),
                el('strong', { text: stopLabel(s) }),
                s.type === 'dropoff' && o ? el('span', { class: 'badge badge-' + (delivered ? 'completed' : (o.status === 'Cancelled' ? 'cancelled' : 'in_progress')), text: delivered ? 'delivered' : (o.status === 'Cancelled' ? 'returned to origin' : 'to deliver') }) : null
            ]));
            if (s.type === 'dropoff' && o && o.status === 'In Progress') { li.appendChild(deliveryForm(o)); }
            if (s.type === 'dropoff' && o && o.status === 'RTO') {
                li.appendChild(el('p', { class: 'field-help', text: 'On hold: the client has to pay the weight difference first.' }));
            }
            ol.appendChild(li);
        });
        box.appendChild(ol);
    }

    // ---------- e-POD (proof of delivery): signature drawn on screen, or a photo ----------
    var pods = {};   // order id -> widget currently on screen

    function podWidget(id) {
        var w = { drawn: false, photo: null, type: 'signature' };
        var box = el('fieldset', { class: 'cd-pod' });
        box.appendChild(el('legend', { text: 'Proof of delivery' }));

        var choice = el('div', { class: 'cd-pod-choice' });
        [['signature', 'Signature'], ['photo', 'Photo']].forEach(function (t, i) {
            var rid = id + '-type-' + t[0];
            var input = el('input', { type: 'radio', name: id + '-type', id: rid, value: t[0] });
            if (i === 0) { input.checked = true; }
            input.addEventListener('change', function () { w.type = t[0]; sync(); });
            choice.appendChild(el('label', { for: rid, class: 'cd-pod-opt' }, [input, el('span', { text: t[1] })]));
        });
        box.appendChild(choice);

        // signature
        var sig = el('div', { class: 'cd-pod-sig' });
        var canvas = el('canvas', { width: '480', height: '180', id: id + '-canvas', role: 'img', 'aria-label': 'Signature area. Draw the recipient signature with a finger or the mouse. Use the Photo option if you cannot draw.' });
        var ctx = canvas.getContext('2d');
        function paintBackground() { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height); ctx.lineWidth = 3; ctx.lineCap = 'round'; ctx.strokeStyle = '#111'; }
        paintBackground();
        var drawing = false;
        function pos(ev) {
            var r = canvas.getBoundingClientRect();
            return [(ev.clientX - r.left) * canvas.width / r.width, (ev.clientY - r.top) * canvas.height / r.height];
        }
        canvas.addEventListener('pointerdown', function (ev) {
            drawing = true; canvas.setPointerCapture(ev.pointerId);
            var p = pos(ev); ctx.beginPath(); ctx.moveTo(p[0], p[1]); ctx.lineTo(p[0] + 0.1, p[1] + 0.1); ctx.stroke(); w.drawn = true;
        });
        canvas.addEventListener('pointermove', function (ev) { if (!drawing) { return; } var p = pos(ev); ctx.lineTo(p[0], p[1]); ctx.stroke(); });
        ['pointerup', 'pointercancel'].forEach(function (n) { canvas.addEventListener(n, function () { drawing = false; }); });
        var clear = el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: 'Clear signature' });
        clear.addEventListener('click', function () { paintBackground(); w.drawn = false; });
        sig.appendChild(canvas);
        sig.appendChild(clear);
        box.appendChild(sig);

        // photo
        var photo = el('div', { class: 'cd-pod-photo', hidden: '' });
        var file = el('input', { type: 'file', accept: 'image/png,image/jpeg', id: id + '-file', 'aria-describedby': id + '-pod-error' });
        photo.appendChild(el('label', { for: id + '-file', text: 'Photo of the parcel at the door' }));
        photo.appendChild(file);
        file.addEventListener('change', function () {
            w.photo = null;
            if (file.files && file.files[0]) { shrink(file.files[0]).then(function (url) { w.photo = url; }).catch(function () { w.photo = null; }); }
        });
        box.appendChild(photo);

        box.appendChild(el('p', { class: 'field-error', id: id + '-pod-error', role: 'alert' }));

        function sync() { sig.hidden = w.type !== 'signature'; photo.hidden = w.type !== 'photo'; }
        sync();

        w.el = box;
        w.error = box.querySelector('#' + id + '-pod-error');
        w.value = function () {
            if (w.type === 'signature') {
                return w.drawn ? { type: 'signature', image: canvas.toDataURL('image/png') } : null;
            }
            return w.photo ? { type: 'photo', image: w.photo } : null;
        };
        return w;
    }

    // Resize the photo to at most 1280 px and re-encode as JPEG (keeps it well under the 1.5 MB limit).
    function shrink(file) {
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onerror = reject;
            reader.onload = function () {
                var img = new Image();
                img.onerror = reject;
                img.onload = function () {
                    var k = Math.min(1, 1280 / Math.max(img.width, img.height));
                    var c = document.createElement('canvas');
                    c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
                    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                    resolve(c.toDataURL('image/jpeg', 0.8));
                };
                img.src = reader.result;
            };
            reader.readAsDataURL(file);
        });
    }

    function deliveryForm(o) {
        var id = 'cd-code-' + o.id;
        var form = el('form', { class: 'cd-code', novalidate: '', 'data-order': String(o.id) });
        form.appendChild(el('label', { for: id, text: 'Delivery code from the client' }));
        var row = el('div', { class: 'cd-code-row' });
        row.appendChild(el('input', {
            type: 'text', id: id, inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: '6',
            pattern: '[0-9]{6}', 'aria-describedby': id + '-help ' + id + '-error', placeholder: '6 digits'
        }));
        row.appendChild(el('button', { class: 'btn btn-primary', type: 'submit', text: 'Confirm delivery' }));
        form.appendChild(row);
        pods[o.id] = podWidget(id);
        form.insertBefore(pods[o.id].el, form.firstChild);
        form.appendChild(el('p', { class: 'field-help', id: id + '-help', text: 'Ask the person receiving the parcel for the code. You never see it before.' }));
        form.appendChild(el('p', { class: 'field-error', id: id + '-error', role: 'alert' }));
        return form;
    }

    function renderNext() {
        var box = $('cd-next');
        box.innerHTML = '';
        var bits = [];
        if (st.waiting > 0) {
            bits.push(st.waiting + (st.waiting === 1 ? ' accepted order is' : ' accepted orders are') + ' waiting for a route.');
        }
        if (st.planned > 0) {
            bits.push(st.planned + (st.planned === 1 ? ' planned route is' : ' planned routes are') + ' ready to start.');
        }
        if (!bits.length) {
            box.appendChild(el('p', { class: 'empty', text: 'Nothing is waiting. New orders reach you as offers: accept them in the pop-up that appears on this page.' }));
            return;
        }
        bits.forEach(function (t) { box.appendChild(el('p', { text: t })); });
        st.plannedList.forEach(function (r) {
            var line = el('div', { class: 'cd-planned' });
            line.appendChild(el('span', { text: 'Route #' + r.id + ' · ' + r.orders_count + (r.orders_count === 1 ? ' order' : ' orders') }));
            var btn = el('button', { type: 'button', class: 'btn btn-primary', text: st.route ? 'Finish the current route first' : 'Start route #' + r.id });
            btn.disabled = !!st.route || st.busy;
            btn.addEventListener('click', function () { startRoute(r.id, btn); });
            line.appendChild(btn);
            box.appendChild(line);
        });
        box.appendChild(el('a', { class: 'btn btn-primary', href: '#routes', text: st.route ? 'Open the route planner' : 'Plan or start a route' }));
    }

    async function startRoute(id, btn) {
        if (st.busy) { return; }
        st.busy = true;
        btn.disabled = true;
        try {
            await apiRequest('POST', '/courier/routes/' + id + '/start');
            say('Route #' + id + ' started.');
            document.dispatchEvent(new Event('routes:changed'));
        } catch (err) {
            say('Could not start the route: ' + err.message, 'error');
        } finally {
            st.busy = false;
        }
        load();
    }

    function drawMap() {
        initMap();
        if (!st.map) { return; }
        st.layer.clearLayers();
        var cap = $('cd-map-caption');
        var r = st.route;
        if (!r || !r.stops.length) {
            cap.textContent = 'Start a route to see it here.';
            return;
        }
        var pts = [];
        r.stops.forEach(function (s) {
            var p = [s.lat, s.long];
            pts.push(p);
            L.marker(p, { icon: L.divIcon({ className: '', html: '<span class="rt-pin rt-pin-' + s.type + '">' + s.seq + '</span>', iconSize: [28, 28], iconAnchor: [14, 14] }) })
                .addTo(st.layer).bindPopup(stopLabel(s));
        });
        var line = (r.geometry && r.geometry.length) ? r.geometry : pts;
        L.polyline(line, { color: '#0b7a75', weight: 4, dashArray: r.source === 'estimate' ? '6 8' : null }).addTo(st.layer);
        st.map.invalidateSize();
        st.map.fitBounds(L.latLngBounds(line).pad(0.2));
        cap.textContent = r.source === 'estimate' ? 'Straight-line estimate (road routing unavailable).' : 'Road route from OpenStreetMap data.';
    }

    // ---------- Confirm a delivery ----------
    var ERRORS = {
        CODE_LOCKED: 'Too many wrong codes. Ask the Staff to unlock this delivery.',
        ALREADY_DELIVERED: 'This order was already delivered.',
        ORDER_NOT_STARTED: 'Start the route before delivering this order.',
        ORDER_NOT_DELIVERABLE: 'This order can no longer be delivered.'
    };

    document.addEventListener('submit', async function (e) {
        var form = e.target;
        if (!form.classList || !form.classList.contains('cd-code')) { return; }
        e.preventDefault();
        if (st.busy) { return; }
        var orderId = form.getAttribute('data-order');
        var input = form.querySelector('input[inputmode="numeric"]');
        var error = $(input.id + '-error');
        var code = input.value.trim();
        error.textContent = '';
        input.removeAttribute('aria-invalid');
        if (!/^\d{6}$/.test(code)) {
            error.textContent = 'The code has 6 digits.';
            input.setAttribute('aria-invalid', 'true');
            input.focus();
            return;
        }
        var widget = pods[orderId];
        var pod = widget ? widget.value() : null;
        if (widget) { widget.error.textContent = ''; }
        if (!pod) {
            widget.error.textContent = widget.type === 'signature' ? 'Ask the recipient to sign, or choose Photo.' : 'Choose a photo of the parcel at the door.';
            return;
        }
        st.busy = true;
        form.querySelector('button[type="submit"]').disabled = true;
        try {
            await apiRequest('POST', '/orders/' + orderId + '/epod', { code: code, pod: pod });
            say('Order #' + orderId + ' delivered.', 'ok');
            await load();
            if (historyRoot) { loadHistory(); }
            $('cd-status').setAttribute('tabindex', '-1');
            $('cd-status').focus();
        } catch (err) {
            if (err.fields && err.fields.pod && widget) {
                widget.error.textContent = err.fields.pod;
            } else {
                var msg = (err.fields && err.fields.code) || ERRORS[err.code] || err.message;
                error.textContent = msg;
                input.setAttribute('aria-invalid', 'true');
                input.focus();
            }
        } finally {
            st.busy = false;
            var btn = form.querySelector('button[type="submit"]');
            if (btn) { btn.disabled = false; }
        }
    });

    // ---------- History ----------
    async function loadHistory() {
        if (!historyRoot) { return; }
        var list;
        try {
            list = (await apiRequest('GET', '/courier/orders/completed')).orders || [];
        } catch (err) {
            historyRoot.innerHTML = '';
            historyRoot.appendChild(el('p', { class: 'field-error', role: 'alert', text: 'Could not load the history: ' + err.message }));
            return;
        }
        historyRoot.innerHTML = '';
        if (!list.length) {
            historyRoot.appendChild(el('p', { class: 'empty', text: 'You have not completed any orders yet.' }));
            return;
        }
        var table = el('table', {}, [el('caption', { class: 'visually-hidden', text: 'Orders you delivered, most recent first' })]);
        var head = el('tr');
        ['Order', 'Delivered', 'Distance', 'Weight', 'Order value'].forEach(function (h) { head.appendChild(el('th', { scope: 'col', text: h })); });
        table.appendChild(el('thead', {}, [head]));
        var body = el('tbody');
        list.forEach(function (o) {
            var tr = el('tr');
            tr.appendChild(el('th', { scope: 'row', text: '#' + o.id }));
            [dateTime(o.delivered_at), fmt(o.trip_km) + ' km', fmt(o.weight_kg) + ' kg', euros(o.price_total)].forEach(function (t) {
                tr.appendChild(el('td', { text: t }));
            });
            body.appendChild(tr);
        });
        table.appendChild(body);
        historyRoot.appendChild(el('div', { class: 'table-wrap' }, [table]));
    }

    // ---------- Refresh ----------
    function onSection() {
        var h = window.location.hash.replace('#', '') || 'deliveries';
        if (h === 'deliveries') {
            load();
            if (st.map) { setTimeout(function () { st.map.invalidateSize(); }, 50); }
        } else if (h === 'history') {
            loadHistory();
        }
    }
    window.addEventListener('hashchange', onSection);
    document.addEventListener('fleet:order-assigned', load);   // an offer was accepted (courier-fleet.js)
    document.addEventListener('routes:changed', load);         // the planner created, started or cancelled a route

    load();
    loadHistory();
})();
