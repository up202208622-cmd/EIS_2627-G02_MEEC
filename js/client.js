/* Client page (Sprint 2): os dados vêm da API PHP.
   Produtos, encomendas, preço (PricingService) e pagamento com o MockGateway (WP1). */
"use strict";

const session = requireRole("client");   // sem sessão de cliente volta ao login (users.js)

const FEUP = [41.1780, -8.5980];

/* ---------- Dados (vêm da API) ---------- */
let products = [];
let orders = [];

const STATUS = {
    "Pending":     "Awaiting courier",
    "Initiated":   "Initiated",
    "In Progress": "In progress",
    "Completed":   "Completed",
    "Cancelled":   "Cancelled",
    "RTO":         "On hold (RTO)"
};
const BADGE = {
    "Pending": "pending", "Initiated": "initiated", "In Progress": "progress",
    "Completed": "completed", "Cancelled": "cancelled", "RTO": "rto"
};
const FLOW = ["Pending", "Initiated", "In Progress", "Completed"];
const STEP_LABELS = ["Pending", "Initiated", "In progress", "Completed"];

let editingProductId = null;   // produto a ser editado (null = a registar um novo)
let historyFilter = "all";

/* ---------- Helpers ---------- */
const $ = (id) => document.getElementById(id);

function esc(text) {
    const div = document.createElement("div");
    div.textContent = text;
    return div.innerHTML;
}

const fmt = (n, digits) => n.toLocaleString("en-GB", { maximumFractionDigits: digits });
const money = (n) => n.toLocaleString("en-GB", { style: "currency", currency: "EUR" });
const coord = (c) => `${c[0].toFixed(4)}, ${c[1].toFixed(4)}`;
const productById = (id) => products.find((p) => p.id === id);
const orderProducts = (o) => o.products
    .map((p) => (p.quantity > 1 ? `${p.description} ×${p.quantity}` : p.description))
    .join(", ") || "—";

function parseNumber(raw) {
    const value = raw.trim().replace(",", ".");
    return /^-?\d+(\.\d+)?$/.test(value) ? Number(value) : NaN;
}

function setError(input, errorEl, message) {
    errorEl.textContent = message;
    if (message) input.setAttribute("aria-invalid", "true");
    else input.removeAttribute("aria-invalid");
}

function showSummary(el, count) {
    el.hidden = count === 0;
    el.textContent = count === 1 ? "Fix 1 field before submitting." : `Fix ${count} fields before submitting.`;
}

/* O aviso geral desaparece assim que o utilizador começa a corrigir. */
$("order-form").addEventListener("input", () => { $("order-summary").hidden = true; });
$("product-form").addEventListener("input", () => { $("product-summary").hidden = true; });

let toastTimer;
function toast(message) {
    const el = $("toast");
    el.textContent = message;
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 5000);
}

/* ---------- Pedidos à API ---------- */
/* Os pedidos usam o apiRequest() do users.js (Gonçalo). Em erro lança um ApiError
   com .message (texto para o utilizador) e .fields (erros por campo da validação). */

/* Mostra os erros de validação do servidor ao lado de cada campo.
   fieldMap: nome do campo na API -> id do input na página. */
function showServerErrors(err, fieldMap, summaryEl) {
    let count = 0;
    Object.entries(err.fields || {}).forEach(([name, message]) => {
        const id = fieldMap[name];
        if (id === "picker") {
            $("picker-error").textContent = message;
            count++;
        } else if (id && $(id)) {
            setError($(id), $(`${id}-error`), message);
            count++;
        }
    });
    if (count) showSummary(summaryEl, count);
    else toast(err.message);
}

async function loadProducts() {
    products = await apiRequest("GET", "/products");
    renderProducts();
    renderPicker();
}

async function loadOrders() {
    orders = await apiRequest("GET", "/orders");
    renderOrders();
}

/* ---------- Section navigation ---------- */
let map;

