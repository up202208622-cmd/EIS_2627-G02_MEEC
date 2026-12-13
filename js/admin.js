// ===== Admin page (Guilherme) – Sprint 2: ligada à API =====
//   GET  /admin/dashboard                     estatísticas (encomendas, estafetas, veículos, ganhos, RTO)
//   GET  /staff/accounts?role=staff&status=…  pedidos de staff (endpoints do Miguel; o admin pode)
//   POST /staff/accounts/{id}/approve|reject
//   GET  /admin/rates   PUT /admin/rates       tarifas (base, km, kg)
//   GET  /admin/export/{x}  POST /admin/import/{x}   CSV (users, staff, vehicles, orders)
//   GET/PUT /me                                perfil (formulário comum profile.js, do Gonçalo)
// Usa apiRequest()/requireRole() do users.js e as funções do validation.js.
// Tudo fica dentro desta função, para não chocar com os nomes dos ficheiros comuns.
(function () {
    'use strict';

    const session = requireRole('admin');   // sem sessão de admin volta ao login
    if (!session) { return; }

    const SECTIONS = ['dashboard', 'approvals', 'rates', 'data', 'profile'];
    const STATUS_ORDER = ['Pending', 'Initiated', 'In Progress', 'RTO', 'Completed', 'Cancelled'];
    const STATUS_CLASS = { 'Pending': 's-pending', 'Initiated': 's-initiated', 'In Progress': 's-progress',
                           'RTO': 's-rto', 'Completed': 's-completed', 'Cancelled': 's-cancelled' };
    const ENTITIES = {
        users:    { label: 'Users (clients and couriers)',
                    columns: 'name, username, email, phone, nif, role (client or courier), password; optional: employee_number (CRR-0000 for couriers), status (active or pending)' },
        staff:    { label: 'Staff',
                    columns: 'name, username, email, phone, nif, employee_number (STF-0000), password; optional: status (active or pending)' },
        vehicles: { label: 'Vehicles',
                    columns: 'courier_email, vehicle_type (Bike, Moto, Van, Truck), license_plate, model, insurance_expiry_date, inspection_expiry_date (YYYY-MM-DD); optional: approval_status (pending or approved)' },
        orders:   { label: 'Orders',
                    columns: 'client_email, origin_lat, origin_long, dest_lat, dest_long, declared_weight_kg, declared_vol_m3 (imported as Pending, not paid)' }
    };

    const $ = function (id) { return document.getElementById(id); };

    // ---------- Utilitários ----------
    function escapeHtml(text) {
        return String(text == null ? '' : text)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function initials(name) {
        const parts = String(name || '').trim().split(/\s+/);
        const first = parts[0] ? parts[0][0] : '';
        const last = parts.length > 1 ? parts[parts.length - 1][0] : '';
        return (first + last).toUpperCase() || '–';
    }
    function euros(value) {
        return Number(value || 0).toLocaleString('en-GB', { style: 'currency', currency: 'EUR' });
    }
    function formatDate(text) {
        if (!text) { return '–'; }
        const d = new Date(String(text).replace(' ', 'T'));
        return isNaN(d) ? text : d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    }
    function monthLabel(ym) {
        const d = new Date(ym + '-01T12:00:00');
        return isNaN(d) ? ym : d.toLocaleDateString('en-GB', { month: 'short', year: '2-digit' });
    }
    // Aceita "0,40" (teclado português) e "0.40".
    function toNumber(text) {
        const clean = String(text).trim().replace(',', '.');
        return clean === '' || isNaN(Number(clean)) ? NaN : Number(clean);
    }
    function round(n, d) {
        const f = Math.pow(10, d);
        return Math.round((n + Number.EPSILON) * f) / f;
    }

    let toastTimer;
    function showToast(message) {
        const toast = $('toast');
        toast.textContent = message;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.hidden = true; }, 3000);
    }
    function showStatus(el, message, type) {
        el.textContent = message;
        el.className = 'form-status ' + (type || '');
    }
    // Erro geral (ex.: sem servidor) no topo da página
    function pageError(error) {
        const box = $('page-alert');
        box.textContent = error.status === 0
            ? 'Could not reach the server. Open the site through XAMPP (http://localhost/…) and try again.'
            : error.message;
        box.hidden = false;
    }

    // ---------- Utilizador na barra lateral ----------
    function setUserName(name) {
        $('user-name').textContent = name;
        $('user-initials').textContent = initials(name);
    }
    setUserName(session.name || 'Administrator');

    // ---------- Navegação entre secções (pelo # do endereço) ----------
    const sideNav = $('side-nav');
    const sideToggle = $('side-toggle');
    const loaded = {};

    function showSection() {
        const wanted = window.location.hash.replace('#', '');
        const current = SECTIONS.indexOf(wanted) !== -1 ? wanted : 'dashboard';
        SECTIONS.forEach(function (id) { $(id).hidden = (id !== current); });
        document.querySelectorAll('[data-section]').forEach(function (link) {
            const active = link.dataset.section === current;
            link.classList.toggle('active', active);
            if (active) { link.setAttribute('aria-current', 'page'); } else { link.removeAttribute('aria-current'); }
        });
        sideNav.classList.remove('open');
        sideToggle.setAttribute('aria-expanded', 'false');

        // Cada secção vai buscar os dados à API a primeira vez que é aberta
        if (!loaded[current]) {
            loaded[current] = true;
            ({ dashboard: loadDashboard, approvals: loadStaff, rates: loadRates, data: initData, profile: initMyProfile })[current]();
        }
    }
    window.addEventListener('hashchange', showSection);
    sideToggle.addEventListener('click', function () {
        const open = sideNav.classList.toggle('open');
        sideToggle.setAttribute('aria-expanded', String(open));
    });

    // =====================================================================
    //  Dashboard
    // =====================================================================
    async function loadDashboard() {
        try {
            const d = await apiRequest('GET', '/admin/dashboard');
            renderDashboard(d);
        } catch (error) {
            $('kpi-grid').innerHTML = '<li class="kpi"><span class="kpi-label">Statistics unavailable.</span></li>';
            pageError(error);
        }
    }
    $('refresh-dashboard').addEventListener('click', loadDashboard);

    function renderDashboard(d) {
        $('updated-at').textContent = 'Updated ' + new Date(d.generated_at.replace(' ', 'T'))
            .toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

        const kpis = [
            { label: 'Registered clients', value: d.accounts.clients, note: '' },
            { label: 'Active couriers', value: d.accounts.couriers_active,
              note: d.accounts.couriers_pending ? d.accounts.couriers_pending + ' awaiting Staff approval' : '', warn: true },
            { label: 'Orders in transit', value: d.orders.in_transit, note: d.orders.pending + ' pending' },
            { label: 'Completed orders', value: d.orders.completed, note: 'of ' + d.orders.total + ' orders' }
        ];
        $('kpi-grid').innerHTML = kpis.map(function (k) {
            return '<li class="kpi"><span class="kpi-label">' + escapeHtml(k.label) + '</span>' +
                '<span class="kpi-value">' + Number(k.value).toLocaleString('en-GB') + '</span>' +
                '<span class="kpi-delta' + (k.warn && k.note ? ' warn' : '') + '">' + escapeHtml(k.note || ' ') + '</span></li>';
        }).join('');

        // Encomendas por estado (barra empilhada + legenda)
        const total = d.orders.total || 1;
        $('orders-total').textContent = d.orders.total + ' orders';
        $('status-stack').innerHTML = STATUS_ORDER.map(function (s) {
            const n = d.orders.by_status[s] || 0;
            return n ? '<span class="' + STATUS_CLASS[s] + '" style="width:' + (n / total * 100) + '%" title="' + s + ': ' + n + '"></span>' : '';
        }).join('');
        $('status-legend').innerHTML = STATUS_ORDER.map(function (s) {
            return '<li><i class="' + STATUS_CLASS[s] + '"></i>' + s + '<strong>' + (d.orders.by_status[s] || 0) + '</strong></li>';
        }).join('');

        // Ganhos por mês (últimos 6 meses com pagamentos)
        const gains = d.monthly_gains.slice(-6);
        barChart('gains-chart', 'gains-labels', gains.map(function (g) {
            return { label: monthLabel(g.month), value: g.gains, text: euros(g.gains) };
        }));
        $('gains-total').textContent = euros(d.revenue.total) + ' in total';

        // Encomendas por dia (sem encomendas na semana, mostra a mensagem em vez de barras a zero)
        const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        const weekHasOrders = d.orders_last_days.some(function (day) { return day.total > 0; });
        barChart('orders-chart', 'orders-labels', !weekHasOrders ? [] : d.orders_last_days.map(function (day, i, all) {
            const date = new Date(day.date + 'T12:00:00');
            return { label: i === all.length - 1 ? 'Today' : weekdays[date.getDay()], value: day.total, text: String(day.total), today: i === all.length - 1 };
        }));
        $('week-total').textContent = d.orders_last_days.reduce(function (a, x) { return a + x.total; }, 0) + ' orders';

        // Veículos por tipo
        const max = Math.max.apply(null, d.vehicles_by_type.map(function (v) { return v.total; }).concat([1]));
        $('fleet-bars').innerHTML = d.vehicles_by_type.map(function (v) {
            return '<li><span>' + escapeHtml(v.type) + '</span><div class="hbar-track"><div class="hbar-fill" style="width:' +
                (v.total / max * 100) + '%"></div></div><strong>' + v.total + '</strong></li>';
        }).join('');
        $('fleet-total').textContent = d.vehicles_by_type.reduce(function (a, v) { return a + v.total; }, 0) + ' vehicles';

        $('revenue').textContent = euros(d.revenue.total);
        $('avg-time').textContent = d.delivery.average_hours === null ? '–' : d.delivery.average_hours + ' h';
        $('rto-rate').textContent = d.rto.rate_percent + '%';
        $('rto-open').textContent = d.orders.on_hold;
    }

    function barChart(chartId, labelsId, bars) {
        const chart = $(chartId);
        if (bars.length === 0) {
            chart.innerHTML = '<p class="empty">No orders in this period.</p>';
            $(labelsId).innerHTML = '';
            return;
        }
        const max = Math.max.apply(null, bars.map(function (b) { return b.value; }).concat([1]));
        chart.innerHTML = bars.map(function (b) {
            return '<div class="bar-col"><div class="bar' + (b.today ? ' is-today' : '') + '" style="height:' +
                Math.max(b.value / max * 100, b.value > 0 ? 3 : 0) + '%"><span class="bar-value">' + escapeHtml(b.text) + '</span></div></div>';
        }).join('');
        $(labelsId).innerHTML = bars.map(function (b) { return '<span>' + escapeHtml(b.label) + '</span>'; }).join('');
    }

    // =====================================================================
    //  Aprovação de staff (endpoints do Miguel)
    // =====================================================================
    let staffAccounts = [];

    async function loadStaff() {
        try {
            const data = await apiRequest('GET', '/staff/accounts?role=staff&status=' + encodeURIComponent($('staff-filter').value));
            staffAccounts = data.accounts;
            renderStaff();
        } catch (error) {
            pageError(error);
        }
        updateBadge();
    }

    async function updateBadge() {
        try {
            const data = await apiRequest('GET', '/staff/accounts?role=staff&status=pending');
            const n = data.accounts.length;
            $('pending-badge').textContent = n;
            $('pending-badge').classList.toggle('is-zero', n === 0);
        } catch (error) { /* o badge fica como estava */ }
    }

    const STAFF_STATUS = {
        pending:  { text: 'Pending', cls: 'pill-pending' },
        active:   { text: 'Approved', cls: 'pill-ok' },
        rejected: { text: 'Rejected', cls: 'pill-no' }
    };

    function renderStaff() {
        $('staff-rows').innerHTML = staffAccounts.map(function (s) {
            const st = STAFF_STATUS[s.status] || { text: s.status, cls: '' };
            const pending = s.status === 'pending';
            return '<tr data-id="' + s.id + '"' + (pending ? '' : ' class="is-done"') + '>' +
                '<td><input type="checkbox" class="row-check" aria-label="Select ' + escapeHtml(s.name) + '"' + (pending ? '' : ' disabled') + '></td>' +
                '<td><strong>' + escapeHtml(s.name) + '</strong><span class="cell-sub">' + escapeHtml(s.email) + '</span></td>' +
                '<td>' + escapeHtml(s.employee_number || '–') + '</td>' +
                '<td>' + escapeHtml(s.nif || '–') + '</td>' +
                '<td>' + escapeHtml(s.phone || '–') + '</td>' +
                '<td>' + formatDate(s.created_at) + '</td>' +
                '<td><span class="pill ' + st.cls + '">' + st.text + '</span></td>' +
                '<td><div class="row-actions">' + (pending
                    ? '<button class="btn btn-primary btn-sm" type="button" data-action="approve">Approve</button>' +
                      '<button class="btn btn-danger btn-sm" type="button" data-action="reject">Reject</button>'
                    : '') + '</div></td></tr>';
        }).join('');
        $('no-staff').hidden = staffAccounts.length > 0;
        $('select-all').checked = false;
        $('select-all').disabled = !staffAccounts.some(function (s) { return s.status === 'pending'; });
        updateSelection();
    }

    function selectedIds() {
        return Array.from(document.querySelectorAll('.row-check:checked')).map(function (cb) {
            return Number(cb.closest('tr').dataset.id);
        });
    }
    function updateSelection() {
        const n = selectedIds().length;
        $('selected-count').textContent = n + ' selected';
        $('approve-selected').disabled = n === 0;
    }

    async function decide(ids, action) {
        let ok = 0;
        let lastError = null;
        for (const id of ids) {
            try {
                await apiRequest('POST', '/staff/accounts/' + id + '/' + action);
                ok++;
            } catch (error) {
                lastError = error;
            }
        }
        if (ok) {
            showToast(action === 'approve'
                ? (ok === 1 ? '1 staff account approved.' : ok + ' staff accounts approved.')
                : 'Request rejected.');
        }
        if (lastError) { showToast(lastError.message); }
        await loadStaff();
        loaded.dashboard = false;   // o dashboard volta a carregar quando for aberto
    }

    $('staff-filter').addEventListener('change', loadStaff);
    $('staff-rows').addEventListener('click', function (event) {
        const button = event.target.closest('button[data-action]');
        if (!button) { return; }
        button.disabled = true;
        decide([Number(button.closest('tr').dataset.id)], button.dataset.action);
    });
    $('staff-rows').addEventListener('change', function (event) {
        if (event.target.classList.contains('row-check')) { updateSelection(); }
    });
    $('select-all').addEventListener('change', function () {
        const checked = this.checked;
        document.querySelectorAll('.row-check:not(:disabled)').forEach(function (cb) { cb.checked = checked; });
        updateSelection();
    });
    $('approve-selected').addEventListener('click', function () {
        const ids = selectedIds();
        if (ids.length) {
            this.disabled = true;
            decide(ids, 'approve');
        }
    });

    // =====================================================================
    //  Tarifas
    // =====================================================================
    const ratesForm = $('rates-form');
    const rateInputs = { base_fee: $('base-fee'), rate_km: $('rate-km'), rate_kg: $('rate-kg') };
    let activeRates = null;
    clearErrorsOnInput(ratesForm);

    async function loadRates() {
        loadRtoDeadline();
        try {
            const data = await apiRequest('GET', '/admin/rates');
            showRates(data);
        } catch (error) {
            pageError(error);
        }
    }

    function showRates(data) {
        activeRates = data.current;
        fillRates();
        $('rates-history').innerHTML = data.history.map(function (r, i) {
            return '<tr' + (i === 0 ? ' class="is-active"' : '') + '><td>' + formatDate(r.updated_at) + (i === 0 ? ' <span class="pill pill-ok">Active</span>' : '') +
                '</td><td>' + euros(r.base_fee) + '</td><td>' + euros(r.rate_km) + '</td><td>' + euros(r.rate_kg) +
                '</td><td>' + escapeHtml(r.updated_by || '–') + '</td></tr>';
        }).join('');
    }

    function fillRates() {
        if (!activeRates) { return; }
        rateInputs.base_fee.value = activeRates.base_fee.toFixed(2);
        rateInputs.rate_km.value = activeRates.rate_km.toFixed(2);
        rateInputs.rate_kg.value = activeRates.rate_kg.toFixed(2);
        $('vol-factor').textContent = activeRates.volumetric_factor;
        Object.values(rateInputs).forEach(clearError);
        updateSimulation();
    }
    $('rates-reset').addEventListener('click', function () {
        fillRates();
        showStatus($('rates-status'), '', '');
    });

    function rateRule(value) {
        const n = toNumber(value);
        if (required(value)) { return required(value); }
        if (isNaN(n)) { return 'Use a number, e.g. 0.40.'; }
        if (n < 0 || n > 1000) { return 'Use a value between 0 and 1000 €.'; }
        return round(n, 2) === n ? '' : 'Use at most 2 decimal places (cents).';
    }

    ratesForm.addEventListener('submit', async function (event) {
        event.preventDefault();   // impede o envio "normal" do formulário
        const status = $('rates-status');
        showStatus(status, '', '');
        const ok = validate([
            [rateInputs.base_fee, rateRule],
            [rateInputs.rate_km, rateRule],
            [rateInputs.rate_kg, rateRule]
        ]);
        if (!ok) {
            showStatus(status, 'Please fix the highlighted fields.', 'error');
            return;
        }
        try {
            const data = await apiRequest('PUT', '/admin/rates', {
                base_fee: toNumber(rateInputs.base_fee.value),
                rate_km: toNumber(rateInputs.rate_km.value),
                rate_kg: toNumber(rateInputs.rate_kg.value)
            });
            showRates(data);
            showStatus(status, 'Rates saved. New orders use them from now on.', 'success');
            showToast('Pricing rates updated.');
        } catch (error) {
            if (!showServerFieldErrors(error.fields, { base_fee: 'base-fee', rate_km: 'rate-km', rate_kg: 'rate-kg' })) {
                showStatus(status, error.message, 'error');
            }
        }
    });

    // =====================================================================
    //  Prazo de pagamento do RTO
    // =====================================================================
    const rtoForm = $('rto-form');
    const rtoDays = $('rto-days');
    clearErrorsOnInput(rtoForm);

    async function loadRtoDeadline() {
        try {
            const data = await apiRequest('GET', '/admin/rto-deadline');
            rtoDays.value = String(data.days);
        } catch (error) {
            pageError(error);
        }
    }

    function rtoRule(value) {
        if (required(value)) { return required(value); }
        const n = toNumber(value);
        return Number.isInteger(n) && n >= 1 && n <= 365 ? '' : 'Use a whole number of days between 1 and 365.';
    }

    rtoForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        const status = $('rto-status');
        showStatus(status, '', '');
        if (!validate([[rtoDays, rtoRule]])) {
            showStatus(status, 'Please fix the highlighted field.', 'error');
            return;
        }
        try {
            const data = await apiRequest('PUT', '/admin/rto-deadline', { days: toNumber(rtoDays.value) });
            rtoDays.value = String(data.days);
            showStatus(status, 'Saved. Parcels on RTO hold for more than ' + data.days + ' days are returned to the origin.', 'success');
            showToast('RTO payment deadline updated.');
        } catch (error) {
            if (!showServerFieldErrors(error.fields, { days: 'rto-days' })) {
                showStatus(status, error.message, 'error');
            }
        }
    });

    // Simulador: mesma fórmula e arredondamentos do PricingService (servidor)
    function updateSimulation() {
        const rate = {
            base: toNumber(rateInputs.base_fee.value), km: toNumber(rateInputs.rate_km.value),
            kg: toNumber(rateInputs.rate_kg.value), factor: activeRates ? activeRates.volumetric_factor : 200
        };
        const km = round(toNumber($('sim-km').value), 2);
        const kg = round(toNumber($('sim-kg').value), 2);
        const m3 = round(toNumber($('sim-m3').value), 3);
        if ([rate.base, rate.km, rate.kg, km, kg, m3].some(function (n) { return isNaN(n) || n < 0; })) {
            $('sim-lines').innerHTML = '<div><dt>Fill in valid numbers</dt><dd>–</dd></div>';
            $('sim-total').textContent = '–';
            return;
        }
        const volumetric = round(m3 * rate.factor, 2);
        const chargeable = Math.max(kg, volumetric);
        const base = round(rate.base, 2);
        const distanceFee = round(km * rate.km, 2);
        const weightFee = round(chargeable * rate.kg, 2);
        $('sim-lines').innerHTML =
            '<div><dt>Base fee</dt><dd>' + euros(base) + '</dd></div>' +
            '<div><dt>Distance: ' + km + ' km × ' + euros(rate.km) + '</dt><dd>' + euros(distanceFee) + '</dd></div>' +
            '<div><dt>Weight: MAX(' + kg + ' kg, ' + m3 + ' m³ × ' + rate.factor + ' = ' + volumetric + ' kg) = ' + chargeable +
            ' kg × ' + euros(rate.kg) + '</dt><dd>' + euros(weightFee) + '</dd></div>';
        $('sim-total').textContent = euros(round(base + distanceFee + weightFee, 2));
    }
    ['sim-km', 'sim-kg', 'sim-m3'].forEach(function (id) { $(id).addEventListener('input', updateSimulation); });
    ratesForm.addEventListener('input', updateSimulation);

    // =====================================================================
    //  Dados CSV
    // =====================================================================
    function initData() {
        $('export-list').innerHTML = Object.keys(ENTITIES).map(function (key) {
            return '<li><span>' + ENTITIES[key].label + '</span>' +
                '<button class="btn btn-outline btn-sm" type="button" data-export="' + key + '">Download .csv</button></li>';
        }).join('');
        showColumns();
    }

    function showColumns() {
        $('import-columns').textContent = 'Columns: ' + ENTITIES[$('import-entity').value].columns + '.';
    }
    $('import-entity').addEventListener('change', function () {
        showColumns();
        resetImportMessages();
    });

    // Exportar: pede o ficheiro à API (com o cookie da sessão) e guarda-o
    $('export-list').addEventListener('click', async function (event) {
        const button = event.target.closest('button[data-export]');
        if (!button) { return; }
        button.disabled = true;
        try {
            const response = await fetch(API_BASE + '/admin/export/' + button.dataset.export, { credentials: 'same-origin' });
            if (!response.ok) {
                let message = 'Could not export the data.';
                try { message = (await response.json()).error.message; } catch (e) { /* resposta sem JSON */ }
                throw new Error(message);
            }
            const disposition = response.headers.get('Content-Disposition') || '';
            const match = disposition.match(/filename="([^"]+)"/);
            const blob = await response.blob();
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = match ? match[1] : button.dataset.export + '.csv';
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
            showToast('File downloaded.');
        } catch (error) {
            showToast(error.message === 'Failed to fetch' ? 'Could not reach the server.' : error.message);
        } finally {
            button.disabled = false;
        }
    });

    function resetImportMessages() {
        showStatus($('import-status'), '', '');
        $('import-errors-wrap').hidden = true;
        $('import-errors').innerHTML = '';
        clearError($('import-file'));
    }

    $('import-file').addEventListener('change', resetImportMessages);

    $('import-form').addEventListener('submit', async function (event) {
        event.preventDefault();
        resetImportMessages();
        const input = $('import-file');
        const file = input.files[0];
        if (!file) {
            showError(input, 'Choose a .csv file.');
            input.focus();
            return;
        }
        if (!/\.csv$/i.test(file.name)) {
            showError(input, 'The file must be a .csv (in Excel: Save as > CSV UTF-8).');
            return;
        }
        if (file.size > 1024 * 1024) {
            showError(input, 'The file is too large (maximum 1 MB).');
            return;
        }

        const entity = $('import-entity').value;
        const status = $('import-status');
        showStatus(status, 'Checking ' + file.name + '…', '');
        try {
            const text = await file.text();
            const result = await apiRequest('POST', '/admin/import/' + entity, { csv: text });
            showStatus(status, result.imported + (result.imported === 1 ? ' line' : ' lines') + ' imported into ' +
                ENTITIES[entity].label.toLowerCase() + '.', 'success');
            showToast('Import finished.');
            input.value = '';
            loaded.dashboard = false;
            if (entity === 'staff') { updateBadge(); }
        } catch (error) {
            if (error.fields && error.fields.rows) {
                showStatus(status, error.message, 'error');
                $('import-errors').innerHTML = error.fields.rows.map(function (r) {
                    return '<tr><td>' + r.line + '</td><td>' + escapeHtml(r.field) + '</td><td>' + escapeHtml(r.message) + '</td></tr>';
                }).join('');
                $('import-errors-wrap').hidden = false;
            } else if (error.fields && error.fields.file) {
                showError(input, error.fields.file);
                showStatus(status, 'Nothing was imported.', 'error');
            } else {
                showStatus(status, error.message, 'error');
            }
        }
    });

    // =====================================================================
    //  Perfil (formulário comum do profile.js: GET/PUT /me)
    // =====================================================================
    function initMyProfile() {
        initProfile({ root: $('profile-root'), prefix: 'pf', user: session, onSaved: setUserName });
    }

    // ---------- Arranque ----------
    showSection();
    updateBadge();
})();
