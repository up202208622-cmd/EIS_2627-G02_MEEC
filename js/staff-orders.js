// ===== Staff page – Encomendas, rotas e e-POD (dados reais da API) =====
// Usa:   GET /staff/overview            encomendas, rotas e lista de provas de entrega
//        GET /staff/orders/{id}/epod    a imagem da prova (assinatura ou foto)
// Está dentro de uma função (IIFE) para os nomes daqui não chocarem com os do staff.js.
// Usa do validation.js: byId; do users.js: apiRequest e API_BASE.

(function () {
const STATUS_LABEL = {
    'pending': 'Pending',
    'initiated': 'Initiated',
    'in-progress': 'In progress',
    'completed': 'Completed',
    'cancelled': 'Cancelled',
    'rto': 'On hold (RTO)'
};
// Estados da rota (a tabela routes tem outro conjunto de valores)
const ROUTE_STATUS = { planned: 'initiated', in_progress: 'in-progress', completed: 'completed' };
const POD_LABEL = { signature: 'Signature', photo: 'Photo' };

let DATA = { origin: { name: 'FEUP', lat: 41.178, long: -8.596 }, orders: [], routes: [], proofs: [] };

// ===== Utilitários =====
function escapeHtml(text) {
    return String(text == null ? '' : text)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// '2026-11-13 09:52:00' -> '13/11/2026, 09:52'
function formatDateTime(value) {
    if (!value) { return '–'; }
    const p = String(value).slice(0, 10).split('-');
    return p[2] + '/' + p[1] + '/' + p[0] + ', ' + String(value).slice(11, 16);
}

function orderKey(status) {
    return String(status).toLowerCase().replace(/\s+/g, '-');
}

function statusBadge(key) {
    return '<span class="status-badge status-' + key + '">' + (STATUS_LABEL[key] || key) + '</span>';
}

function toast(message) {
    const t = byId('toast');
    if (!t) { return; }
    t.textContent = message;
    t.hidden = false;
    setTimeout(function () { t.hidden = true; }, 4000);
}

// ===== Procurar nos dados =====
function findOrder(id) { return DATA.orders.find(function (o) { return o.id === id; }); }
function findRoute(id) { return DATA.routes.find(function (r) { return r.id === id; }); }
function findPod(orderId) { return DATA.proofs.find(function (p) { return p.order_id === orderId; }); }

// =====================================================
// ===== Encomendas e rotas
// =====================================================
let selectedRouteId = null;
let map = null;
let mapLayer = null;

function deliveredCount(route) {
    return route.orders.filter(function (id) { const o = findOrder(id); return o && o.status === 'Completed'; }).length;
}

function renderRouteList() {
    const active = DATA.routes.filter(function (r) { return r.status !== 'completed'; }).length;
    byId('routes-note').textContent = active + ' active';

    if (!DATA.routes.length) {
        byId('route-list').innerHTML = '<li class="empty">No routes yet.</li>';
        return;
    }
    byId('route-list').innerHTML = DATA.routes.map(function (r) {
        return '<li><button type="button" class="route-btn" data-route="' + r.id + '" aria-pressed="' + (r.id === selectedRouteId) + '">' +
            '<strong>Route ' + r.id + '</strong>' + statusBadge(ROUTE_STATUS[r.status]) +
            '<span class="cell-sub">' + escapeHtml(r.courier) + ' · ' + escapeHtml(r.vehicle.license_plate) + ' · ' +
                r.orders.length + (r.orders.length === 1 ? ' order' : ' orders') + '</span>' +
            '</button></li>';
    }).join('');
}

function renderRouteDetail() {
    const r = findRoute(selectedRouteId);
    if (!r) {
        byId('route-title').textContent = 'Route';
        byId('route-status').innerHTML = '';
        byId('route-meta').textContent = 'Select a route.';
        byId('route-stops').innerHTML = '';
        return;
    }
    byId('route-title').textContent = 'Route ' + r.id;
    byId('route-status').innerHTML = statusBadge(ROUTE_STATUS[r.status]);
    byId('route-meta').textContent = r.courier + ' · ' + r.vehicle.model + ' (' + r.vehicle.license_plate + ') · created ' +
        formatDateTime(r.created_at) + ' · ' + deliveredCount(r) + ' of ' + r.orders.length + ' delivered';

    byId('route-stops').innerHTML = r.orders.map(function (orderId, index) {
        const o = findOrder(orderId);
        if (!o) { return ''; }
        return '<li>' +
            '<span class="stop-num" aria-hidden="true">' + (index + 1) + '</span>' +
            '<div class="stop-main"><strong>#' + o.id + ' · ' + o.dest_lat.toFixed(4) + ', ' + o.dest_long.toFixed(4) + '</strong>' +
                '<span class="cell-sub">' + escapeHtml(o.client) + ' · ' + o.weight_kg + ' kg</span></div>' +
            statusBadge(orderKey(o.status)) +
            (findPod(o.id) ? '<button class="btn btn-ghost btn-sm" type="button" data-pod="' + o.id + '">View e-POD</button>' : '') +
            '</li>';
    }).join('');
}

// Mapa da rota: recolhas (P) e entregas numeradas, ligadas pela ordem da rota
function makePin(text, cls) {
    return L.divIcon({
        className: '',
        html: '<span class="stop-pin ' + cls + '">' + text + '</span>',
        iconSize: [28, 28],
        iconAnchor: [14, 14]
    });
}

function initMap() {
    if (typeof L === 'undefined') {   // o leaflet.js não carregou
        byId('map-note').hidden = false;
        return false;
    }
    map = L.map('route-map', { scrollWheelZoom: false }).setView([DATA.origin.lat, DATA.origin.long], 12);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);
    mapLayer = L.layerGroup().addTo(map);
    return true;
}

function showRouteOnMap(routeId) {
    if (!map && !initMap()) {
        return;
    }
    map.invalidateSize();
    mapLayer.clearLayers();
    const r = findRoute(routeId);
    if (!r || !r.orders.length) { return; }

    const orders = r.orders.map(findOrder).filter(Boolean);
    const points = [];
    orders.forEach(function (o) {
        const p = [o.origin_lat, o.origin_long];
        points.push(p);
        L.marker(p, { icon: makePin('P', 'pin-origin'), title: 'Pick up #' + o.id })
            .bindPopup('Pick up #' + o.id).addTo(mapLayer);
    });
    orders.forEach(function (o, index) {
        const p = [o.dest_lat, o.dest_long];
        points.push(p);
        L.marker(p, { icon: makePin(index + 1, 'pin-' + orderKey(o.status)), title: 'Deliver #' + o.id })
            .bindPopup('<strong>#' + o.id + '</strong><br>Deliver · ' + escapeHtml(o.client) + '<br>' + (STATUS_LABEL[orderKey(o.status)] || o.status))
            .addTo(mapLayer);
    });

    const line = L.polyline(points, { color: '#0b7a75', weight: 4, dashArray: '2 8', lineCap: 'round' }).addTo(mapLayer);
    map.fitBounds(line.getBounds(), { padding: [40, 40], maxZoom: 14 });
}

function selectRoute(routeId) {
    selectedRouteId = routeId;
    renderRouteList();
    renderRouteDetail();
    showRouteOnMap(routeId);
}

byId('route-list').addEventListener('click', function (event) {
    const btn = event.target.closest('[data-route]');
    if (btn) {
        selectRoute(Number(btn.dataset.route));
    }
});

// ===== Tabela de todas as encomendas =====
const orderSearch = byId('order-search');
const orderStatus = byId('order-status');

function renderOrders() {
    const number = orderSearch.value.trim().replace('#', '');
    const status = orderStatus.value;

    const list = DATA.orders.filter(function (o) {
        return (status === 'all' || orderKey(o.status) === status) &&
               (number === '' || String(o.id).includes(number));
    });

    byId('order-rows').innerHTML = list.map(function (o) {
        return '<tr>' +
            '<td><strong>#' + o.id + '</strong></td>' +
            '<td class="nowrap">' + escapeHtml(o.client) + '</td>' +
            '<td>' + o.dest_lat.toFixed(4) + ', ' + o.dest_long.toFixed(4) + '</td>' +
            '<td class="nowrap">' + o.weight_kg + ' kg</td>' +
            '<td>' + (o.route_id
                ? '<button class="btn btn-ghost btn-sm" type="button" data-goto-route="' + o.route_id + '">Route ' + o.route_id + '</button>'
                : '<span class="cell-sub">Not assigned</span>') + '</td>' +
            '<td>' + (o.courier ? escapeHtml(o.courier) : '<span class="cell-sub">–</span>') + '</td>' +
            '<td class="nowrap">' + formatDateTime(o.created_at) + '</td>' +
            '<td>' + statusBadge(orderKey(o.status)) + '</td>' +
            '<td class="nowrap">' + (findPod(o.id)
                ? '<button class="btn btn-ghost btn-sm" type="button" data-pod="' + o.id + '" aria-label="View e-POD of order #' + o.id + '">e-POD</button>'
                : '') +
                (o.code_locked
                    ? '<button class="btn btn-primary btn-sm" type="button" data-unlock="' + o.id + '" aria-label="Unlock the delivery code of order #' + o.id + '">Unlock code</button>'
                    : '') + '</td>' +
            '</tr>';
    }).join('');

    byId('no-orders').hidden = list.length > 0;
}

orderSearch.addEventListener('input', renderOrders);
orderStatus.addEventListener('change', renderOrders);

byId('order-rows').addEventListener('click', async function (event) {
    const unlock = event.target.closest('[data-unlock]');
    if (unlock) {
        const id = Number(unlock.dataset.unlock);
        unlock.disabled = true;
        try {
            await apiRequest('POST', '/staff/orders/' + id + '/unlock-code');
            toast('Order #' + id + ': delivery code unlocked. The courier can try again.');
            await load();
        } catch (err) {
            unlock.disabled = false;
            toast(err.message);
        }
        return;
    }
    const btn = event.target.closest('[data-goto-route]');
    if (btn) {
        selectRoute(Number(btn.dataset.gotoRoute));
        byId('routes').scrollIntoView({ behavior: 'smooth' });
    }
});

// =====================================================
// ===== Prova de entrega (e-POD)
// =====================================================
const podSearch = byId('pod-search');

function renderPods() {
    const number = podSearch.value.trim().replace('#', '');

    const list = DATA.proofs.filter(function (p) {
        return number === '' || String(p.order_id).includes(number);
    });

    byId('pod-rows').innerHTML = list.map(function (p) {
        const o = findOrder(p.order_id) || { id: p.order_id, client: '–', courier: null, route_id: null, dest_lat: 0, dest_long: 0 };
        return '<tr>' +
            '<td><strong>#' + o.id + '</strong><span class="cell-sub">' + o.dest_lat.toFixed(4) + ', ' + o.dest_long.toFixed(4) + '</span></td>' +
            '<td>' + escapeHtml(o.client) + '</td>' +
            '<td>' + escapeHtml(o.courier || '–') + (o.route_id ? '<span class="cell-sub">Route ' + o.route_id + '</span>' : '') + '</td>' +
            '<td><span class="pill pill-plain">Verified</span></td>' +
            '<td class="nowrap">' + formatDateTime(p.delivered_at) + '</td>' +
            '<td><span class="pill pill-plain">' + (POD_LABEL[p.type] || p.type) + '</span></td>' +
            '<td><div class="row-actions">' +
                '<button class="btn btn-primary btn-sm" type="button" data-pod="' + o.id + '">View e-POD</button>' +
            '</div></td>' +
            '</tr>';
    }).join('');

    byId('no-pods').hidden = list.length > 0;
}

podSearch.addEventListener('input', renderPods);

// ===== Janela "Proof of delivery" =====
const podDialog = byId('pod-dialog');

function openPod(orderId) {
    const o = findOrder(orderId);
    const p = findPod(orderId);
    if (!o || !p) { return; }
    const r = o.route_id ? findRoute(o.route_id) : null;

    byId('pod-title').textContent = 'Proof of delivery · Order #' + o.id;
    const figure = byId('pod-image');
    figure.innerHTML = '';
    const img = document.createElement('img');
    img.alt = (p.type === 'signature' ? 'Signature' : 'Photo') + ' collected at the delivery of order #' + o.id;
    img.className = 'pod-img';
    img.addEventListener('error', function () {
        figure.innerHTML = '<p class="empty">The image file is not available on the server.</p>';
    });
    img.src = API_BASE + '/staff/orders/' + o.id + '/epod';
    figure.appendChild(img);
    byId('pod-caption').textContent = p.type === 'signature'
        ? 'Signature drawn on the courier\'s screen'
        : 'Photo taken by the courier at the door';

    const details = [
        ['Order', '#' + o.id + ' · ' + o.client],
        ['Delivered at', formatDateTime(p.delivered_at)],
        ['Courier', (o.courier || '–') + (r ? ' · Route ' + r.id : '')],
        ['Vehicle', r ? r.vehicle.model + ' (' + r.vehicle.license_plate + ')' : '–'],
        ['Proof type', POD_LABEL[p.type] || p.type],
        ['Delivery code', 'Verified by the courier']
    ];
    byId('pod-details').innerHTML = details.map(function (row) {
        return '<div><dt>' + row[0] + '</dt><dd>' + escapeHtml(row[1]) + '</dd></div>';
    }).join('');

    podDialog.showModal();
}

byId('pod-close').addEventListener('click', function () {
    podDialog.close();
});

// Os botões "View e-POD" estão em três sítios: paragens da rota, tabela de encomendas e tabela e-POD
document.addEventListener('click', function (event) {
    const btn = event.target.closest('[data-pod]');
    if (btn) {
        openPod(Number(btn.dataset.pod));
    }
});

podDialog.addEventListener('click', function (event) {
    if (event.target === podDialog) {
        podDialog.close();
    }
});

// =====================================================
// ===== Dados
// =====================================================
async function load() {
    try {
        DATA = await apiRequest('GET', '/staff/overview');
    } catch (err) {
        toast('Could not load orders and routes: ' + err.message);
        return;
    }
    if (selectedRouteId === null || !findRoute(selectedRouteId)) {
        selectedRouteId = DATA.routes.length ? DATA.routes[0].id : null;
    }
    renderRouteList();
    renderRouteDetail();
    renderOrders();
    renderPods();
    if (selectedRouteId !== null && !byId('routes').hidden) { showRouteOnMap(selectedRouteId); }
}

// O staff.js chama isto quando a secção das rotas ou da e-POD fica visível:
// recarrega os dados (podem ter mudado) e redesenha o mapa (o Leaflet só calcula o tamanho com a secção à vista)
window.onRoutesSectionShown = async function () {
    await load();
    if (selectedRouteId !== null) { showRouteOnMap(selectedRouteId); }
};
window.onEpodSectionShown = load;

load();
})();