function showView(name) {
    document.querySelectorAll(".view").forEach((v) => { v.hidden = v.id !== `view-${name}`; });
    document.querySelectorAll(".menu-item").forEach((b) => {
        if (b.dataset.view === name) b.setAttribute("aria-current", "page");
        else b.removeAttribute("aria-current");
    });
    $("search-box").classList.toggle("off", name !== "active" && name !== "history");
    if (name === "new-order" && map) map.invalidateSize();
    $("side-nav").classList.remove("open");
    $("side-toggle").setAttribute("aria-expanded", "false");
    window.scrollTo(0, 0);
}

document.querySelectorAll(".menu-item").forEach((b) => {
    b.addEventListener("click", () => showView(b.dataset.view));
});

/* ---------- Mapa Leaflet / OpenStreetMap ---------- */
const points = { origin: null, dest: null };
const markers = { origin: null, dest: null };
let activePoint = "origin";
let routeLine = null;
let feupMarker = null;

function setActivePoint(point) {
    activePoint = point;
    document.querySelectorAll(".seg").forEach((b) => b.classList.toggle("active", b.dataset.point === point));
}

function pinIcon(point) {
    return L.divIcon({
        className: "",
        html: `<div class="pin ${point}">${point === "origin" ? "O" : "D"}</div>`,
        iconSize: [30, 30],
        iconAnchor: [15, 15]
    });
}

function drawPoint(point, latLng) {
    points[point] = latLng;
    if (markers[point]) {
        map.removeLayer(markers[point]);
        markers[point] = null;
    }
    if (latLng) {
        markers[point] = L.marker(latLng, { icon: pinIcon(point) })
            .bindPopup(`${point === "origin" ? "Origin" : "Destination"}: ${coord(latLng)}`)
            .addTo(map);
    }

    const hasPoint = points.origin || points.dest;
    if (hasPoint && feupMarker) { map.removeLayer(feupMarker); feupMarker = null; }
    if (!hasPoint && !feupMarker) addFeupMarker();

    if (routeLine) { map.removeLayer(routeLine); routeLine = null; }
    if (points.origin && points.dest) {
        routeLine = L.polyline([points.origin, points.dest], { color: "#0b7a75", weight: 4, dashArray: "2 8", lineCap: "round" }).addTo(map);
        map.fitBounds(routeLine.getBounds(), { padding: [50, 50], maxZoom: 15 });
    }
    scheduleEstimate();
}

function addFeupMarker() {
    feupMarker = L.marker(FEUP).bindPopup("FEUP").addTo(map);
}

function initMap() {
    map = L.map("map").setView(FEUP, 14);
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution: "&copy; OpenStreetMap contributors"
    }).addTo(map);
    addFeupMarker();

    map.on("click", (e) => {
        const prefix = activePoint === "origin" ? "origin" : "dest";
        $(`${prefix}-lat`).value = e.latlng.lat.toFixed(6);
        $(`${prefix}-long`).value = e.latlng.lng.toFixed(6);
        validateCoordPair(prefix);
        if (activePoint === "origin") setActivePoint("dest");
    });
}

document.querySelectorAll(".seg").forEach((b) => {
    b.addEventListener("click", () => setActivePoint(b.dataset.point));
});

/* ---------- Coordinate validation ---------- */
function coordError(raw, kind) {
    if (!raw.trim()) return "This field is required.";
    const value = parseNumber(raw);
    if (Number.isNaN(value)) return "Enter a number (e.g. 41.1780).";
    const limit = kind === "lat" ? 90 : 180;
    if (Math.abs(value) > limit) return `Must be between -${limit} and ${limit}.`;
    return "";
}

/* Atualiza o marcador se o par for válido; devolve as coordenadas ou null. */
function readCoordPair(prefix) {
    const lat = $(`${prefix}-lat`).value;
    const long = $(`${prefix}-long`).value;
    if (coordError(lat, "lat") || coordError(long, "long")) return null;
    return [parseNumber(lat), parseNumber(long)];
}

function validateCoordPair(prefix) {
    let errors = 0;
    ["lat", "long"].forEach((kind) => {
        const input = $(`${prefix}-${kind}`);
        const message = coordError(input.value, kind);
        setError(input, $(`${prefix}-${kind}-error`), message);
        if (message) errors++;
    });
    drawPoint(prefix, readCoordPair(prefix));
    return errors;
}

