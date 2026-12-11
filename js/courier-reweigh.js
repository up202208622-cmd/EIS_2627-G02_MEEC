// ===== Courier page – WP4 "Weigh parcels" (Guilherme) =====
// O estafeta pesa cada encomenda que tem consigo (estado Initiated ou In Progress).
// Se o peso real for maior do que o declarado, o servidor põe a encomenda em RTO:
// a entrega pára até o cliente pagar a diferença (ou pedir a devolução).
//   GET  /courier/parcels                  encomendas do estafeta
//   POST /courier/parcels/{id}/reweigh     { actual_weight_kg }
// Precisa no courier.html: <div id="reweigh-panel"></div>, css/reweigh.css e este script.
(function () {
    'use strict';
    var root = document.getElementById('reweigh-panel');
    if (!root || typeof apiRequest !== 'function') { return; }

    var RTO_TEXT = {
        awaiting_payment: 'On hold (RTO): waiting for the client to pay the difference. Do not deliver.',
        paid: 'The client paid the difference. Continue the delivery.',
        returned: 'The client refused the extra fee. Return the parcel to the origin.'
    };

    // Same colours as the status badges on the rest of the page: blue, amber, green, purple (RTO)
    function pillClass(status) {
        return { 'Initiated': 'initiated', 'In Progress': 'in-progress', 'Completed': 'completed', 'RTO': 'rto' }[status] || 'initiated';
    }
    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function kg(n) { return Number(n).toLocaleString('en-GB', { maximumFractionDigits: 2 }) + ' kg'; }
    function euros(n) { return Number(n).toLocaleString('en-GB', { style: 'currency', currency: 'EUR' }); }

    root.innerHTML =
        '<section class="panel rw-panel" aria-labelledby="rw-title">' +
        '<h2 id="rw-title">Weigh parcels</h2>' +
        '<p class="rw-intro">Weigh each parcel at pickup. If it is heavier than declared, the order is put on hold (RTO) until the client pays the difference.</p>' +
        '<p class="rw-status" id="rw-status" role="status" aria-live="polite"></p>' +
        '<ul class="rw-list" id="rw-list"></ul>' +
        '<p class="rw-empty" id="rw-empty" hidden>You have no parcels with you right now.</p>' +
        '</section>';

    var list = document.getElementById('rw-list');
    var status = document.getElementById('rw-status');

    function setStatus(text, type) {
        status.textContent = text;
        status.className = 'rw-status' + (type ? ' rw-' + type : '');
    }

    async function load() {
        try {
            var parcels = await apiRequest('GET', '/courier/parcels');
            render(parcels);
        } catch (error) {
            setStatus(error.status === 0 ? 'Could not reach the server.' : error.message, 'error');
        }
    }

    function render(parcels) {
        document.getElementById('rw-empty').hidden = parcels.length > 0;
        list.innerHTML = parcels.map(function (p) {
            var head = '<div class="rw-head"><strong>Order #' + p.order_id + '</strong>' +
                '<span class="rw-pill rw-pill-' + pillClass(p.status) + '">' + esc(p.status === 'RTO' ? 'On hold (RTO)' : p.status) + '</span></div>' +
                '<p class="rw-meta">Declared: ' + kg(p.declared_weight_kg) + ' · ' + p.declared_vol_m3 + ' m³' +
                (p.actual_weight_kg !== null ? ' · Weighed: <strong>' + kg(p.actual_weight_kg) + '</strong>' : '') + '</p>';

            if (!p.can_weigh) {
                return '<li class="rw-item rw-hold">' + head + '<p class="rw-note">' + esc(RTO_TEXT[p.rto_status] || '') + '</p></li>';
            }
            var fieldId = 'rw-weight-' + p.order_id;
            var settled = p.rto_status === 'paid';
            return '<li class="rw-item">' + head +
                (settled ? '<p class="rw-note rw-note-ok">' + esc(RTO_TEXT.paid) + '</p>' :
                '<form class="rw-form" data-order="' + p.order_id + '" novalidate>' +
                '<label for="' + fieldId + '">Weight on the scale (kg)</label>' +
                '<div class="rw-row"><input type="text" inputmode="decimal" id="' + fieldId + '" autocomplete="off" ' +
                'aria-describedby="' + fieldId + '-error" placeholder="e.g. ' + p.declared_weight_kg + '">' +
                '<button class="btn btn-primary" type="submit">Save weight</button></div>' +
                '<p class="field-error" id="' + fieldId + '-error"></p></form>') +
                '</li>';
        }).join('');
    }

    // Validação no browser (a mesma regra que o servidor volta a verificar)
    function weightError(text) {
        var clean = String(text).trim().replace(',', '.');
        if (clean === '') { return 'Enter the weight measured on the scale.'; }
        if (isNaN(Number(clean))) { return 'Use a number, e.g. 4.5.'; }
        var n = Number(clean);
        return n > 0 && n <= 1000 ? '' : 'The weight must be between 0 and 1000 kg.';
    }

    list.addEventListener('submit', async function (event) {
        var form = event.target.closest('.rw-form');
        if (!form) { return; }
        event.preventDefault();   // impede o envio "normal" do formulário
        var input = form.querySelector('input');
        var error = document.getElementById(input.id + '-error');
        var message = weightError(input.value);
        error.textContent = message;
        input.setAttribute('aria-invalid', message ? 'true' : 'false');
        if (message) {
            input.focus();
            return;
        }

        var button = form.querySelector('button');
        button.disabled = true;
        try {
            var result = await apiRequest('POST', '/courier/parcels/' + form.dataset.order + '/reweigh',
                { actual_weight_kg: Number(input.value.trim().replace(',', '.')) });
            if (result.rto) {
                setStatus('Order #' + result.order_id + ' is heavier than declared (' + kg(result.pricing.declared_weight_kg) +
                    ' → ' + kg(result.pricing.actual_weight_kg) + '). Stop the delivery: the client has to pay ' +
                    euros(result.pricing.total_due) + ' (RTO).', 'warn');
            } else {
                setStatus('Order #' + result.order_id + ': ' + result.message, 'ok');
            }
            await load();
        } catch (err) {
            button.disabled = false;
            if (err.fields && err.fields.actual_weight_kg) {
                error.textContent = err.fields.actual_weight_kg;
                input.setAttribute('aria-invalid', 'true');
            } else {
                setStatus(err.message, 'error');
                load();
            }
        }
    });

    list.addEventListener('input', function (event) {
        if (event.target.matches('.rw-form input')) {
            document.getElementById(event.target.id + '-error').textContent = '';
            event.target.removeAttribute('aria-invalid');
        }
    });

    // Novas encomendas aceites (despacho do Miguel) aparecem logo na lista
    document.addEventListener('fleet:order-assigned', load);
    load();
})();
