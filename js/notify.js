// Aviso flutuante (pop-up) partilhado pelas páginas.
// Fica fixo no topo do ecrã, por isso vê-se onde quer que a pessoa esteja na página
// (antes, a mensagem aparecia no início da página e passava despercebida).
//
// Uso:  notify('Texto', 'ok')     -> confirmação (some sozinho ao fim de 6 s)
//       notify('Texto', 'error')  -> erro (fica 12 s ou até ser fechado)
(function () {
    'use strict';

    var host = null;

    function getHost() {
        if (host) { return host; }
        host = document.createElement('div');
        host.className = 'notify-host';
        host.id = 'notify-host';
        document.body.appendChild(host);
        return host;
    }

    window.notify = function (text, kind) {
        if (!text) { return; }
        var isError = kind === 'error' || kind === 'warn';

        var box = document.createElement('div');
        box.className = 'notify ' + (isError ? 'is-error' : 'is-ok');
        // Erros interrompem a leitura de quem usa leitor de ecrã; confirmações não.
        box.setAttribute('role', isError ? 'alert' : 'status');

        var msg = document.createElement('span');
        msg.className = 'notify-text';
        msg.textContent = text;

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'notify-close';
        close.setAttribute('aria-label', 'Dismiss message');
        close.textContent = '×';

        box.appendChild(msg);
        box.appendChild(close);

        var h = getHost();
        // No máximo 3 avisos ao mesmo tempo; o mais antigo sai.
        while (h.children.length >= 3) { h.removeChild(h.firstChild); }
        h.appendChild(box);

        var timer = setTimeout(remove, isError ? 12000 : 6000);
        function remove() { clearTimeout(timer); if (box.parentNode) { box.parentNode.removeChild(box); } }
        close.addEventListener('click', remove);
    };
})();