/* Ao escrever: só limpa erros e move o marcador; o erro aparece ao sair do campo. */
["origin", "dest"].forEach((prefix) => {
    ["lat", "long"].forEach((kind) => {
        const input = $(`${prefix}-${kind}`);
        input.addEventListener("input", () => {
            setError(input, $(`${prefix}-${kind}-error`), "");
            drawPoint(prefix, readCoordPair(prefix));
        });
        input.addEventListener("blur", () => {
            if (input.value.trim()) setError(input, $(`${prefix}-${kind}-error`), coordError(input.value, kind));
        });
    });
});

/* ---------- Product selection in the order ---------- */
function renderPicker() {
    const checked = selectedIds();
    $("product-picker").innerHTML = products.length
        ? products.map((p) => `
            <label class="pick">
                <input type="checkbox" value="${p.id}" ${checked.includes(p.id) ? "checked" : ""}>
                <span>${esc(p.description)}<em class="tag">${esc(p.category)}</em></span>
                <small>${fmt(p.weight_kg, 2)} kg · ${fmt(p.volume_m3, 3)} m³</small>
            </label>`).join("")
        : `<p class="hint">You have no products yet. Register one in "My products".</p>`;
    updateTotals();
}

$("manage-products").addEventListener("click", () => showView("products"));

function selectedIds() {
    return [...document.querySelectorAll("#product-picker input:checked")]
        .map((c) => Number(c.value))
        .filter((id) => productById(id));
}

function updateTotals() {
    const chosen = selectedIds().map(productById);
    $("total-weight").textContent = `${fmt(chosen.reduce((s, p) => s + p.weight_kg, 0), 2)} kg`;
    $("total-volume").textContent = `${fmt(chosen.reduce((s, p) => s + p.volume_m3, 0), 3)} m³`;
    scheduleEstimate();
}

$("product-picker").addEventListener("change", () => {
    updateTotals();
    if (selectedIds().length) $("picker-error").textContent = "";
});

/* Corpo do pedido igual para estimar e para criar a encomenda. */
function orderBody(origin, dest, ids) {
    return {
        origin_lat: origin[0], origin_long: origin[1],
        dest_lat: dest[0], dest_long: dest[1],
        products: ids.map((id) => ({ id, quantity: 1 }))
    };
}

/* ---------- Preço estimado (calculado no servidor) ---------- */
let estimateTimer;
let estimateSeq = 0;   // só mostra a resposta do pedido mais recente

function scheduleEstimate() {
    clearTimeout(estimateTimer);
    estimateTimer = setTimeout(updateEstimate, 400);
}

async function updateEstimate() {
    const origin = readCoordPair("origin");
    const dest = readCoordPair("dest");
    const ids = selectedIds();
    const seq = ++estimateSeq;
    if (!origin || !dest || !ids.length || (origin[0] === dest[0] && origin[1] === dest[1])) {
        showEstimate(null, "Choose the origin, the destination and at least one product to see the price.");
        return;
    }
    showEstimate(null, "Calculating the price…");
    try {
        const estimate = await apiRequest("POST", "/orders/estimate", orderBody(origin, dest, ids));
        if (seq === estimateSeq) showEstimate(estimate);
    } catch (err) {
        if (seq === estimateSeq) showEstimate(null, err.message);
    }
}

function showEstimate(e, message) {
    $("estimate-lines").hidden = !e;
    $("estimate-hint").hidden = Boolean(e);
    if (!e) {
        $("estimate-hint").textContent = message;
        return;
    }
    const straight = e.distance_source === "straight_line" ? ", straight line" : "";
    const byVolume = e.chargeable_weight_kg > e.weight_kg ? " by volume" : "";
    $("est-base").textContent = money(e.base_fee);
    $("est-km").textContent = `(${fmt(e.distance_km, 2)} km${straight})`;
    $("est-distance").textContent = money(e.distance_fee);
    $("est-kg").textContent = `(${fmt(e.chargeable_weight_kg, 2)} kg${byVolume})`;
    $("est-weight").textContent = money(e.weight_fee);
    $("est-total").textContent = money(e.total);
}

