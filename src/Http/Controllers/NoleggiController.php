<?php

declare(strict_types=1);

use App\Http\Request;
use App\Http\Response;
use App\Repository\Poti\MacchinaRepository;
use App\Service\CurrentCompany;
use App\Service\Poti\Audit;
use App\Service\Poti\Giornata;
use App\Service\Poti\Tariffa;
use App\Service\Poti\VistaImpegni;

/**
 * Poti Noleggi — macchine (piattaforme, carrelli, telescopici, ...).
 *
 * Sezione distinta dalle autocarrate perche' qui un noleggio puo' contenere
 * piu' macchine, ognuna con il suo periodo e la sua tariffa, piu' un
 * trasporto unico in testata. Timeline e calendario sono gli stessi delle
 * autocarrate e arrivano da VistaImpegni, cosi' le due sezioni non
 * divergono su come si disegnano gli impegni.
 */
final class NoleggiController
{
    private const STATI_MACCHINA = ['attiva', 'manutenzione', 'dismessa'];
    private const STATI_NOLEGGIO = ['confermato', 'annullato'];
    private const PAGAMENTI      = ['da_pagare', 'pagata'];
    private const UNITA          = ['giorno', 'mese', 'tantum'];

    /** Quante schede per pagina nell'elenco noleggi e nell'elenco mezzi. */
    private const PER_PAGINA         = 25;
    private const MEZZI_PER_PAGINA   = 50;

    public function __construct(private \PDO $conn) {}

    // ── GET /noleggi — disponibilita' ────────────────────────────────────────

    public function index(Request $request): void
    {
        $this->assertAccess($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $dal = VistaImpegni::data($_GET['dal'] ?? '', date('Y-m-d'));
        $al  = VistaImpegni::data($_GET['al'] ?? '', date('Y-m-d', strtotime($dal . ' +29 days')));
        if ($al < $dal) {
            $al = $dal;
        }

        // ── Prima la domanda, poi i mezzi ────────────────────────────────
        // La pagina non parte piu' elencando il parco. Con centinaia di
        // mezzi quell'elenco non risponde a niente: chi arriva qui non
        // vuole sapere quali macchine esistono, vuole sapere cosa e' libero
        // nei giorni che ha in mente. Quindi si chiede prima il periodo, e
        // l'elenco compare solo dopo, gia' ridotto ai mezzi disponibili.
        $cercaDal = VistaImpegni::data($_GET['cerca_dal'] ?? '', '');
        $cercaAl  = VistaImpegni::data($_GET['cerca_al'] ?? '', '');
        if ($cercaDal && $cercaAl && $cercaAl < $cercaDal) {
            [$cercaDal, $cercaAl] = [$cercaAl, $cercaDal];   // date invertite
        }
        $ricercaAttiva = (bool)($cercaDal && $cercaAl);

        $tipo   = trim((string)($_GET['tipo'] ?? ''));
        $cerca  = trim((string)($_GET['q'] ?? ''));
        $stato  = in_array($_GET['stato'] ?? '', self::STATI_MACCHINA, true)
                  ? (string)$_GET['stato'] : '';
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));

        $macchine = [];
        $esito    = ['righe' => [], 'totale' => 0];

        if ($ricercaAttiva) {
            $esito = $repo->elencoMacchine($cid, [
                'q'         => $cerca,
                'tipo'      => $tipo,
                'stato'     => $stato,
                'liberiDal' => $cercaDal,
                'liberiAl'  => $cercaAl,
            ], $pagina, self::MEZZI_PER_PAGINA);
            $macchine = $esito['righe'];
        }

        // Il calendario invece guarda tutto il parco: e' il colpo d'occhio
        // sul periodo e ha senso solo con dentro tutti gli impegni. Non
        // costa come la vecchia griglia, perche' raggruppa per giorno
        // invece di disegnare una riga per mezzo.
        $impegni = $this->impegni($repo->righeNelPeriodo($cid, $dal, $al));

