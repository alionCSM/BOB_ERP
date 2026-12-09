/*
 * Poti — il magazzino.
 *
 * Tre cose: il bottone esce/rientra senza ricaricare la pagina, la spunta
 * dell'inventario del giorno zero, e la storia di un oggetto.
 *
 * Niente onclick nell'HTML: la politica sui contenuti di BOB non permette
 * il codice scritto dentro gli attributi, e quello che c'e' scritto li'
 * non viene eseguito senza dire niente a nessuno — il bottone sembra rotto
 * e non si capisce perche'.
 */
(function () {
    'use strict';

    const pagina = document.querySelector('.mg-page');
    if (!pagina) return;

    const corpo = document.getElementById('mg-corpo');

    function esc(t) {
        const d = document.createElement('div');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    // ── Esce / rientra ───────────────────────────────────────────────────
    //
    // Si manda e si rilegge il pezzo di pagina: lo stato di un oggetto non
    // si calcola qui. Il server sa che l'ultimo movimento decide, e due
    // conti paralleli — uno nel browser e uno sul server — prima o poi
    // dicono cose diverse.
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

    /**
     * Rilegge solo il corpo.
     *
     * I conti in cima restano quelli del caricamento finche' non si
     * ricarica: scriverli a mano qui vorrebbe dire tenere due verita'
     * diverse sulla stessa pagina.
     */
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
     * Si contano gli elementi veri e non si sommano i delta: un contatore
     * che si incrementa da solo sbaglia alla prima richiesta fallita e poi
     * resta sbagliato per tutto il giorno.
     */
    function aggiornaConti() {
        const righe = corpo.querySelectorAll('.mg-riga');
        if (!righe.length) return;

        const n = { dentro: 0, fuori: 0, sconosciuto: 0 };
        righe.forEach(function (r) {
            if (r.classList.contains('is-dentro')) n.dentro++;
            else if (r.classList.contains('is-fuori')) n.fuori++;
            else if (r.classList.contains('is-sconosciuto')) n.sconosciuto++;
        });

        // Solo quando si vede tutto: con un filtro acceso i numeri
        // direbbero quanto c'e' nel filtro, non quanto c'e' in magazzino.
        if (location.search.indexOf('stato=') !== -1 || location.search.indexOf('q=') !== -1) {
            return;
        }
        scrivi('.mg-conto.is-dentro b', n.dentro);
        scrivi('.mg-conto.is-fuori b', n.fuori);
        scrivi('.mg-conto.is-boh b', n.sconosciuto);

        const boh = document.querySelector('.mg-conto.is-boh');
        if (boh) boh.classList.toggle('is-acceso', n.sconosciuto > 0);
    }

    function scrivi(sel, valore) {
        const el = document.querySelector(sel);
        if (el) el.textContent = String(valore);
    }

    // ── Il giorno zero ───────────────────────────────────────────────────
    document.addEventListener('change', function (e) {
        if (e.target.name === 'presenti[]') contaSpunte();
    });

    document.addEventListener('click', function (e) {
        if (e.target.id !== 'mg-inv-tutti') return;

        const caselle = document.querySelectorAll('input[name="presenti[]"]');
        // Il bottone fa tutte e due le cose: alla seconda pressione
        // toglie. Un "spunta tutto" senza il contrario costringe a
        // ricaricare la pagina per correggere un tocco sbagliato.
        const tutte = Array.prototype.every.call(caselle, function (c) { return c.checked; });
        caselle.forEach(function (c) { c.checked = !tutte; });
        contaSpunte();
    });

    function contaSpunte() {
        const n = document.querySelectorAll('input[name="presenti[]"]:checked').length;
        scrivi('#mg-inv-n', n);
    }

    // ── La storia ────────────────────────────────────────────────────────
    document.addEventListener('click', function (e) {
        const b = e.target.closest ? e.target.closest('[data-mg-storia]') : null;
        if (!b) return;

        const riga = b.closest('.mg-riga');
        const nome = riga ? (riga.querySelector('.mg-et') || {}).textContent : '';

        apri(nome || 'Storico', '<p class="mg-niente">Caricamento…</p>');

        fetch('/noleggi/magazzino/storia?tipo=' + encodeURIComponent(b.dataset.mgStoria)
              + '&id=' + encodeURIComponent(b.dataset.mgId),
              { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                const righe = (d && d.righe) || [];
                if (!righe.length) {
                    scriviFinestra('<p class="mg-niente">Nessun movimento registrato.</p>');
                    return;
                }
                scriviFinestra(righe.map(function (m) {
                    const quando = String(m.quando || '').slice(0, 16).replace('T', ' ');
                    return '<div class="mg-mov is-' + esc(m.verso) + '">'
                         + '<span class="mg-mov-verso">' + (m.verso === 'uscita' ? 'Uscita' : 'Rientro') + '</span>'
                         + '<span class="mg-mov-chi">' + esc(m.chi || '')
                         + (m.motivo && m.motivo !== 'noleggio' ? ' · ' + esc(m.motivo) : '')
                         + (m.note ? ' · ' + esc(m.note) : '') + '</span>'
                         + '<span class="mg-mov-q">' + esc(quando) + '</span>'
                         + '</div>';
                }).join(''));
            })
            .catch(function () {
                scriviFinestra('<p class="mg-niente">Impossibile caricare lo storico.</p>');
            });
    });

    let velo = null;

    function apri(titolo, dentro) {
        chiudi();
        velo = document.createElement('div');
        velo.className = 'mg-velo';
        velo.innerHTML =
            '<div class="mg-finestra" role="dialog" aria-modal="true">'
          + '<div class="mg-finestra-testa"><h3>' + esc(titolo) + '</h3>'
          + '<button type="button" class="mg-chiudi" aria-label="Chiudi">&times;</button></div>'
          + '<div class="mg-finestra-corpo">' + dentro + '</div></div>';
        document.body.appendChild(velo);

        velo.addEventListener('click', function (e) {
            // fuori dalla finestra, o sulla crocetta
            if (e.target === velo || e.target.classList.contains('mg-chiudi')) chiudi();
        });
    }

    function scriviFinestra(html) {
        if (!velo) return;
        velo.querySelector('.mg-finestra-corpo').innerHTML = html;
    }

    function chiudi() {
        if (velo) { velo.remove(); velo = null; }
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') chiudi();
    });

    contaSpunte();
}());