/* ---------- Submit order ---------- */
const ORDER_FIELDS = {
    origin_lat: "origin-lat", origin_long: "origin-long",
    dest_lat: "dest-lat", dest_long: "dest-long", products: "picker"
};

$("order-form").addEventListener("submit", async (e) => {
    e.preventDefault();

    let errors = validateCoordPair("origin") + validateCoordPair("dest");

    if (!selectedIds().length) {
        $("picker-error").textContent = "Select at least one product.";
        errors++;
    }

    const origin = readCoordPair("origin");
    const dest = readCoordPair("dest");
    if (origin && dest && origin[0] === dest[0] && origin[1] === dest[1]) {
        setError($("dest-lat"), $("dest-lat-error"), "The destination must be different from the origin.");
        errors++;
    }

    showSummary($("order-summary"), errors);
    if (errors) {
        document.querySelector('#order-form [aria-invalid="true"]')?.focus();
        return;
    }

    const button = $("order-submit");
    button.disabled = true;
    try {
        const order = await apiRequest("POST", "/orders", orderBody(origin, dest, selectedIds()));
        e.target.reset();
        drawPoint("origin", null);
        drawPoint("dest", null);
        map.setView(FEUP, 14);
        setActivePoint("origin");
        await Promise.all([loadOrders(), loadProducts()]);
        showView("active");
        toast(`Order #${order.id} created. Pay it to send it to a courier.`);
        startPayment(order);
    } catch (err) {
        showServerErrors(err, ORDER_FIELDS, $("order-summary"));
    } finally {
        button.disabled = false;
    }
});

/* ---------- Produtos (registar, editar, remover) ---------- */
const PRODUCT_FIELDS = ["p-description", "p-category", "p-weight", "p-volume"];
const PRODUCT_API_FIELDS = {
    description: "p-description", category: "p-category", weight_kg: "p-weight", volume_m3: "p-volume"
};

function productError(id) {
    const value = $(id).value;
    if (!value.trim()) return id === "p-category" ? "Choose a category." : "This field is required.";
    if (id === "p-weight" || id === "p-volume") {
        const n = parseNumber(value);
        if (Number.isNaN(n)) return "Enter a number.";
        if (n <= 0) return "Must be greater than 0.";
    }
    return "";
}

PRODUCT_FIELDS.forEach((id) => {
    const clear = () => setError($(id), $(`${id}-error`), "");
    $(id).addEventListener("input", clear);
    $(id).addEventListener("change", clear);
});

function clearProductErrors() {
    PRODUCT_FIELDS.forEach((id) => setError($(id), $(`${id}-error`), ""));
    $("product-summary").hidden = true;
}

/* Passa o formulário para "editar" (com os dados do produto) ou de volta para "registar". */
function setProductMode(product) {
    editingProductId = product ? product.id : null;
    $("product-form").reset();
    clearProductErrors();
    if (product) {
        $("p-description").value = product.description;
        $("p-category").value = product.category;
        $("p-weight").value = String(product.weight_kg);
        $("p-volume").value = String(product.volume_m3);
    }
    $("product-form-title").textContent = product ? "Edit product" : "Register product";
    $("product-submit").textContent = product ? "Save changes" : "Register product";
    $("product-cancel").hidden = !product;
    renderProducts();
}

$("product-cancel").addEventListener("click", () => setProductMode(null));

