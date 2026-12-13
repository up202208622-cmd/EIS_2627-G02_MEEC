// ===== Client page – WP4 "Orders on hold (RTO)" (Guilherme) =====
// Quando o estafeta pesa uma encomenda e ela pesa mais do que o declarado, a encomenda fica
// em RTO. Aqui o cliente vê a explicação e escolhe: pagar a diferença (a entrega continua)
// ou pedir a devolução à origem.
//   GET  /orders                      encomendas do cliente (João) -> as que estão em 'RTO'
//   GET  /orders/{id}/rto             explicação e valores
//   POST /orders/{id}/rto/pay         cria a cobrança 'rto_fee' (PaymentService do João)
//   POST /payments/{id}/verify|simulate   pagamento (João: MockGateway ou modo local)
//   POST /orders/{id}/rto/release     depois de pago, a entrega continua
//   POST /orders/{id}/rto/return      sem pagamento, volta à origem
// Precisa no client.html: <div id="rto-panel"></div>, css/reweigh.css e este script.
(function () {
    'use strict';
    var root = document.getElementById('rto-panel');
    if (!root || typeof apiRequest !== 'function') { return; }

    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function euros(n) { return Number(n).toLocaleString('en-GB', { style: 'currency', currency: 'EUR' }); }
    function kg(n) { return Number(n).toLocaleString('en-GB', { maximumFractionDigits: 2 }) + ' kg'; }

    root.innerHTML =
        '<section class="rto-box" aria-labelledby="rto-title" hidden id="rto-section">' +
        '<h2 id="rto-title">Orders on hold (RTO)</h2>' +
        '<p class="rw-status" id="rto-status" role="status" aria-live="polite"></p>' +
        '<ul class="rto-list" id="rto-list"></ul>' +
        '</section>' +
        '<dialog class="rto-dialog" id="rto-dialog" aria-labelledby="rto-dialog-title">' +
        '<h2 id="rto-dialog-title">Pay the difference</h2>' +
        '<p>Amount: <strong id="rto-dialog-amount"></strong></p>' +
        '<div id="rto-dialog-remote" hidden><p>Pay on the MockGateway page, then come back and check.</p>' +
        '<p><a class="btn btn-outline" id="rto-dialog-link" target="_blank" rel="noopener">Open payment page</a> ' +
        '<button class="btn btn-primary" type="button" id="rto-dialog-check">I have paid</button></p></div>' +
        '<div id="rto-dialog-local" hidden><p>Test mode (no MockGateway key): choose the result of the payment.</p>' +
        '<p><button class="btn btn-primary" type="button" data-rto-simulate="paid">Payment succeeds</button> ' +
        '<button class="btn btn-danger" type="button" data-rto-simulate="failed">Payment fails</button></p></div>' +
        '<p class="rw-status" id="rto-dialog-status" role="status" aria-live="polite"></p>' +
        '<p><button class="btn btn-ghost" type="button" id="rto-dialog-close">Close</button></p>' +
        '</dialog>';

    var section = document.getElementById('rto-section');
    var list = document.getElementById('rto-list');
    var status = document.getElementById('rto-status');
    var dialog = document.getElementById('rto-dialog');
    var dialogStatus = document.getElementById('rto-dialog-status');
    var current = null;   // { orderId, payment }

    function setStatus(el, text, type) {
        el.textContent = text;
        el.className = 'rw-status' + (type ? ' rw-' + type : '');
    }

    async function load() {
        try {
            var orders = await apiRequest('GET', '/orders');
            var held = orders.filter(function (o) { return o.status === 'RTO'; });
            var details = await Promise.all(held.map(function (o) {
                return apiRequest('GET', '/orders/' + o.id + '/rto').catch(function () { return null; });
            }));
            render(details.filter(Boolean));
        } catch (error) {
            if (error.status === 0) { setStatus(status, 'Could not reach the server.', 'error'); }
        }
    }

    // '2026-11-23 10:00:00' -> '23/11/2026 10:00'
    function dateOnly(value) {
        var p = String(value).slice(0, 10).split('-');
        return p[2] + '/' + p[1] + '/' + p[0] + ' ' + String(value).slice(11, 16);
    }

    function render(items) {
        section.hidden = items.length === 0;
        list.innerHTML = items.map(function (r) {
            var waiting = r.status === 'awaiting_payment';
            var returned = r.status === 'returned';
            return '<li class="rto-item">' +
                '<div class="rw-head"><strong>Order #' + r.order_id + '</strong><span class="rw-pill rw-pill-rto">' + (returned ? 'Returned to origin' : 'On hold') + '</span></div>' +
                (returned
                    ? '<p>The fee was not paid, so this parcel goes back to the origin. The first payment is not refunded.</p>'
                    : '<p>' + esc(r.explanation) + '</p>') +
                (waiting && r.deadline_at
                    ? '<p class="rto-deadline"><strong>Pay before ' + esc(dateOnly(r.deadline_at)) + '</strong> (' + r.deadline_days +
                      ' days after the weighing). After that the parcel returns to the origin and the first payment is not refunded.</p>'
                    : '') +
                '<dl class="rto-lines">' +
                '<div><dt>Declared weight</dt><dd>' + kg(r.declared_weight_kg) + '</dd></div>' +
                '<div><dt>Weight on the scale</dt><dd>' + kg(r.actual_weight_kg) + '</dd></div>' +
                '<div><dt>Extra weight fee</dt><dd>' + euros(r.extra_fee) + '</dd></div>' +
                '<div><dt>Distance fee (' + r.distance_km + ' km)</dt><dd>' + euros(r.return_fee) + '</dd></div>' +
                '<div class="rto-total"><dt>To pay</dt><dd>' + euros(r.total_due) + '</dd></div>' +
                '</dl>' +
                (waiting ? '<div class="rto-actions">' +
                    (r.paid
                        ? '<button class="btn btn-primary" type="button" data-rto-release="' + r.order_id + '">Payment received: continue delivery</button>'
                        : '<button class="btn btn-primary" type="button" data-rto-pay="' + r.order_id + '">Pay ' + euros(r.total_due) + '</button>' +
                          '<button class="btn btn-ghost" type="button" data-rto-return="' + r.order_id + '">Return it to the origin</button>') +
                    '</div>' : '') +
                '</li>';
        }).join('');
    }

    // ----- Pagar -----
    async function startPayment(orderId) {
        setStatus(status, '', '');
        var payment;
        try {
            payment = await apiRequest('POST', '/orders/' + orderId + '/rto/pay');
        } catch (error) {
            setStatus(status, error.message, 'error');
            return load();
        }
        current = { orderId: orderId, payment: payment };
        var remote = payment.mode === 'remote' && Boolean(payment.checkout_url);
        document.getElementById('rto-dialog-amount').textContent = euros(payment.amount);
        document.getElementById('rto-dialog-remote').hidden = !remote;
        document.getElementById('rto-dialog-local').hidden = remote;
        if (remote) {
            document.getElementById('rto-dialog-link').href = payment.checkout_url;
        }
        setStatus(dialogStatus, '', '');
        dialog.showModal();
    }

    async function afterPayment(result) {
        if (result.status === 'paid') {
            try {
                await apiRequest('POST', '/orders/' + current.orderId + '/rto/release');
                dialog.close();
                setStatus(status, 'Payment received. Order #' + current.orderId + ' is back on its way.', 'ok');
            } catch (error) {
                setStatus(dialogStatus, error.message, 'error');
            }
            load();
        } else if (result.status === 'failed') {
            setStatus(dialogStatus, 'The payment was declined. Close this window and try again.', 'error');
        } else {
            setStatus(dialogStatus, 'We have not received the payment yet.', '');
        }
    }

    document.getElementById('rto-dialog-check').addEventListener('click', async function () {
        try {
            afterPayment(await apiRequest('POST', '/payments/' + current.payment.payment_id + '/verify'));
        } catch (error) {
            setStatus(dialogStatus, error.message, 'error');
        }
    });
    dialog.querySelectorAll('[data-rto-simulate]').forEach(function (button) {
        button.addEventListener('click', async function () {
            try {
                afterPayment(await apiRequest('POST', '/payments/' + current.payment.payment_id + '/simulate',
                    { result: button.dataset.rtoSimulate }));
            } catch (error) {
                setStatus(dialogStatus, error.message, 'error');
            }
        });
    });
    document.getElementById('rto-dialog-close').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('close', load);

    // ----- Botões da lista -----
    list.addEventListener('click', async function (event) {
        var pay = event.target.closest('[data-rto-pay]');
        var release = event.target.closest('[data-rto-release]');
        var back = event.target.closest('[data-rto-return]');
        if (pay) {
            startPayment(Number(pay.dataset.rtoPay));
        } else if (release) {
            current = { orderId: Number(release.dataset.rtoRelease) };
            afterPayment({ status: 'paid' });
        } else if (back) {
            if (!window.confirm('Return order #' + back.dataset.rtoReturn + ' to the origin? It will not be delivered.')) { return; }
            try {
                await apiRequest('POST', '/orders/' + back.dataset.rtoReturn + '/rto/return');
                setStatus(status, 'Order #' + back.dataset.rtoReturn + ' will be returned to the origin.', 'ok');
            } catch (error) {
                setStatus(status, error.message, 'error');
            }
            load();
        }
    });

    load();
})();
