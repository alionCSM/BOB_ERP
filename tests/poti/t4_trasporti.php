<?php
declare(strict_types=1);

/**
 * Il libro dei trasporti.
 *
 * Le cose che contano, in ordine di danno se sbagliate:
 *  1. quando un viaggio parte, i mezzi escono dal magazzino DA SOLI;
 *  2. le quattro date vengono dai viaggi e non da colonne doppie;
 *  3. segnare due volte la stessa partenza non scrive due uscite.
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

// ── 1. La targa si normalizza ───────────────────────────────────────────
$c = $tr->camion($cid);
uguale($c[0]['targa'], 'AB123CD', 'la targa si scrive maiuscola');

// ── 2. Un viaggio senza carico non si salva ─────────────────────────────
rifiuta(fn() => $tr->salva($cid, ['data' => $oggi], [], 42),
        'un viaggio che non porta niente');
rifiuta(fn() => $tr->salva($cid, ['data' => 'domani'],
        [['verso' => 'consegna', 'noleggio_riga_id' => $r1]], 42),
        'una data che non e\' una data');

// ── 3. Un viaggio con due macchine ──────────────────────────────────────
$v = $tr->salva($cid, [
    'data' => $oggi, 'ora' => '07:30', 'tipo' => 'nostro',
    'camion_id' => $camion, 'autista_user_id' => 42,
], [
    ['verso' => 'consegna', 'noleggio_riga_id' => $r1],
    ['verso' => 'consegna', 'noleggio_riga_id' => $r2],
    // doppio clic: la stessa riga due volte
    ['verso' => 'consegna', 'noleggio_riga_id' => $r2],
], 42);

$viaggio = $tr->trova($cid, $v);
uguale(count($viaggio['righe']), 2, 'il doppio clic non carica due volte lo stesso mezzo');
uguale($viaggio['stato'], 'programmato', 'nasce programmato');

// ── 4. Finche' non parte, il magazzino non si muove ─────────────────────
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
vero($s["macchina:$m1"]['presunto'], 'nessun movimento scritto: lo stato e\' ancora dedotto');

$d = $tr->dateRiga($cid, $r1);
uguale($d['partenza'], null, 'nessuna data di partenza prima della partenza');

// ── 5. Parte: le macchine escono da sole ────────────────────────────────
vero($tr->segna($cid, $v, 'partito', 42), 'il viaggio parte');

$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1],
                        ['tipo' => 'macchina', 'id' => $m2]]);
uguale($s["macchina:$m1"]['stato'], 'fuori', 'la prima macchina e\' uscita');
falso($s["macchina:$m1"]['presunto'], 'e adesso e\' un fatto, non una deduzione');
uguale($s["macchina:$m2"]['stato'], 'fuori', 'anche la seconda');
uguale((int)$s["macchina:$m1"]['movimento']['trasporto_id'], $v,
       'il movimento sa da quale viaggio viene');

uguale($tr->trova($cid, $v)['stato'], 'in_corso', 'il viaggio e\' in corso');

// ── 6. Segnare due volte la partenza non raddoppia niente ───────────────
// La data si arretra di un minuto apposta. Senza, la seconda UPDATE
// riscriverebbe gli stessi identici valori nello stesso secondo, MySQL
// conterebbe zero righe cambiate e il metodo tornerebbe false lo stesso:
// il test passerebbe anche senza la guardia che deve dimostrare.
$pdo->prepare('UPDATE pn_trasporti SET partito_at = :q WHERE id = :i')
    ->execute([':q' => date('Y-m-d H:i:s', strtotime('-1 minute')), ':i' => $v]);

falso($tr->segna($cid, $v, 'partito', 42), 'la seconda partenza non si accetta');
uguale(count($mag->storia($cid, 'macchina', $m1)), 1, 'un movimento solo, non due');

// ── 7. Arriva: e' la consegna al cliente ────────────────────────────────
vero($tr->segna($cid, $v, 'arrivato', 42), 'il viaggio arriva');
uguale($tr->trova($cid, $v)['stato'], 'fatto', 'il viaggio e\' chiuso');

$d = $tr->dateRiga($cid, $r1);
vero($d['partenza'] !== null, 'adesso c\'e\' la data di partenza');
vero($d['consegna'] !== null, 'e quella di consegna');
uguale($d['ritiro'], null, 'il ritiro non c\'e\' ancora');

// L'arrivo dell'andata NON fa rientrare niente in magazzino.
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
uguale($s["macchina:$m1"]['stato'], 'fuori', 'arrivata dal cliente: resta fuori');

// ── 8. E riempie consegnato_at sulla riga, per la pagina della giornata ─
$st = $pdo->prepare('SELECT consegnato_at, consegnato_da FROM pn_noleggi_righe WHERE id = :i');
$st->execute([':i' => $r1]);
$riga = $st->fetch(PDO::FETCH_ASSOC);
vero($riga['consegnato_at'] !== null, 'la riga di noleggio risulta consegnata');
uguale((int)$riga['consegnato_da'], 42, 'e si sa chi l\'ha portata');

// ── 9. Il ritorno ───────────────────────────────────────────────────────
$v2 = $tr->salva($cid, [
    'data' => $fra5, 'tipo' => 'esterno', 'vettore' => 'Trasporti Bianchi',
    'costo' => 350.00,
], [
    ['verso' => 'ritiro', 'noleggio_riga_id' => $r1],
], 42);

$tr->segna($cid, $v2, 'partito', 42);
// La partenza del RITORNO parte dal cliente: non esce niente dal magazzino.
uguale(count($mag->storia($cid, 'macchina', $m1)), 1, 'il ritiro dal cliente non e\' un\'uscita');

$tr->segna($cid, $v2, 'arrivato', 42);
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
uguale($s["macchina:$m1"]['stato'], 'dentro', 'arrivato in magazzino: la macchina e\' rientrata');
uguale(count($mag->storia($cid, 'macchina', $m1)), 2, 'due movimenti: uscita e rientro');

$d = $tr->dateRiga($cid, $r1);
vero($d['ritiro'] !== null && $d['rientro'] !== null, 'quattro date su quattro');

// ── 10. Il costo del vettore ────────────────────────────────────────────
uguale((float)$tr->trova($cid, $v2)['costo'], 350.00, 'il costo del vettore si tiene');
uguale($tr->trova($cid, $v2)['camion_id'], null, 'un viaggio esterno non ha un nostro camion');

// ── 11. Cosa resta da programmare ───────────────────────────────────────
$da = $tr->daProgrammare($cid, $oggi, $fra5);
$chiavi = array_map(fn($r) => $r['verso'] . ':' . $r['riga_id'], $da);
falso(in_array("consegna:$r1", $chiavi, true), 'la consegna gia\' programmata non ricompare');
vero(in_array("ritiro:$r2", $chiavi, true), 'il ritiro della seconda macchina manca ancora');

// ── 12. Annullare non cancella ──────────────────────────────────────────
vero($tr->annulla($cid, $v2), 'il viaggio si annulla');
uguale(count($tr->elenco($cid, $oggi, $fra5)), 1, 'annullato, sparisce dall\'elenco');
uguale(count($tr->elenco($cid, $oggi, $fra5, true)), 2, 'ma c\'e\' ancora, se lo si chiede');
uguale(count($mag->storia($cid, 'macchina', $m1)), 2,
       'i movimenti restano: erano fatti davvero');

// ── 13. Le societa' non si mescolano ────────────────────────────────────
uguale($tr->trova(9, $v), null, 'un\'altra societa\' non vede i nostri viaggi');
falso($tr->segna(9, $v, 'partito', 42), 'ne li puo\' segnare');
uguale(count($tr->camion(9)), 0, 'ne vede i nostri camion');

esito();