$("product-form").addEventListener("submit", async (e) => {
    e.preventDefault();

    let errors = 0;
    PRODUCT_FIELDS.forEach((id) => {
        const message = productError(id);
        setError($(id), $(`${id}-error`), message);
        if (message) errors++;
    });

    showSummary($("product-summary"), errors);
    if (errors) {
        document.querySelector('#product-form [aria-invalid="true"]').focus();
        return;
    }

    const data = {
        description: $("p-description").value.trim(),
        category: $("p-category").value,
        weight_kg: parseNumber($("p-weight").value),
        volume_m3: parseNumber($("p-volume").value)
    };

    const button = $("product-submit");
    button.disabled = true;
    try {
        if (editingProductId !== null) {
            await apiRequest("PUT", `/products/${editingProductId}`, data);
            toast(`Product "${data.description}" updated.`);
        } else {
            await apiRequest("POST", "/products", data);
            toast(`Product "${data.description}" registered.`);
        }
        setProductMode(null);
        await Promise.all([loadProducts(), loadOrders()]);   // os nomes aparecem nas encomendas
    } catch (err) {
        showServerErrors(err, PRODUCT_API_FIELDS, $("product-summary"));
    } finally {
        button.disabled = false;
    }
});

function renderProducts() {
    $("count-products").textContent = products.length;
    $("product-rows").innerHTML = products.length
        ? products.map((p) => `
            <tr${p.id === editingProductId ? ' class="is-editing"' : ""}>
                <td>${esc(p.description)}</td>
                <td>${esc(p.category)}</td>
                <td class="num nowrap">${fmt(p.weight_kg, 2)} kg</td>
                <td class="num nowrap">${fmt(p.volume_m3, 3)} m³</td>
                <td class="nowrap" title="${esc(p.created_at)}">${new Date(p.created_at.replace(" ", "T")).toLocaleDateString("en-GB", { day: "numeric", month: "short" })}</td>
                <td class="num nowrap">
                    <button type="button" class="btn-edit" data-edit="${p.id}" aria-label="Edit ${esc(p.description)}">Edit</button>
                    <button type="button" class="btn-remove" data-id="${p.id}" aria-label="Remove ${esc(p.description)}">Remove</button>
                </td>
            </tr>`).join("")
        : `<tr><td colspan="6" class="empty">You have no registered products yet.</td></tr>`;
}

$("product-rows").addEventListener("click", async (e) => {
    const editBtn = e.target.closest(".btn-edit");
    if (editBtn) {
        setProductMode(productById(Number(editBtn.dataset.edit)));
        $("p-description").focus();
        return;
    }
    const button = e.target.closest(".btn-remove");
    if (!button) return;
    const id = Number(button.dataset.id);
    try {
        await apiRequest("DELETE", `/products/${id}`);   // o servidor recusa se o produto estiver numa encomenda
        if (id === editingProductId) setProductMode(null);
        await loadProducts();
        toast("Product removed.");
    } catch (err) {
        toast(err.message);
    }
});

/* ---------- Active orders and history ---------- */
function statusLabel(o) {
    return o.status === "Pending" && !o.paid ? "Awaiting payment" : (STATUS[o.status] || o.status);
}

function badgeClass(o) {
    return o.status === "Pending" && !o.paid ? "unpaid" : (BADGE[o.status] || "pending");
}

function paymentLabel(o) {
    if (o.paid) return "Paid";
    if (o.payment_status === "refunded") return "Refunded";
    if (o.status === "Cancelled") return "Not paid";
    if (o.payment_status === "failed") return "Payment declined";
    return "Waiting for payment";
}

function stepper(status) {
    const current = FLOW.indexOf(status);
    return `<ol class="progress-steps">${STEP_LABELS.map((label, i) => {
        const state = i < current ? "done" : i === current ? "now" : "";
        const aria = i === current ? ' aria-current="step"' : "";
        return `<li class="${state}"${aria}>${label}</li>`;
    }).join("")}</ol>`;
}

