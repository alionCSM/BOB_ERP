/*
 * Poti — il magazzino.
 *
 * Tre cose: il bottone uscita/rientro senza ricaricare la pagina, la
 * selezione dell'inventario iniziale, e lo storico di un mezzo.
 *
 * Niente onclick nell'HTML: la politica sui contenuti di BOB non esegue
 * il codice scritto dentro gli attributi, e non lo dice a nessuno — il
 * bottone sembra rotto e non si capisce perche'.
 */
(function () {
    'use strict';

    const pagina = document.querySelector('.mg-page');
    if (!pagina) return;

    const corpo  = document.getElementById('mg-corpo');
    const modale = document.getElementById('mg-modal');

    function esc(t) {
        const d = document.createElement('div');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    function scrivi(sel, valore) {
        const el = document.querySelector(sel);
        if (el) el.textContent = String(valore);
    }

    // ── Uscita / rientro ─────────────────────────────────────────────────
    //
    // Si manda e si rilegge il pezzo di pagina: la posizione di un mezzo
    // non si calcola qui. Il server sa che decide l'ultimo movimento, e
    // due conti paralleli prima o poi dicono cose diverse.
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form.classList || !form.classList.contains('mg-form')) return;

        e.preventDefault();
        const bottone = form.querySelector('button');
        if (bottone) bottone.disabled = true;

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) { return r.ok ? aggiorna() : location.reload(); })
            .catch(function () { location.reload(); });
    });

    /** Rilegge solo il corpo, poi ricalcola i conti in cima. */
    function aggiorna() {
        let url = location.pathname + location.search;
        url += (url.indexOf('?') === -1 ? '?' : '&') + 'frammento=1';

        return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                corpo.innerHTML = html;
                aggiornaConti();
            })
            .catch(function () { location.reload(); });
    }

    /**
     * I numeri in cima, ricontati sulle righe che si vedono.
     *
     * Si contano gli elementi veri e non si sommano le differenze: un
     * contatore che si incrementa da solo sbaglia alla prima richiesta
     * fallita e poi resta sbagliato per tutto il giorno.
     */
    function aggiornaConti() {
        const righe = corpo.querySelectorAll('.mg-r');
        if (!righe.length) return;

        // Con un filtro acceso i numeri direbbero quanto c'e' nel filtro,
        // non quanto c'e' in magazzino: si lasciano stare.
        if (location.search.indexOf('stato=') !== -1 || location.search.indexOf('q=') !== -1) {
            return;
        }

        const n = { dentro: 0, fuori: 0, sconosciuto: 0 };
        righe.forEach(function (r) {
            if (r.classList.contains('is-dentro')) n.dentro++;
            else if (r.classList.contains('is-fuori')) n.fuori++;
            else if (r.classList.contains('is-sconosciuto')) n.sconosciuto++;
        });

        scrivi('.mg-conto.is-dentro b', n.dentro);
        scrivi('.mg-conto.is-fuori b', n.fuori);
        scrivi('.mg-conto.is-boh b', n.sconosciuto);

        const boh = document.querySelector('.mg-conto.is-boh');
        if (boh) boh.classList.toggle('is-acceso', n.sconosciuto > 0);
    }

    // ── Inventario iniziale ──────────────────────────────────────────────
    document.addEventListener('change', function (e) {
        if (e.target.name === 'presenti[]') contaSelezionati();
    });

    function contaSelezionati() {
        scrivi('#mg-inv-n', document.querySelectorAll('input[name="presenti[]"]:checked').length);
    }

    // ── Lo storico ───────────────────────────────────────────────────────
    //
    // La finestra e' quella del modulo (ac-modal) e sta gia' nel
    // documento: si mostra e si riempie, non si costruisce. Una seconda
    // finestra scritta qui a mano diverrebbe diversa dalle altre al primo
    // ritocco.
    document.addEventListener('click', function (e) {
        if (e.target.id === 'mg-inv-tutti') {
            const caselle = document.querySelectorAll('input[name="presenti[]"]');
            // Alla seconda pressione toglie: un "seleziona tutto" senza il
            // contrario costringe a ricaricare per correggere un tocco.
            const tutte = Array.prototype.every.call(caselle, function (c) { return c.checked; });
            caselle.forEach(function (c) { c.checked = !tutte; });
            contaSelezionati();
            return;
        }

        if (e.target === modale || e.target.id === 'mg-modal-chiudi') {
            chiudi();
            return;
        }

        const b = e.target.closest ? e.target.closest('[data-mg-storia]') : null;
        if (b) apriStorico(b);
    });

    function apriStorico(b) {
        const riga = b.closest('tr');
        const nome = riga ? ((riga.querySelector('.mg-et') || {}).textContent || '').trim() : '';

        scrivi('#mg-modal-tit', 'Storico' + (nome ? ' · ' + nome : ''));
        riempi('<p class="ac-empty">Caricamento…</p>');
        modale.hidden = false;

        fetch('/noleggi/magazzino/storia?tipo=' + encodeURIComponent(b.dataset.mgStoria)
              + '&id=' + encodeURIComponent(b.dataset.mgId),
              { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                const righe = (d && d.righe) || [];
                if (!righe.length) {
                    riempi('<p class="ac-empty">Nessun movimento registrato.</p>');
                    return;
                }
                riempi(righe.map(function (m) {
                    const quando = String(m.quando || '').slice(0, 16).replace('T', ' ');
                    return '<div class="mg-mov is-' + esc(m.verso) + '">'
                         + '<span class="mg-mov-verso">'
                         + (m.verso === 'uscita' ? 'Uscita' : 'Rientro') + '</span>'
                         + '<span class="mg-mov-chi">' + esc(m.chi || '')
                         + (m.motivo && m.motivo !== 'noleggio' ? ' · ' + esc(m.motivo) : '')
                         + (m.note ? ' · ' + esc(m.note) : '') + '</span>'
                         + '<span class="mg-mov-q">' + esc(quando) + '</span>'
                         + '</div>';
                }).join(''));
            })
            .catch(function () {
                riempi('<p class="ac-empty">Impossibile caricare lo storico.</p>');
            });
    }

    function riempi(html) {
        const el = document.getElementById('mg-modal-corpo');
        if (el) el.innerHTML = html;
    }

    function chiudi() {
        if (modale) modale.hidden = true;
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') chiudi();
    });

    contaSelezionati();
}());
