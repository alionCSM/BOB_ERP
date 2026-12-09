/*
 * Poti — il libro dei trasporti.
 *
 * Tre cose: spuntare dall'elenco di cosa manca e farne un viaggio,
 * aprire il modulo del viaggio, e segnare partito/arrivato senza
 * ricaricare la pagina.
 *
 * Il modulo non si costruisce qui: sta in un <template> scritto dal
 * server, perche' le opzioni di camion e autisti le sa solo lui — sono
 * quelle di questa societa', e scriverle nel JavaScript vorrebbe dire
 * averle anche per le altre.
 */
(function () {
    'use strict';

    const pagina = document.querySelector('.tr-page');
    if (!pagina) return;

    const corpo   = document.getElementById('tr-corpo');
    const modello = document.getElementById('tr-modulo');

    function esc(t) {
        const d = document.createElement('div');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    // ── Spuntare cosa manca ──────────────────────────────────────────────
    document.addEventListener('change', function (e) {
        if (e.target.classList && e.target.classList.contains('tr-manca-spunta')) {
            contaSelezionati();
        }
    });

    function selezionati() {
        return Array.prototype.map.call(
            document.querySelectorAll('.tr-manca-spunta:checked'),
            function (c) { return { valore: c.value, etichetta: c.dataset.trEt || c.value }; }
        );
    }

    function contaSelezionati() {
        const n = selezionati().length;
        const b = document.getElementById('tr-manca-sel');
        if (b) b.textContent = String(n);
        const bottone = document.getElementById('tr-manca-crea');
        if (bottone) bottone.disabled = n === 0;
    }

    // ── Aprire il modulo ─────────────────────────────────────────────────
    document.addEventListener('click', function (e) {
        if (e.target.id === 'tr-nuovo') {
            apri([]);
        } else if (e.target.id === 'tr-manca-crea'
                   || (e.target.closest && e.target.closest('#tr-manca-crea'))) {
            apri(selezionati());
        }
    });

    let velo = null;
    let carico = [];

    function apri(voci) {
        chiudi();
        carico = voci.slice();

        velo = document.createElement('div');
        velo.className = 'tr-velo';
        velo.appendChild(modello.content.cloneNode(true));
        document.body.appendChild(velo);

        disegnaCarico();

        // nostro / esterno: si mostrano solo i campi che servono. Tenerli
        // tutti a vista vuol dire farsi chiedere il costo del vettore per
        // un viaggio fatto col nostro camion.
        const tipo = velo.querySelector('.tr-tipo');
        tipo.addEventListener('change', function () {
            velo.querySelector('.tr-se-nostro').hidden  = tipo.value !== 'nostro';
            velo.querySelector('.tr-se-esterno').hidden = tipo.value !== 'esterno';
        });

        velo.addEventListener('click', function (e) {
            if (e.target === velo || e.target.classList.contains('tr-annulla')) chiudi();
            const via = e.target.closest ? e.target.closest('.tr-form-voce-via') : null;
            if (via) {
                carico.splice(Number(via.dataset.i), 1);
                disegnaCarico();
            }
        });

        velo.querySelector('.tr-form').addEventListener('submit', invia);
    }

    /**
     * Il carico, con le caselle nascoste che poi vengono mandate.
     *
     * Si ridisegna da capo a ogni modifica invece di togliere il singolo
     * elemento: con gli indici che scalano, cancellare a mano la riga
     * giusta e' il posto dove si sbaglia.
     */
    function disegnaCarico() {
        const dove = velo.querySelector('#tr-form-voci');
        if (!carico.length) {
            dove.innerHTML = '<p class="tr-form-vuoto">Nessun mezzo selezionato. '
                           + 'Chiudere e spuntarli nell\'elenco delle consegne e dei ritiri '
                           + 'da programmare.</p>';
            return;
        }
        dove.innerHTML = carico.map(function (v, i) {
            const verso = v.valore.split(':')[0];
            return '<div class="tr-form-voce">'
                 + '<b>' + (verso === 'consegna' ? 'Consegna' : 'Ritiro') + '</b>'
                 + '<span>' + esc(v.etichetta) + '</span>'
                 + '<input type="hidden" name="carico[]" value="' + esc(v.valore) + '">'
                 + '<button type="button" class="tr-form-voce-via" data-i="' + i
                 + '" aria-label="Togli dal viaggio">&times;</button>'
                 + '</div>';
        }).join('');
    }

    function invia(e) {
        e.preventDefault();
        const form = e.target;
        const errore = velo.querySelector('#tr-form-errore');
        errore.textContent = '';

        const salva = velo.querySelector('.tr-salva');
        salva.disabled = true;

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) { return r.json().catch(function () { return {}; }); })
            .then(function (d) {
                if (d && d.ok) {
                    location.reload();
                    return;
                }
                // Il messaggio arriva dal server e non si inventa qui: la
                // regola che ha rifiutato sta li', e due versioni della
                // stessa regola divergono.
                errore.textContent = (d && d.messaggio) || 'Non riuscito';
                salva.disabled = false;
            })
            .catch(function () {
                errore.textContent = 'Non riuscito';
                salva.disabled = false;
            });
    }

    function chiudi() {
        if (velo) { velo.remove(); velo = null; }
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') chiudi();
    });

    // ── Partito / arrivato ───────────────────────────────────────────────
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form.classList || !form.classList.contains('tr-form-segna')) return;

        e.preventDefault();
        const b = form.querySelector('button');
        if (b) b.disabled = true;

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) { return r.ok ? aggiorna() : location.reload(); })
            .catch(function () { location.reload(); });
    });

    /**
     * Rilegge il corpo.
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
            .then(function (html) {
                corpo.innerHTML = html;
                contaSelezionati();
            })
            .catch(function () { location.reload(); });
    }

    contaSelezionati();
}());
