<?php
declare(strict_types=1);

/**
 * Il libro dei trasporti.
 *
 * E' un'agenda: dice quale camion porta cosa e dove, e NON tocca il
 * magazzino. Le cose che contano, in ordine di danno se sbagliate:
 *  1. programmare un viaggio non scrive movimenti: quelli li fa il
 *     magazziniere, che e' l'unico che ha visto la macchina;
 *  2. un doppio clic non carica due volte lo stesso mezzo;
 *  3. cosa resta da programmare, che e' la lista su cui si lavora.
 */

require __DIR__ . '/comune.php';

use App\Service\Poti\Trasporti;
use App\Service\Poti\Magazzino;

$pdo = banco();
$cid = 7;
$tr  = new Trasporti($pdo);
$mag = new Magazzino($pdo);

$oggi = date('Y-m-d');
$fra5 = date('Y-m-d', strtotime('+5 days'));

// ── Fixture ──────────────────────────────────────────────────────────────
$camion = $tr->salvaCamion($cid, ['targa' => 'ab123cd', 'nome' => 'il piccolo',
                                  'portata_kg' => 12000, 'attivo' => 1]);
$m1 = macchina($pdo, $cid, 'T-001');
$m2 = macchina($pdo, $cid, 'T-002');
$nol = noleggio($pdo, $cid, 'Rossi SpA', 'Milano');
$r1  = riga($pdo, $nol, $m1, $oggi, $fra5);
$r2  = riga($pdo, $nol, $m2, $oggi, $fra5);

// ── 1. La targa si normalizza ────────────────────────────────────────────
$c = $tr->camion($cid);
uguale($c[0]['targa'], 'AB123CD', 'la targa si scrive maiuscola');

// ── 2. Un viaggio senza carico non si salva ──────────────────────────────
rifiuta(fn() => $tr->salva($cid, ['data' => $oggi], [], 42),
        'un viaggio che non porta niente');
rifiuta(fn() => $tr->salva($cid, ['data' => 'domani'],
        [['verso' => 'consegna', 'noleggio_riga_id' => $r1]], 42),
        'una data che non e\' una data');

// ── 3. Un viaggio con due macchine ───────────────────────────────────────
$v = $tr->salva($cid, [
    'data' => $oggi, 'ora' => '07:30', 'tipo' => 'nostro',
    'camion_id' => $camion,
], [
    ['verso' => 'consegna', 'noleggio_riga_id' => $r1],
    ['verso' => 'consegna', 'noleggio_riga_id' => $r2],
    // doppio clic: la stessa riga due volte
    ['verso' => 'consegna', 'noleggio_riga_id' => $r2],
], 42);

$viaggio = $tr->trova($cid, $v);
uguale(count($viaggio['righe']), 2, 'il doppio clic non carica due volte lo stesso mezzo');
uguale($viaggio['stato'], 'programmato', 'nasce programmato');

// ── 4. Un viaggio programmato non muove il magazzino ─────────────────────
// E' il confine fra le due pagine: l'agenda non ha visto niente, e finche'
// il magazziniere non registra, dove sia il mezzo resta una deduzione.
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
vero($s["macchina:$m1"]['presunto'], 'programmare non e\' vedere: lo stato resta dedotto');
uguale(count($mag->storia($cid, 'macchina', $m1)), 0, 'e nessun movimento scritto');

// ── 5. Il magazziniere registra, e il viaggio non c'entra ────────────────
$mag->registra($cid, ['oggetto_tipo' => 'macchina', 'oggetto_id' => $m1,
    'verso' => 'uscita', 'motivo' => 'noleggio', 'noleggio_riga_id' => $r1,
    'user_id' => 42]);
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
uguale($s["macchina:$m1"]['stato'], 'fuori', 'registrata l\'uscita: la macchina e\' fuori');
falso($s["macchina:$m1"]['presunto'], 'e adesso e\' un fatto, non una deduzione');
uguale(count($mag->storia($cid, 'macchina', $m1)), 1, 'un movimento solo');
uguale($tr->trova($cid, $v)['stato'], 'programmato',
       'il viaggio resta come l\'ha scritto l\'ufficio');

// ── 6. Un viaggio per il ritorno ─────────────────────────────────────────
$v2 = $tr->salva($cid, [
    'data' => $fra5, 'tipo' => 'esterno', 'vettore' => 'Trasporti Bianchi',
    'costo' => 350.00,
], [
    ['verso' => 'ritiro', 'noleggio_riga_id' => $r1],
], 42);

// ── 7. Il costo del vettore ──────────────────────────────────────────────
uguale((float)$tr->trova($cid, $v2)['costo'], 350.00, 'il costo del vettore si tiene');
uguale($tr->trova($cid, $v2)['camion_id'], null, 'un viaggio esterno non ha un nostro camion');

// ── 8. Cosa resta da programmare ─────────────────────────────────────────
$da = $tr->daProgrammare($cid, $oggi, $fra5);
$chiavi = array_map(fn($r) => $r['verso'] . ':' . $r['riga_id'], $da);
falso(in_array("consegna:$r1", $chiavi, true), 'la consegna gia\' programmata non ricompare');
vero(in_array("ritiro:$r2", $chiavi, true), 'il ritiro della seconda macchina manca ancora');

// ── 9. Annullare non cancella ────────────────────────────────────────────
vero($tr->annulla($cid, $v2), 'il viaggio si annulla');
uguale(count($tr->elenco($cid, $oggi, $fra5)), 1, 'annullato, sparisce dall\'elenco');
uguale(count($tr->elenco($cid, $oggi, $fra5, true)), 2, 'ma c\'e\' ancora, se lo si chiede');
uguale(count($mag->storia($cid, 'macchina', $m1)), 1,
       'il movimento resta: era un fatto, non un programma');

// ── 10. Le societa' non si mescolano ─────────────────────────────────────
uguale($tr->trova(9, $v), null, 'un\'altra societa\' non vede i nostri viaggi');
uguale(count($tr->camion(9)), 0, 'ne vede i nostri camion');

esito();