function renderOrders() {
    const term = $("search").value.trim().toLowerCase().replace("#", "");
    const matches = (o) => String(o.id).includes(term);

    const active = orders.filter((o) => o.active);
    const done = orders.filter((o) => !o.active);
    $("count-active").textContent = active.length;
    $("count-history").textContent = done.length;

    const activeShown = active.filter(matches);
    $("active-list").innerHTML = activeShown.length
        ? activeShown.map((o) => `
            <article class="card">
                <div class="order-head">
                    <h2>Order #${o.id}</h2>
                    <span class="badge ${badgeClass(o)}">${statusLabel(o)}</span>
                </div>
                <dl class="facts">
                    <div><dt>Origin</dt><dd>${coord(o.origin)}</dd></div>
                    <div><dt>Destination</dt><dd>${coord(o.dest)}</dd></div>
                    <div class="full"><dt>Products</dt><dd>${esc(orderProducts(o))}</dd></div>
                    <div><dt>Courier</dt><dd>${o.courier ? esc(o.courier) : "Unassigned"}</dd></div>
                    <div><dt>Vehicle</dt><dd>${o.vehicle ? esc(o.vehicle) : "Unassigned"}</dd></div>
                    <div><dt>Price</dt><dd>${money(o.price_total)}</dd></div>
                    <div><dt>Payment</dt><dd>${paymentLabel(o)}</dd></div>
                </dl>
                ${stepper(o.status)}
                ${o.courier && (o.status === "Initiated" || o.status === "In Progress") ? `
                <div class="order-actions">
                    <button type="button" class="btn btn-ghost" data-code="${o.id}">Download delivery code (.txt)</button>
                    <p class="hint">Give this code to the courier only when you receive the parcel.</p>
                </div>` : ""}
                ${o.status === "Pending" && !o.paid ? `
                <div class="order-actions">
                    <button type="button" class="btn btn-primary" data-pay="${o.id}">Pay ${money(o.price_total)}</button>
                    <button type="button" class="btn btn-ghost" data-cancel="${o.id}">Cancel order</button>
                </div>` : ""}
            </article>`).join("")
        : `<div class="card empty">${term ? "No active order with that number." : "You have no active orders."}</div>`;

    const doneShown = done.filter((o) => matches(o) && (historyFilter === "all" || BADGE[o.status] === historyFilter));
    $("history-rows").innerHTML = doneShown.length
        ? doneShown.map((o) => `
            <tr>
                <td class="nowrap"><strong>#${o.id}</strong></td>
                <td>${coord(o.origin)}</td>
                <td>${coord(o.dest)}</td>
                <td>${esc(orderProducts(o))}</td>
                <td class="nowrap">${o.courier ? esc(o.courier) : "—"}</td>
                <td class="nowrap">${o.vehicle ? esc(o.vehicle) : "—"}</td>
                <td class="nowrap">${new Date(o.created_at.replace(" ", "T")).toLocaleDateString("en-GB")}</td>
                <td class="num nowrap">${money(o.price_total)}</td>
                <td><span class="badge ${BADGE[o.status]}">${STATUS[o.status]}</span></td>
            </tr>`).join("")
        : `<tr><td colspan="9" class="empty">No orders to show.</td></tr>`;
}

$("search").addEventListener("input", renderOrders);

document.querySelectorAll(".chip").forEach((chip) => {
    chip.addEventListener("click", () => {
        historyFilter = chip.dataset.filter;
        document.querySelectorAll(".chip").forEach((c) => c.classList.toggle("active", c === chip));
        renderOrders();
    });
});

/* Botões dos cartões: pagar e cancelar. */
$("active-list").addEventListener("click", async (e) => {
    const payBtn = e.target.closest("[data-pay]");
    if (payBtn) {
        startPayment(orders.find((o) => o.id === Number(payBtn.dataset.pay)));
        return;
    }
    const codeBtn = e.target.closest("[data-code]");
    if (codeBtn) {
        downloadDeliveryCode(Number(codeBtn.dataset.code));
        return;
    }
    const cancelBtn = e.target.closest("[data-cancel]");
    if (!cancelBtn) return;
    const id = Number(cancelBtn.dataset.cancel);
    if (!window.confirm(`Cancel order #${id}?`)) return;
    try {
        await apiRequest("POST", `/orders/${id}/cancel`);
        await loadOrders();
        toast(`Order #${id} cancelled.`);
    } catch (err) {
        toast(err.message);
    }
});

/* WP5: descarrega o ficheiro .txt com o código de 6 dígitos (GET /orders/{id}/delivery-code).
   O código só existe depois de um estafeta aceitar a encomenda. */
