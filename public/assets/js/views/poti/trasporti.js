/*
 * Poti — trasporti.
 *
 * Tre cose: spuntare dall'elenco di cosa manca e farne un viaggio,
 * aprire la modale, e segnare partito/arrivato senza ricaricare.
 *
 * La modale sta nel documento e non la costruisce il JavaScript: le
 * opzioni dei camion le scrive il server, che e' l'unico a sapere quali
 * sono di questa societa'.
 */
(function () {
    'use strict';

    const pagina = document.querySelector('.tr-page');
    if (!pagina) return;

    const corpo  = document.getElementById('tr-corpo');
    const modal  = document.getElementById('tr-modal');
    const form   = document.getElementById('tr-form');
    const errore = document.getElementById('tr-errore');
    const tipo   = document.getElementById('tr-tipo');

    let carico = [];

    function esc(t) {
        const d = document.createElement('div');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    // ── Cosa manca: spunte e conteggio ───────────────────────────────────
    function selezionati() {
        return Array.prototype.map.call(
            document.querySelectorAll('.tr-spunta:checked'),
            function (c) { return { valore: c.value, etichetta: c.dataset.trEt || c.value }; }
        );
    }

    function conta() {
        const n = selezionati().length;
        const b = document.getElementById('tr-sel');
        if (b) b.textContent = String(n);
        const bottone = document.getElementById('tr-crea');
        if (bottone) bottone.disabled = n === 0;
    }

    document.addEventListener('change', function (e) {
        if (e.target.classList && e.target.classList.contains('tr-spunta')) conta();
    });

    // ── Aprire e chiudere ────────────────────────────────────────────────
    document.addEventListener('click', function (e) {
        const b = e.target.closest ? e.target.closest('button') : null;
        if (!b) return;

        if (b.id === 'tr-nuovo')      apri([]);
        else if (b.id === 'tr-crea')  apri(selezionati());
        else if (b.hasAttribute('data-tr-chiudi')) chiudi();
        else if (b.classList.contains('tr-voce-via')) {
            carico.splice(Number(b.dataset.i), 1);
            disegna();
        }
    });

    modal.addEventListener('click', function (e) {
        if (e.target === modal) chiudi();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') chiudi();
    });

    function apri(voci) {
        carico = voci.slice();
        form.reset();
        errore.textContent = '';
        document.getElementById('tr-salva').disabled = false;
        mostraCampi();
        disegna();
        modal.hidden = false;
    }

    function chiudi() {
        modal.hidden = true;
    }

    // Nostro / esterno: a vista solo i campi che servono. Tenerli tutti
    // vuol dire farsi chiedere il costo del vettore per un viaggio fatto
    // col nostro camion.
    function mostraCampi() {
        const nostro = tipo.value === 'nostro';
        pagina.querySelectorAll('.tr-se-nostro').forEach(function (el) { el.hidden = !nostro; });
        pagina.querySelectorAll('.tr-se-esterno').forEach(function (el) { el.hidden = nostro; });
    }
    tipo.addEventListener('change', mostraCampi);

    /**
     * Il carico, con le caselle nascoste che poi vengono mandate.
     *
     * Si ridisegna da capo a ogni modifica invece di togliere il singolo
     * elemento: con gli indici che scalano, cancellare a mano la riga
     * giusta e' il posto dove si sbaglia.
     */
    function disegna() {
        const dove = document.getElementById('tr-carico');
        if (!carico.length) {
            dove.innerHTML = '<p class="tr-carico-vuoto">Nessun mezzo selezionato: '
                           + 'chiudere e spuntarlo nell\'elenco da programmare.</p>';
            return;
        }
        dove.innerHTML = carico.map(function (v, i) {
            return '<div class="tr-voce">'
                 + '<span>' + esc(v.etichetta) + '</span>'
                 + '<input type="hidden" name="carico[]" value="' + esc(v.valore) + '">'
                 + '<button type="button" class="tr-voce-via" data-i="' + i
                 + '" aria-label="Togli dal viaggio">&times;</button>'
                 + '</div>';
        }).join('');
    }

    // ── Salvare ──────────────────────────────────────────────────────────
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        errore.textContent = '';
        const salva = document.getElementById('tr-salva');
        salva.disabled = true;

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) { return r.json().catch(function () { return {}; }); })
            .then(function (d) {
                if (d && d.ok) { location.reload(); return; }
                // Il messaggio arriva dal server: la regola che ha
                // rifiutato sta li', e due copie della stessa regola
                // divergono.
                errore.textContent = (d && d.messaggio) || 'Non riuscito';
                salva.disabled = false;
            })
            .catch(function () {
                errore.textContent = 'Non riuscito';
                salva.disabled = false;
            });
    });

    // ── Partito / arrivato / annullato ───────────────────────────────────
    document.addEventListener('submit', function (e) {
        const f = e.target;
        if (!f.classList || !f.classList.contains('tr-form-segna')) return;

        e.preventDefault();
        f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });

        fetch(f.action, {
            method: 'POST',
            body: new FormData(f),
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) { return r.ok ? aggiorna() : location.reload(); })
            .catch(function () { location.reload(); });
    });

    /**
     * Rilegge il corpo dal server.
     *
     * Segnare una partenza cambia anche il magazzino e l'elenco di cosa
     * manca: disegnare il nuovo stato qui vorrebbe dire rifare nel
     * browser i conti che il server ha gia' fatto, e sbagliarne uno.
     */
    function aggiorna() {
        let url = location.pathname + location.search;
        url += (url.indexOf('?') === -1 ? '?' : '&') + 'frammento=1';

        return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.text(); })
            .then(function (html) { corpo.innerHTML = html; conta(); })
            .catch(function () { location.reload(); });
    }

    conta();
}());