        Response::view('poti/noleggi/disponibilita.html.twig', $request, [
            'macchine'      => $macchine,
            'tipi'          => $repo->tipi($cid),
            'tipo'          => $tipo,
            'cerca'         => $cerca,
            'stato'         => $stato,
            'stati'         => self::STATI_MACCHINA,
            'calendario'    => VistaImpegni::calendario($dal, $al, $impegni),
            'dal'           => $dal,
            'al'            => $al,
            'cercaDal'      => $cercaDal,
            'cercaAl'       => $cercaAl,
            'ricercaAttiva' => $ricercaAttiva,
        ] + $this->paginazione($pagina, $esito['totale'], self::MEZZI_PER_PAGINA, [
            'q' => $cerca, 'tipo' => $tipo, 'stato' => $stato,
            'dal' => $dal, 'al' => $al,
            'cerca_dal' => $cercaDal, 'cerca_al' => $cercaAl,
        ]));
    }

    // ── GET /noleggi/elenco ──────────────────────────────────────────────────

    public function elenco(Request $request): void
    {
        $this->assertAccess($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $dal   = VistaImpegni::data($_GET['dal'] ?? '', date('Y-m-01'));
        $al    = VistaImpegni::data($_GET['al'] ?? '', date('Y-m-d', strtotime($dal . ' +2 months')));
        $cerca = trim((string)($_GET['q'] ?? ''));

        $filtri = [
            'dal'       => $dal,
            'al'        => $al,
            'q'         => $cerca,
            'stato'     => in_array($_GET['stato'] ?? '', self::STATI_NOLEGGIO, true)
                           ? (string)$_GET['stato'] : '',
            'pagamento' => in_array($_GET['pagamento'] ?? '', self::PAGAMENTI, true)
                           ? (string)$_GET['pagamento'] : '',
        ];

        $pagina = max(1, (int)($_GET['pagina'] ?? 1));
        $esito  = $repo->noleggi($cid, $filtri, $pagina, self::PER_PAGINA);

        Response::view('poti/noleggi/elenco.html.twig', $request, [
            'noleggi'    => $esito['righe'],
            'macchine'   => $repo->macchine($cid, true),
            'stati'      => self::STATI_NOLEGGIO,
            'pagamenti'  => self::PAGAMENTI,
            'utenteNome' => $this->nomeUtente($request),
            'assicPerc'  => Tariffa::ASSICURAZIONE_PERC,
            'fornitori'  => $repo->fornitori($cid),
            'dal'        => $dal,
            'al'         => $al,
            'cerca'      => $cerca,
            'filtri'     => $filtri,
            'salvato'    => isset($_GET['salvato']),
            'errore'     => $_GET['errore'] ?? null,
        ] + $this->paginazione($pagina, $esito['totale'], self::PER_PAGINA, [
            'q'         => $cerca,
            'dal'       => $dal,
            'al'        => $al,
            'stato'     => $filtri['stato'],
            'pagamento' => $filtri['pagamento'],
        ]));
    }

    // ── POST /noleggi/salva ──────────────────────────────────────────────────

    public function salva(Request $request): void
    {
        $this->assertAccess($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $id      = (int)($_POST['id'] ?? 0) ?: null;
        $cliente = trim((string)($_POST['cliente'] ?? ''));

        if ($cliente === '') {
            $this->tornaConErrore('Il cliente e\' obbligatorio');
        }

        $righe = $this->righeDalForm();
        if (!$righe) {
            $this->tornaConErrore('Serve almeno un mezzo con le sue date');
        }

        // Il doppio impegno si blocca qui, riga per riga: senza questo
        // controllo la stessa macchina finirebbe in due cantieri nello
        // stesso giorno. Si esclude il noleggio che si sta modificando,
        // altrimenti si accavallerebbe con se stesso.
        $stato = in_array($_POST['stato'] ?? '', self::STATI_NOLEGGIO, true)
            ? (string)$_POST['stato']
            : 'confermato';

        if ($stato !== 'annullato') {
            foreach ($righe as $r) {
                // le righe di sotto-noleggio si saltano: non possiamo
                // impegnare due volte una macchina che non e' nostra, e il
                // controllo su un id vuoto risponderebbe a caso
                if (empty($r['macchina_id'])) {
                    continue;
                }
                $scontri = $repo->sovrapposizioni($cid, (int)$r['macchina_id'],
                                                  $r['data_inizio'], $r['data_fine'], $id);
                if ($scontri) {
                    $m = $repo->macchina($cid, (int)$r['macchina_id']);
                    $this->tornaConErrore(sprintf(
                        '%s gia\' impegnato dal %s al %s per %s',
                        $m['matricola'] ?? 'Mezzo',
                        date('d/m/Y', strtotime($scontri[0]['data_inizio'])),
                        date('d/m/Y', strtotime($scontri[0]['data_fine'])),
                        $scontri[0]['cliente']
                    ));
                }
            }
        }

        // lo stato precedente si legge prima di scrivere: dopo non c'e' piu'
        $prima = $id ? $repo->noleggio($cid, $id) : null;

        // ── Assicurazione ────────────────────────────────────────────────
        // Percentuale sui soli mezzi: il trasporto non si assicura. Il conto
        // lo rifa' il server anche se il browser l'ha gia' mostrato, perche'
        // quello che arriva dal form e' solo una proposta.
        $assicurato = !empty($_POST['assicurazione']);
        $perc       = VistaImpegni::importo($_POST['assicurazione_perc'] ?? '');
        $perc       = $perc !== '' ? (float)$perc : Tariffa::ASSICURAZIONE_PERC;
        $perc       = max(0.0, min(100.0, $perc));

        $totaleMezzi   = Tariffa::totaleMezzi($righe);
        $importoAssic  = $assicurato ? Tariffa::assicurazione($totaleMezzi, $perc) : 0.0;

        $trasporto = VistaImpegni::importo($_POST['trasporto'] ?? '');
        $totale    = VistaImpegni::importo($_POST['totale'] ?? '');

        // Totale non compilato: si somma qui. Se e' stato scritto a mano si
        // lascia stare, e' una cifra concordata col cliente.
        if ($totale === '') {
            $totale = number_format(
                $totaleMezzi + ($trasporto !== '' ? (float)$trasporto : 0.0) + $importoAssic,
                2, '.', ''
            );
        }

        $nuovoId = $repo->salvaNoleggio($cid, $id, [
            'cliente'   => $cliente,
            'telefono'  => trim((string)($_POST['telefono'] ?? '')),
            'luogo'     => trim((string)($_POST['luogo'] ?? '')),
            'contratto' => trim((string)($_POST['contratto'] ?? '')),
            'contratto_firmato' => !empty($_POST['contratto_firmato']),
            'stato'     => $stato,
            'trasporto' => $trasporto,
            'totale'    => $totale,
            'assicurazione'         => $assicurato,
            'assicurazione_perc'    => $assicurato ? number_format($perc, 2, '.', '') : '',
            'assicurazione_importo' => $assicurato ? number_format($importoAssic, 2, '.', '') : '',
            'pagamento' => in_array($_POST['pagamento'] ?? '', self::PAGAMENTI, true)
                           ? (string)$_POST['pagamento'] : 'da_pagare',
            'note'      => trim((string)($_POST['note'] ?? '')),
        ], $righe, (int)$this->utente($request)->id);

        (new Audit($this->conn))->registra(
            $cid, 'noleggio', $nuovoId, $id ? 'modificato' : 'creato',
            $prima, $repo->noleggio($cid, $nuovoId),
            (int)$this->utente($request)->id, $cliente
        );

        Response::redirect('/noleggi/elenco?salvato=1');
    }

    // ── POST /noleggi/elimina ────────────────────────────────────────────────

    public function elimina(Request $request): void
    {
        $this->assertAccess($request);
        $id   = (int)($_POST['id'] ?? 0);
        $cid  = $this->companyId();
        $repo = new MacchinaRepository($this->conn);

        if ($id && ($prima = $repo->noleggio($cid, $id))) {
            $repo->eliminaNoleggio($cid, $id, (int)$this->utente($request)->id);

            // lo stato completo, righe comprese, finisce nel registro: e' da
            // li' che si rimette indietro un noleggio tolto per sbaglio
            (new Audit($this->conn))->registra(
                $cid, 'noleggio', $id, 'eliminato',
                $prima, null,
                (int)$this->utente($request)->id, (string)$prima['cliente']
            );
        }
        Response::redirect('/noleggi/elenco?salvato=1');
    }

    // ── POST /noleggi/ripristina ─────────────────────────────────────────────

    public function ripristina(Request $request): void
    {
        $this->assertAccess($request);
        $id   = (int)($_POST['id'] ?? 0);
        $cid  = $this->companyId();
        $repo = new MacchinaRepository($this->conn);

        if ($id) {
            $repo->ripristinaNoleggio($cid, $id);
            $dopo = $repo->noleggio($cid, $id);
            (new Audit($this->conn))->registra(
                $cid, 'noleggio', $id, 'ripristinato',
                null, $dopo,
                (int)$this->utente($request)->id, (string)($dopo['cliente'] ?? '')
            );
        }
        Response::redirect('/noleggi/registro?ripristinato=1');
    }

    // ── GET /noleggi/registro ────────────────────────────────────────────────

    public function registro(Request $request): void
    {
        $this->assertAccess($request);
        $audit  = new Audit($this->conn);
        $cid    = $this->companyId();
        $entita = ['macchina', 'noleggio'];

        $filtri = [
            'azione' => trim((string)($_GET['azione'] ?? '')),
            'utente' => (int)($_GET['utente'] ?? 0),
            'dal'    => VistaImpegni::data($_GET['dal'] ?? '', ''),
            'al'     => VistaImpegni::data($_GET['al'] ?? '', ''),
        ];

        $voci = $audit->voci($cid, $entita, $filtri);

        // conteggio per tipo di operazione: fatto qui perche' sommarlo nel
        // template richiederebbe un set dentro un ciclo, che in Twig non si
        // conserva da un giro all'altro
        $conteggi = ['creato' => 0, 'modificato' => 0, 'eliminato' => 0, 'ripristinato' => 0];
        foreach ($voci as $v) {
            if (isset($conteggi[$v['azione']])) {
                $conteggi[$v['azione']]++;
            }
        }

        Response::view('poti/registro.html.twig', $request, [
            'conteggi'     => $conteggi,
            'sezione'      => 'Mezzi sollevamento',
            'tornaA'       => '/noleggi/elenco',
            'urlRipristina'=> '/noleggi/ripristina',
            'voci'         => $voci,
            'utenti'       => $audit->utenti($cid, $entita),
            'filtri'       => $filtri,
            'ripristinato' => isset($_GET['ripristinato']),
        ]);
    }

    // ── GET /noleggi/occupate ────────────────────────────────────────────────
    // Macchine gia' impegnate nel periodo, per toglierle dall'elenco invece
    // di lasciarle scegliere e rifiutarle al salvataggio. E' un aiuto: il
    // controllo che vale resta quello al salvataggio.

    public function occupate(Request $request): void
    {
        $this->assertAccess($request);

        $dal = VistaImpegni::data($_GET['dal'] ?? '', '');
        $al  = VistaImpegni::data($_GET['al'] ?? '', '');

        if (!$dal || !$al || $al < $dal) {
            Response::json(['ok' => false, 'occupate' => []]);
        }

        Response::json([
            'ok'       => true,
            'occupate' => (new MacchinaRepository($this->conn))->occupateTra(
                $this->companyId(), $dal, $al, (int)($_GET['escludi'] ?? 0) ?: null
            ),
        ]);
    }

    // ── GET /noleggi/macchine ────────────────────────────────────────────────

    public function macchine(Request $request): void
    {
        $this->assertAccess($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $cerca  = trim((string)($_GET['q'] ?? ''));
        $tipo   = trim((string)($_GET['tipo'] ?? ''));
        $stato  = in_array($_GET['stato'] ?? '', self::STATI_MACCHINA, true)
                  ? (string)$_GET['stato'] : '';
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));

        $esito = $repo->elencoMacchine(
            $cid, ['q' => $cerca, 'tipo' => $tipo, 'stato' => $stato],
            $pagina, self::MEZZI_PER_PAGINA
        );

        Response::view('poti/noleggi/macchine.html.twig', $request, [
            'macchine' => $esito['righe'],
            'tipi'     => $repo->tipi($cid),
            'stati'    => self::STATI_MACCHINA,
            'cerca'    => $cerca,
            'tipo'     => $tipo,
            'stato'    => $stato,
            'salvato'  => isset($_GET['salvato']),
            'errore'   => $_GET['errore'] ?? null,
        ] + $this->paginazione($pagina, $esito['totale'], self::MEZZI_PER_PAGINA, [
            'q' => $cerca, 'tipo' => $tipo, 'stato' => $stato,
        ]));
    }

    // ── POST /noleggi/macchine/salva ─────────────────────────────────────────

    public function salvaMacchina(Request $request): void
    {
        $this->assertAccess($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $id        = (int)($_POST['id'] ?? 0) ?: null;
        $matricola = strtoupper(trim((string)($_POST['matricola'] ?? '')));
        $tipo      = trim((string)($_POST['tipo'] ?? ''));
        $numero    = strtoupper(trim((string)($_POST['numero'] ?? '')));

        if ($matricola === '' || $tipo === '') {
            Response::redirect('/noleggi/macchine?errore=' . urlencode('Tipo e matricola sono obbligatori'));
        }
        if ($repo->matricolaInUso($cid, $matricola, $id)) {
            Response::redirect('/noleggi/macchine?errore=' . urlencode("La matricola {$matricola} esiste gia'"));
        }

        // Due macchine con lo stesso adesivo sarebbero indistinguibili in
        // cantiere: chi legge il numero non ha modo di sapere quale delle due
        // ha davanti. Si dice anche su quale sta gia', altrimenti tocca
        // cercarla a mano.
        if ($altra = $repo->numeroInUso($cid, $numero, $id)) {
            Response::redirect('/noleggi/macchine?errore=' . urlencode(
                "Il numero {$numero} e' gia' sulla macchina {$altra}"
            ));
        }

        $stato = in_array($_POST['stato'] ?? '', self::STATI_MACCHINA, true)
            ? (string)$_POST['stato'] : 'attiva';

        $prima = $id ? $repo->macchina($cid, $id) : null;

        $nuovoId = $repo->salvaMacchina($cid, $id, [
            'tipo'          => $tipo,
            'numero'        => $numero,
            'matricola'     => $matricola,
            'modello'       => trim((string)($_POST['modello'] ?? '')),
            'altezza_max_m' => VistaImpegni::importo($_POST['altezza_max_m'] ?? ''),
            'portata_kg'    => trim((string)($_POST['portata_kg'] ?? '')),
            'note'          => trim((string)($_POST['note'] ?? '')),
            'stato'         => $stato,
        ]);

        (new Audit($this->conn))->registra(
            $cid, 'macchina', $nuovoId, $id ? 'modificato' : 'creato',
            $prima, $repo->macchina($cid, $nuovoId),
            (int)$this->utente($request)->id,
            $numero !== '' ? $numero . ' — ' . $matricola : $matricola
        );

        Response::redirect('/noleggi/macchine?salvato=1');
    }

    // ── Supporto ─────────────────────────────────────────────────────────────

    /**
     * Righe del noleggio inviate dal form.
     *
     * Le righe senza macchina o senza date si scartano invece di far fallire
     * tutto: nel form ne resta sempre qualcuna vuota in fondo.
     *
     * @return array<int, array<string, string>>
     */
    private function righeDalForm(): array
    {
        $macchine = (array)($_POST['riga_macchina'] ?? []);
        $out      = [];

        foreach ($macchine as $i => $macchinaId) {
            $macchinaId = (int)$macchinaId;
            $dal = VistaImpegni::data($_POST['riga_dal'][$i] ?? '', '');
            $al  = VistaImpegni::data($_POST['riga_al'][$i] ?? '', '');

            // Riga di sotto-noleggio: la macchina e' di un altro
            // noleggiatore, non sta nel nostro parco e non ha un id. Al suo
            // posto basta sapere com'e' fatta — della matricola non
            // disponiamo, e chiederla bloccherebbe il salvataggio.
            $mezzoEsterno = trim((string)($_POST['riga_mezzo_esterno'][$i] ?? ''));
            $esterna      = $macchinaId === 0 && $mezzoEsterno !== '';

            if ((!$macchinaId && !$esterna) || !$dal || !$al) {
                continue;
            }
            if ($al < $dal) {
                [$dal, $al] = [$al, $dal];   // date invertite: si raddrizzano
            }

            $unita = in_array($_POST['riga_unita'][$i] ?? '', self::UNITA, true)
                ? (string)$_POST['riga_unita'][$i]
                : 'giorno';

            // Dal form arriva una tariffa sola: qui si mette nella colonna
            // che le corrisponde. Le due colonne restano separate perche'
            // ottanta euro al giorno e ottanta al mese non sono lo stesso
            // numero, e cambiando unita' la vecchia cifra non deve
            // sopravvivere come se fosse ancora buona.
            $tariffa = VistaImpegni::importo($_POST['riga_tariffa'][$i] ?? '');

            $riga = [
                'macchina_id'    => $esterna ? '' : (string)$macchinaId,
                'fornitore'      => $esterna ? trim((string)($_POST['riga_fornitore'][$i] ?? '')) : '',
                'mezzo_esterno'  => $esterna ? $mezzoEsterno : '',
                'contratto_fornitore' => $esterna
                                    ? trim((string)($_POST['riga_contratto_for'][$i] ?? '')) : '',
                // quello che paghiamo al noleggiatore: e' un costo, non
                // entra nel totale che paga il cliente
                'costo'          => $esterna
                                    ? VistaImpegni::importo($_POST['riga_costo'][$i] ?? '') : '',
                'data_inizio'    => $dal,
                'data_fine'      => $al,
                'unita'          => $unita,
                'tariffa_giorno' => $unita === 'mese' ? '' : $tariffa,
                'tariffa_mese'   => $unita === 'mese' ? $tariffa : '',
                'totale'         => VistaImpegni::importo($_POST['riga_totale'][$i] ?? ''),
                'note'           => trim((string)($_POST['riga_note'][$i] ?? '')),
            ];

            // Un totale non scritto si calcola qui e non si lascia vuoto: il
            // browser lo compila mentre si scrive, ma il conto che vale e'
            // questo. Se e' stato scritto a mano si rispetta com'e', perche'
            // capita di concordare una cifra tonda diversa dal calcolo.
            if ($riga['totale'] === '') {
                $riga['totale'] = number_format(Tariffa::totaleRiga($riga), 2, '.', '');
            }

            $out[] = $riga;
        }
        return $out;
    }

    /**
     * Righe dei noleggi nella forma attesa da VistaImpegni.
     * @return array<int, array<string, mixed>>
     */
    private function impegni(array $righe): array
    {
        $out = [];
        foreach ($righe as $r) {
            $out[] = [
                'risorsa'     => (int)$r['macchina_id'],
                // nel calendario ci sta poco: si scrive il numero
                // dell'adesivo, che e' come la macchina viene chiamata, e la
                // matricola solo se l'adesivo non c'e' ancora
                'etichetta'   => ($r['numero'] ?? '') !== ''
                                 ? (string)$r['numero']
                                 : (string)$r['matricola'],
                'cliente'     => (string)$r['cliente'],
                'luogo'       => (string)($r['luogo'] ?? ''),
                'stato'       => (string)$r['stato'],
                'data_inizio' => (string)$r['data_inizio'],
                'data_fine'   => (string)$r['data_fine'],
            ];
        }
        return $out;
    }

    /**
     * I numeri della paginazione, gia' pronti per il template.
     *
     * @return array{pagina:int, pagine:int, totale:int, primo:int, ultimo:int}
     */
    private function paginazione(int $pagina, int $totale, int $perPagina, array $query = []): array
    {
        $pagine = max(1, (int)ceil($totale / $perPagina));
        $pagina = min($pagina, $pagine);

        return [
            'pagina' => $pagina,
            'pagine' => $pagine,
            'totale' => $totale,
            'primo'  => $totale ? ($pagina - 1) * $perPagina + 1 : 0,
            'ultimo' => min($pagina * $perPagina, $totale),
            'qs'     => $this->queryString($query),
        ];
    }

    /**
     * I filtri in forma di query string, pronti da appendere ai link della
     * paginazione. I vuoti si tolgono: un indirizzo pieno di parametri a
     * zero e' illeggibile e non aggiunge niente.
     */
    private function queryString(array $query): string
    {
        $pieni = array_filter($query, static fn($v) => $v !== '' && $v !== null);
        return $pieni ? '&' . http_build_query($pieni) : '';
    }

    private function tornaConErrore(string $messaggio): never
    {
        Response::redirect('/noleggi/elenco?errore=' . urlencode($messaggio));
    }

    private function utente(Request $request): \User
    {
        $user = $request->user();
        if (!$user) {
            Response::error('Accesso negato', 403);
        }
        return $user;
    }

    private function nomeUtente(Request $request): string
    {
        $stmt = $this->conn->prepare("
            SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))), ''),
                            username) AS nome
            FROM bb_users WHERE id = :id
        ");
        $stmt->execute([':id' => (int)$this->utente($request)->id]);
        return (string)($stmt->fetchColumn() ?: '');
    }

    private function assertAccess(Request $request): void
    {
        $user = $this->utente($request);
        if ((int)$user->id !== 1 && !$user->canAccess('pn_noleggi')) {
            Response::error("Permesso 'pn_noleggi' richiesto", 403);
        }
    }

    private function companyId(): int
    {
        $service = $GLOBALS['currentCompany'] ?? new CurrentCompany($this->conn);
        return $service->id();
    }

    // ── GET /noleggi/giornata — vista dei tecnici ────────────────────────────

    /**
     * La giornata dei mezzi: cosa esce, cosa rientra, cosa e' fuori e cosa
     * e' in ritardo. Ragiona su un giorno e non mostra importi, come la
     * pagina gemella delle autocarrate.
     */
    public function giornata(Request $request): void
    {
        $this->assertGiornata($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $data = VistaImpegni::data($_GET['data'] ?? '', date('Y-m-d'));

        // Stessa pagina delle autocarrate: qui l'unita' e' la singola
        // macchina del noleggio, ma la scheda che ne esce e' identica.
        $righe   = $repo->giornata($cid, $data);
        $foto    = (new \App\Service\Poti\Foto($this->conn))
                       ->perEntita($cid, 'riga', Giornata::idRighe($righe));
        // Raggruppate per noleggio: un noleggio porta dieci macchine
        // allo stesso cantiere e il magazzino carica un camion per
        // cliente. Le autocarrate no: li' una prenotazione e' un mezzo
        // solo, e ogni gruppo avrebbe una scheda sola.
        $blocchi = Giornata::blocchi($righe, Giornata::MACCHINA, $foto, true);

        $collegamenti = $this->collegamentiGiornata($request, '/noleggi/giornata');

        $vista = [
            'titolo'       => 'Giornata mezzi sollevamento',
            'sottotitolo'  => "Cosa esce, cosa rientra e cosa e' ancora fuori.",
            'base'         => '/noleggi/giornata',
            'azione'       => '/noleggi/giornata/segna',
            'azioneFoto'   => '/noleggi/giornata/foto',
            'collegamenti' => $collegamenti,
            'data'         => $data,
            'ieri'         => date('Y-m-d', strtotime($data . ' -1 day')),
            'domani'       => date('Y-m-d', strtotime($data . ' +1 day')),
            'oggi'         => date('Y-m-d'),
            'blocchi'      => $blocchi,
            'riepilogo'    => Giornata::riepilogo($blocchi),
            'prossime'     => Giornata::prossime(
                $repo->prossimeConsegne($cid, $data, 14), Giornata::MACCHINA
            ),
            'salvato'      => isset($_GET['salvato']),
        ];

        // Dopo un tocco la pagina chiede solo il pezzo che cambia: riepilogo
        // e schede. Rimandare tutto — menu, barra, prossime partenze — per
        // aggiornare una riga sarebbe sprecato su un telefono in officina.
        if (isset($_GET['frammento'])) {
            Response::view('poti/_giornata_corpo.html.twig', $request, $vista);
        }

        Response::view('poti/giornata.html.twig', $request, $vista);
    }

    // ── POST /noleggi/giornata/segna ─────────────────────────────────────────

    /**
     * Consegna e rientro riguardano la RIGA (la singola macchina), la firma
     * del contratto riguarda il NOLEGGIO: per questo arrivano due id diversi.
     */
    public function segna(Request $request): void
    {
        $this->assertGiornata($request);
        $repo = new MacchinaRepository($this->conn);
        $cid  = $this->companyId();

        $cosa       = (string)($_POST['cosa'] ?? '');
        $rigaId     = (int)($_POST['riga_id'] ?? 0);
        $noleggioId = (int)($_POST['noleggio_id'] ?? 0);
        $data       = VistaImpegni::data($_POST['data'] ?? '', date('Y-m-d'));

        $prima = $noleggioId ? $repo->noleggio($cid, $noleggioId) : null;

        if ($prima) {
            if ($cosa === 'firma') {
                $repo->segnaContrattoFirmato($cid, $noleggioId, empty($prima['contratto_firmato']));
            } elseif (!empty($_POST['gruppo']) && in_array($cosa, ['consegnato', 'rientrato'], true)) {
                // Tutte le macchine del noleggio ancora da segnare in questa
                // colonna. Il carburante qui non si chiede: e' di ogni
                // singola macchina, e chiederlo una volta per otto vorrebbe
                // dire scrivere lo stesso numero sbagliato otto volte.
                $repo->segnaGruppo(
                    $cid, $noleggioId, $cosa,
                    (string)($_POST['blocco'] ?? ''), $data,
                    (int)$this->utente($request)->id
                );
            } elseif ($rigaId && in_array($cosa, ['consegnato', 'rientrato'], true)) {
                $repo->segnaMomento(
                    $cid, $rigaId, $cosa, (int)$this->utente($request)->id,
                    trim((string)($_POST['carburante'] ?? ''))
                );
            }

            (new Audit($this->conn))->registra(
                $cid, 'noleggio', $noleggioId, 'modificato',
                $prima, $repo->noleggio($cid, $noleggioId),
                (int)$this->utente($request)->id, (string)$prima['cliente']
            );
        }

        // come nelle autocarrate: il tocco arriva via AJAX e la pagina si
        // aggiorna sul posto, senza far ripartire l'elenco da capo
        if ($request->isAjax()) {
            Response::json(['ok' => $prima !== null]);
        }

        Response::redirect('/noleggi/giornata?data=' . $data . '&salvato=1');
    }

    /**
     * Chi puo' vedere la giornata: chi gestisce il modulo, oppure chi ha il
     * solo permesso da tecnico. Quella pagina non mostra importi e non crea
     * ne' elimina noleggi.
     */
    private function assertGiornata(Request $request): void
    {
        $user = $this->utente($request);
        if ((int)$user->id === 1
            || $user->canAccess('pn_noleggi')
            || $user->canAccess('pn_noleggi_giornata')) {
            return;
        }
        Response::error("Permesso 'pn_noleggi_giornata' richiesto", 403);
    }

    // ── POST .../giornata/foto ───────────────────────────────────────────────

    /**
     * Una foto dell'uscita o del rientro.
     *
     * Serve a chiudere le discussioni: quando il mezzo torna ammaccato, la
     * fotografia fatta il giorno della consegna dice com'era prima. Per
     * questo si carica dalla giornata, sul posto, e non da una schermata di
     * archivio dove nessuno andrebbe mai.
     */
    public function caricaFoto(Request $request): void
    {
        $this->assertGiornata($request);

        $entitaId = (int)($_POST['entita_id'] ?? 0);
        $momento  = (string)($_POST['momento'] ?? '');

        try {
            if (!$entitaId) {
                throw new \RuntimeException('Manca il mezzo a cui legare la foto');
            }
            $esito = (new \App\Service\Poti\Foto($this->conn))->salvaMolte(
                $this->companyId(), 'riga', $entitaId, $momento,
                (array)($_FILES['foto'] ?? []), (int)$this->utente($request)->id
            );
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'messaggio' => $e->getMessage()], 422);
        }

        // basta che ne sia passata una: le altre si dicono, non si buttano
        if (!$esito['foto']) {
            Response::json(['ok' => false, 'messaggio' => implode(' · ', $esito['errori'])], 422);
        }

        Response::json([
            'ok'        => true,
            'foto'      => $esito['foto'],
            'messaggio' => $esito['errori'] ? implode(' · ', $esito['errori']) : null,
        ]);
    }

    // ── GET .../foto/{id} ────────────────────────────────────────────────────

    /**
     * Mostra una foto.
     *
     * I file stanno fuori dalla cartella pubblica: passano da qui perche'
     * qui si controlla che chi guarda abbia il permesso e che la foto sia
     * della sua societa'. Sotto public sarebbe visibile a chiunque
     * indovinasse l'indirizzo.
     */
    public function mostraFoto(Request $request): void
    {
        $this->assertGiornata($request);

        $servizio = new \App\Service\Poti\Foto($this->conn);
        $foto     = $servizio->trova($this->companyId(), (int)$request->param('id'));

        // Solo le foto di QUESTO modulo. Senza il controllo, il permesso
        // delle due sezioni non sarebbe davvero separato: basterebbe
        // indovinare un id per vedere da qui le foto delle autocarrate.
        if ($foto && $foto['entita'] !== 'riga') {
            $foto = null;
        }

        $assoluto = $foto ? \CloudPath::fotoAssoluta((string)$foto['percorso']) : null;
        if (!$assoluto) {
            Response::error('Foto non trovata', 404);
        }

        header('Content-Type: ' . ($foto['mime'] ?: 'image/jpeg'));
        header('Content-Length: ' . filesize($assoluto));
        // privata: e' il cantiere di un cliente, non deve finire nelle cache
        // condivise per strada
        header('Cache-Control: private, max-age=86400');
        readfile($assoluto);
        exit;
    }

    // ── POST .../giornata/foto/elimina ───────────────────────────────────────

    public function eliminaFoto(Request $request): void
    {
        $this->assertGiornata($request);

        $servizio = new \App\Service\Poti\Foto($this->conn);
        $foto     = $servizio->trova($this->companyId(), (int)($_POST['id'] ?? 0));

        $ok = $foto && $foto['entita'] === 'riga'
            && $servizio->elimina($this->companyId(), (int)$foto['id']);

        Response::json(['ok' => $ok]);
    }

    // ── GET /noleggi/magazzino — il piazzale ────────────────────────────────

    /**
     * Cosa c'e' in magazzino, cosa e' fuori, cosa non si sa.
     *
     * Pagina distinta dalla giornata, e non la stessa con un filtro. La
     * giornata risponde a "cosa si muove oggi" e ragiona per noleggio; qui
     * la domanda e' "dov'e' questa cosa", e si ragiona per oggetto. Due
     * domande diverse nella stessa schermata vogliono dire che chi arriva
     * deve prima capire quale sta guardando.
     *
     * Niente importi: come la giornata, e' una pagina da piazzale.
     */
    public function magazzino(Request $request): void
    {
        $this->assertGiornata($request);
        $cid = $this->companyId();
        $mag = new \App\Service\Poti\Magazzino($this->conn);

        $cerca = trim((string)($_GET['q'] ?? ''));
        $stato = in_array($_GET['stato'] ?? '', ['dentro', 'fuori', 'sconosciuto'], true)
                 ? (string)$_GET['stato'] : '';

        // I conti si fanno sull'elenco intero, non su quello filtrato: se
        // cambiassero col filtro non direbbero piu' quanto manca, e sono
        // l'unica cosa che si guarda per sapere se il piazzale torna.
        $tutto   = $mag->elenco($cid);
        $elenco  = ($cerca === '' && $stato === '')
                 ? $tutto
                 : $mag->elenco($cid, ['q' => $cerca, 'stato' => $stato]);

        $vista = [
            'titolo'     => 'Magazzino',
            'elenco'     => $elenco,
            'conti'      => $mag->conti($tutto),
            'cerca'      => $cerca,
            'statoScelto'=> $stato,
            // Il giorno zero: finche' non c'e' un movimento la pagina si
            // apre in modo inventario, perche' con tutto "non si sa" i
            // bottoni uno per uno sarebbero duecento tocchi.
            'inventario' => !$mag->giaPartito($cid),
            'collegamenti' => $this->collegamentiGiornata($request, '/noleggi/magazzino'),
        ];

        if (isset($_GET['frammento'])) {
            Response::view('poti/_magazzino_corpo.html.twig', $request, $vista);
        }
        Response::view('poti/magazzino.html.twig', $request, $vista);
    }

    // ── POST /noleggi/magazzino/movimento ───────────────────────────────────

    /** Una cosa esce o rientra. */
    public function movimento(Request $request): void
    {
        $this->assertGiornata($request);
        $cid = $this->companyId();
        $mag = new \App\Service\Poti\Magazzino($this->conn);

        try {
            $id = $mag->registra($cid, [
                'oggetto_tipo' => (string)($_POST['tipo'] ?? ''),
                'oggetto_id'   => (int)($_POST['id'] ?? 0),
                'verso'        => (string)($_POST['verso'] ?? ''),
                'motivo'       => (string)($_POST['motivo'] ?? 'noleggio'),
                // Verso dove: la riga di noleggio la scrive la pagina, che
                // sa quale noleggio ha quel mezzo oggi.
                'noleggio_riga_id' => $_POST['noleggio_riga_id'] ?? null,
                'note'         => trim((string)($_POST['note'] ?? '')) ?: null,
                'contaore'     => $_POST['contaore'] ?? null,
                'carburante'   => trim((string)($_POST['carburante'] ?? '')) ?: null,
                'user_id'      => (int)$this->utente($request)->id,
            ]);
        } catch (\Throwable $e) {
            if ($request->isAjax()) {
                Response::json(['ok' => false, 'messaggio' => $e->getMessage()], 422);
            }
            Response::redirect('/noleggi/magazzino');
        }

        if ($request->isAjax()) {
            Response::json(['ok' => true, 'id' => $id]);
        }
        Response::redirect('/noleggi/magazzino');
    }

    // ── POST /noleggi/magazzino/inventario ──────────────────────────────────

    /**
     * Il giorno zero: si spunta cosa c'e' in piazzale.
     *
     * Quello che non viene spuntato NON diventa "fuori" per decreto: resta
     * senza movimenti, e la pagina lo mostra fuori solo se ha un noleggio
     * in corso, oppure fra quelli che non si sa dove siano. Scrivere
     * un'uscita per una cosa che nessuno ha visto partire vorrebbe dire
     * inventare un fatto.
     */
    public function inventario(Request $request): void
    {
        $this->assertGiornata($request);
        $cid = $this->companyId();

        $presenti = [];
        foreach ((array)($_POST['presenti'] ?? []) as $chiave) {
            [$tipo, $id] = array_pad(explode(':', (string)$chiave, 2), 2, '');
            if (in_array($tipo, ['macchina', 'attrezzatura'], true) && (int)$id > 0) {
                $presenti[] = ['tipo' => $tipo, 'id' => (int)$id];
            }
        }

        $n = (new \App\Service\Poti\Magazzino($this->conn))
                ->inventario($cid, $presenti, (int)$this->utente($request)->id);

        if ($request->isAjax()) {
            Response::json(['ok' => true, 'quante' => $n]);
        }
        Response::redirect('/noleggi/magazzino?inventario=' . $n);
    }

    // ── GET /noleggi/magazzino/storia ───────────────────────────────────────

    /** Le ultime entrate e uscite di una cosa. */
    public function storia(Request $request): void
    {
        $this->assertGiornata($request);

        $tipo = (string)($_GET['tipo'] ?? '');
        if (!in_array($tipo, ['macchina', 'attrezzatura'], true)) {
            Response::json(['ok' => false, 'messaggio' => 'Tipo non valido'], 422);
        }

        Response::json([
            'ok'    => true,
            'righe' => (new \App\Service\Poti\Magazzino($this->conn))
                           ->storia($this->companyId(), $tipo, (int)($_GET['id'] ?? 0), 30),
        ]);
    }

    /**
     * I collegamenti in cima alle pagine da piazzale.
     *
     * Chi ha il solo permesso da tecnico non li vede: lo porterebbero su
     * pagine dove non puo' entrare.
     */
    private function collegamentiGiornata(Request $request, string $qui = ''): array
    {
        if (!$this->utente($request)->canAccess('pn_noleggi')) {
            return [];
        }
        $tutti = [
            ['href' => '/noleggi',           'label' => "Disponibilita'"],
            ['href' => '/noleggi/elenco',    'label' => 'Noleggi'],
            ['href' => '/noleggi/macchine',  'label' => 'Mezzi'],
            ['href' => '/noleggi/giornata',  'label' => 'Giornata'],
            ['href' => '/noleggi/magazzino', 'label' => 'Magazzino'],
            ['href' => '/noleggi/trasporti', 'label' => 'Trasporti'],
        ];

        // la pagina dove si sta non si linka a se stessa
        return array_values(array_filter($tutti,
            static fn(array $c): bool => $c['href'] !== $qui));
    }

    // ── GET /noleggi/trasporti — il libro dei viaggi ────────────────────────

    /**
     * I viaggi di una settimana, piu' quello che manca ancora.
     *
     * Le due cose stanno sulla stessa pagina di proposito: un libro dei
     * trasporti che mostra solo i viaggi programmati sembra sempre in
     * ordine. Quello che dice se l'ufficio e' in pari e' l'altra lista —
     * le macchine che devono partire o tornare e non hanno un camion.
     */
    public function trasporti(Request $request): void
    {
        $this->assertGiornata($request);
        $cid = $this->companyId();
        $srv = new \App\Service\Poti\Trasporti($this->conn);

        $dal = VistaImpegni::data($_GET['dal'] ?? '', date('Y-m-d'));
        $al  = VistaImpegni::data($_GET['al'] ?? '', date('Y-m-d', strtotime($dal . ' +6 days')));
        if ($al < $dal) {
            $al = $dal;
        }

        $viaggi = $srv->elenco($cid, $dal, $al);

        // Per giorno: un elenco piatto di una settimana non si legge, e la
        // domanda e' sempre "cosa gira domani".
        $perGiorno = [];
        foreach ($viaggi as $v) {
            $perGiorno[(string)$v['data']][] = $v;
        }

        $vista = [
            'titolo'       => 'Trasporti',
            'dal'          => $dal,
            'al'           => $al,
            'settimanaPrima' => date('Y-m-d', strtotime($dal . ' -7 days')),
            'settimanaDopo'  => date('Y-m-d', strtotime($dal . ' +7 days')),
            'oggi'         => date('Y-m-d'),
            'perGiorno'    => $perGiorno,
            'quanti'       => count($viaggi),
            'daProgrammare'=> $srv->daProgrammare($cid, $dal, $al),
            'camion'       => $srv->camion($cid, false),
            'collegamenti' => $this->collegamentiGiornata($request, '/noleggi/trasporti'),
        ];

        if (isset($_GET['frammento'])) {
            Response::view('poti/_trasporti_corpo.html.twig', $request, $vista);
        }
        Response::view('poti/trasporti.html.twig', $request, $vista);
    }

    // ── POST /noleggi/trasporti/salva ───────────────────────────────────────

    public function salvaTrasporto(Request $request): void
    {
        $this->assertAccess($request);   // programmare e' lavoro d'ufficio
        $cid = $this->companyId();

        // Le righe arrivano come "verso:riga_id" o "verso:tipo:id": una
        // casella spuntata nell'elenco di cosa manca.
        $righe = [];
        foreach ((array)($_POST['carico'] ?? []) as $voce) {
            $p = explode(':', (string)$voce);
            if (count($p) === 2) {
                $righe[] = ['verso' => $p[0], 'noleggio_riga_id' => (int)$p[1]];
            } elseif (count($p) === 3) {
                $righe[] = ['verso' => $p[0], 'oggetto_tipo' => $p[1], 'oggetto_id' => (int)$p[2]];
            }
        }

        try {
            $id = (new \App\Service\Poti\Trasporti($this->conn))->salva($cid, [
                'id'                => (int)($_POST['id'] ?? 0),
                'data'              => (string)($_POST['data'] ?? ''),
                'ora'               => (string)($_POST['ora'] ?? ''),
                'tipo'              => (string)($_POST['tipo'] ?? 'nostro'),
                'camion_id'         => $_POST['camion_id'] ?? null,
                'vettore'           => $_POST['vettore'] ?? null,
                'contratto_vettore' => $_POST['contratto_vettore'] ?? null,
                'costo'             => $_POST['costo'] ?? '',
                'note'              => $_POST['note'] ?? null,
            ], $righe, (int)$this->utente($request)->id);
        } catch (\Throwable $e) {
            if ($request->isAjax()) {
                Response::json(['ok' => false, 'messaggio' => $e->getMessage()], 422);
            }
            Response::redirect('/noleggi/trasporti');
        }

        if ($request->isAjax()) {
            Response::json(['ok' => true, 'id' => $id]);
        }
        Response::redirect('/noleggi/trasporti?dal=' . urlencode((string)$_POST['data']));
    }

    // ── POST /noleggi/trasporti/segna ───────────────────────────────────────

    /** Il viaggio parte o arriva. Lo puo' fare anche il magazzino. */
    public function segnaTrasporto(Request $request): void
    {
        $this->assertGiornata($request);

        $ok = (new \App\Service\Poti\Trasporti($this->conn))->segna(
            $this->companyId(),
            (int)($_POST['id'] ?? 0),
            (string)($_POST['cosa'] ?? ''),
            (int)$this->utente($request)->id
        );

        if ($request->isAjax()) {
            Response::json(['ok' => $ok]);
        }
        Response::redirect('/noleggi/trasporti');
    }

    // ── POST /noleggi/trasporti/annulla ─────────────────────────────────────

    public function annullaTrasporto(Request $request): void
    {
        $this->assertAccess($request);

        $ok = (new \App\Service\Poti\Trasporti($this->conn))
                  ->annulla($this->companyId(), (int)($_POST['id'] ?? 0));

        if ($request->isAjax()) {
            Response::json(['ok' => $ok]);
        }
        Response::redirect('/noleggi/trasporti');
    }

    // ── POST /noleggi/trasporti/camion ──────────────────────────────────────

    public function salvaCamion(Request $request): void
    {
        $this->assertAccess($request);

        try {
            (new \App\Service\Poti\Trasporti($this->conn))->salvaCamion($this->companyId(), [
                'id'         => (int)($_POST['id'] ?? 0),
                'targa'      => (string)($_POST['targa'] ?? ''),
                'nome'       => (string)($_POST['nome'] ?? ''),
                'portata_kg' => (string)($_POST['portata_kg'] ?? ''),
                'note'       => (string)($_POST['note'] ?? ''),
                'attivo'     => !empty($_POST['attivo']),
            ]);
        } catch (\Throwable $e) {
            if ($request->isAjax()) {
                Response::json(['ok' => false, 'messaggio' => $e->getMessage()], 422);
            }
        }

        if ($request->isAjax()) {
            Response::json(['ok' => true]);
        }
        Response::redirect('/noleggi/trasporti');
    }
}