async function downloadDeliveryCode(id) {
    try {
        const response = await fetch(`${API_BASE}/orders/${id}/delivery-code`, { credentials: "same-origin" });
        if (!response.ok) {
            let message = "Could not download the delivery code.";
            try { message = (await response.json()).error.message || message; } catch (_) { /* resposta sem JSON */ }
            throw new Error(message);
        }
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement("a");
        link.href = url;
        link.download = `delivery-code-order-${id}.txt`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
        toast(`Delivery code for order #${id} downloaded.`);
    } catch (err) {
        toast(err.message);
    }
}

/* ---------- WP1: pagamento com o MockGateway ---------- */
/* 1. POST /orders/{id}/pay cria o pagamento (o valor vem da BD, não da página).
   2. Modo remote: o cliente paga na página do MockGateway e esta página vai
      perguntando ao servidor (verify) até o pagamento estar pago ou recusado.
      Modo local: o cliente escolhe aqui o resultado (simulate). */
let payment = null;
let payPoll = null;

async function startPayment(order) {
    if (!order) return;
    try {
        payment = await apiRequest("POST", `/orders/${order.id}/pay`);
    } catch (err) {
        toast(err.message);
        return;
    }
    const remote = payment.mode === "remote" && Boolean(payment.checkout_url);
    $("pay-title").textContent = `Pay order #${order.id}`;
    $("pay-amount").textContent = money(payment.amount);
    $("pay-status").textContent = "";
    $("pay-remote").hidden = !remote;
    $("pay-local").hidden = remote;
    if (remote) {
        $("pay-link").href = payment.checkout_url;
        stopPolling();
        payPoll = setInterval(() => checkPayment(true), 4000);
    }
    $("pay-dialog").showModal();
}

function stopPolling() {
    clearInterval(payPoll);
    payPoll = null;
}

async function checkPayment(quiet) {
    if (!payment) return;
    try {
        handlePayment(await apiRequest("POST", `/payments/${payment.payment_id}/verify`), quiet);
    } catch (err) {
        if (!quiet) $("pay-status").textContent = err.message;
    }
}

function handlePayment(p, quiet) {
    if (p.status === "paid") {
        $("pay-dialog").close();
        toast(`Payment received. Order #${p.order_id} is now visible to couriers.`);
    } else if (p.status === "failed") {
        stopPolling();
        $("pay-status").textContent = "The payment was declined. Close this window and try again.";
        loadOrders();
    } else if (!quiet) {
        $("pay-status").textContent = "We have not received the payment yet.";
    }
}

$("pay-check").addEventListener("click", () => checkPayment(false));

document.querySelectorAll("[data-simulate]").forEach((button) => {
    button.addEventListener("click", async () => {
        try {
            handlePayment(await apiRequest("POST", `/payments/${payment.payment_id}/simulate`, { result: button.dataset.simulate }), false);
        } catch (err) {
            $("pay-status").textContent = err.message;
        }
    });
});

$("pay-close").addEventListener("click", () => $("pay-dialog").close());

/* Ao fechar (botão, Esc ou depois de pagar): pára de verificar e atualiza a lista. */
$("pay-dialog").addEventListener("close", () => {
    stopPolling();
    payment = null;
    loadOrders().catch((err) => toast(err.message));
});

/* ---------- Sidebar (small screens) and profile ---------- */
$("side-toggle").addEventListener("click", () => {
    const open = $("side-nav").classList.toggle("open");
    $("side-toggle").setAttribute("aria-expanded", String(open));
});

function setUserName(name) {
    $("user-name").textContent = name;
    $("user-initials").textContent = name.split(" ").map((w) => w.charAt(0)).slice(0, 2).join("").toUpperCase();
}

const me = Object.assign({}, findUser(session ? session.email : "client@demo.com") || DEMO_USERS[0]);
if (session) me.name = session.name;   // nome guardado na sessão (My profile)
setUserName(me.name);
initProfile({ root: $("profile-root"), prefix: "pf", user: me, onSaved: setUserName });

/* ---------- Start-up ---------- */
initMap();
showView("new-order");
Promise.all([loadProducts(), loadOrders()]).catch((err) => toast(err.message));
