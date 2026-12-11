// Courier page: session, menu, sections and profile. The data of each section comes from its own module:
// courier-deliveries.js (My deliveries, Completed orders), courier-routes.js, courier-fleet.js, courier-reweigh.js.
(function () {
    'use strict';

    var session = requireRole('courier');   // sem sessão de estafeta volta ao login (users.js)
    function $(id) { return document.getElementById(id); }

    // The mobile menu and the footer year are handled by js/nav.js.
    function setUserName(name) {
        $('user-name').textContent = name;
        $('user-initials').textContent = name.split(' ').map(function (w) { return w.charAt(0); }).slice(0, 2).join('').toUpperCase();
    }
    var me = Object.assign({}, findUser(session ? session.email : 'courier@demo.com') || findUser('courier@demo.com'));
    if (session) { me.name = session.name; }   // name saved in the session (My profile)
    setUserName(me.name);
    initProfile({
        root: $('profile-root'), prefix: 'pf', user: me, onSaved: setUserName,
        readonly: { label: 'Employee number', value: me.employeeNumber, hint: 'Given by the company; it cannot be changed here.' }
    });

    // ---------- Sections (chosen by the # in the address, like the Admin page) ----------
    var SECTIONS = ['deliveries', 'routes', 'vehicles', 'history', 'profile'];

    function showSection() {
        var wanted = window.location.hash.replace('#', '');
        var current = SECTIONS.indexOf(wanted) !== -1 ? wanted : 'deliveries';
        SECTIONS.forEach(function (id) { $(id).hidden = (id !== current); });
        Array.prototype.forEach.call(document.querySelectorAll('[data-section]'), function (link) {
            var active = link.getAttribute('data-section') === current;
            link.classList.toggle('active', active);
            if (active) { link.setAttribute('aria-current', 'page'); }
            else { link.removeAttribute('aria-current'); }
        });
        $('side-nav').classList.remove('open');
        $('side-toggle').setAttribute('aria-expanded', 'false');
        window.scrollTo(0, 0);
    }
    window.addEventListener('hashchange', showSection);

    $('side-toggle').addEventListener('click', function () {
        var open = $('side-nav').classList.toggle('open');
        $('side-toggle').setAttribute('aria-expanded', String(open));
    });
})();
