<?php
declare(strict_types=1);

/**
 * Il trasporto dentro la giornata.
 *
 * E' la domanda che si fa il giorno prima: questo mezzo esce domani, ha un
 * camion? Le cose da dimostrare:
 *  1. il viaggio si attacca alla scheda giusta, e per il verso giusto —
 *     l'andata su chi esce, il ritorno su chi rientra;
 *  2. quando tutto il gruppo va sullo stesso camion la targa sta in testa
 *     una volta, e le schede non la ripetono;
 *  3. se nel gruppo ci sono due camion in testa non ci va niente,
 *     altrimenti il titolo direbbe una cosa falsa per meta' del gruppo;
 *  4. le autocarrate non chiedono trasporti: nessuno le trasporta.
 */

require __DIR__ . '/comune.php';

use App\Service\Poti\Giornata;
use App\Service\Poti\Trasporti;

$pdo  = banco();
$cid  = 7;
$repo = new App\Repository\Poti\MacchinaRepository($pdo);
$tr   = new Trasporti($pdo);

$oggi = date('Y-m-d');
$fra5 = date('Y-m-d', strtotime('+5 days'));

$camion  = $tr->salvaCamion($cid, ['targa' => 'AB123CD', 'attivo' => 1]);
$camion2 = $tr->salvaCamion($cid, ['targa' => 'EF456GH', 'attivo' => 1]);

// Rossi: tre macchine che escono oggi. Bianchi: una che rientra oggi.
$rossi = noleggio($pdo, $cid, 'Rossi SpA', 'Milano');
$rr = [];
foreach (['R1', 'R2', 'R3'] as $m) {
    $rr[] = riga($pdo, $rossi, macchina($pdo, $cid, $m), $oggi, $fra5);
}
$bianchi = noleggio($pdo, $cid, 'Bianchi Srl', 'Torino');
$rb = riga($pdo, $bianchi, macchina($pdo, $cid, 'B1'),
           date('Y-m-d', strtotime('-3 days')), $oggi);

// ── 1. Senza viaggi: la giornata lo dice, non lo nasconde ───────────────
$b = Giornata::blocchi($repo->giornata($cid, $oggi), Giornata::MACCHINA, [], true);
$g = $b['escono']['gruppi'][0];
uguale($g['trasporto'], null, 'nessun viaggio: in testa al gruppo non c\'e\' un camion');
falso($g['schede'][0]['trasportoInTesta'], 'e la scheda sa di doverlo dire da se\'');
vero($g['schede'][0]['trasportoServe'], 'su un mezzo di sollevamento il trasporto serve');

// ── 2. Un camion per tutte e tre: la targa sta in testa ─────────────────
$v = $tr->salva($cid, ['data' => $oggi, 'ora' => '07:30', 'tipo' => 'nostro',
                       'camion_id' => $camion], [
    ['verso' => 'consegna', 'noleggio_riga_id' => $rr[0]],
    ['verso' => 'consegna', 'noleggio_riga_id' => $rr[1]],
    ['verso' => 'consegna', 'noleggio_riga_id' => $rr[2]],
], 42);

$viaggi = $tr->perRighe($cid, array_merge($rr, [$rb]));
uguale(count($viaggi), 3, 'tre righe hanno un viaggio di andata');

$b = Giornata::blocchi($repo->giornata($cid, $oggi), Giornata::MACCHINA, [], true, $viaggi);
$g = null;
foreach ($b['escono']['gruppi'] as $x) { if ($x['cliente'] === 'Rossi SpA') { $g = $x; } }
uguale($g['trasporto']['chi'], 'AB123CD', 'il camion del gruppo e\' in testa');
uguale($g['trasporto']['ora'], '07:30:00', 'con l\'ora del viaggio');
vero($g['trasporto']['nostro'], 'ed e\' un mezzo nostro');
vero($g['schede'][0]['trasportoInTesta'], 'le schede non lo ripetono');
vero($g['schede'][2]['trasportoInTesta'], 'nessuna delle tre');

// ── 3. Due camion nello stesso gruppo: in testa non ci va niente ────────
$tr->annulla($cid, $v);
$tr->salva($cid, ['data' => $oggi, 'tipo' => 'nostro', 'camion_id' => $camion], [
    ['verso' => 'consegna', 'noleggio_riga_id' => $rr[0]],
], 42);
$tr->salva($cid, ['data' => $oggi, 'tipo' => 'nostro', 'camion_id' => $camion2], [
    ['verso' => 'consegna', 'noleggio_riga_id' => $rr[1]],
], 42);

$viaggi = $tr->perRighe($cid, $rr);
$b = Giornata::blocchi($repo->giornata($cid, $oggi), Giornata::MACCHINA, [], true, $viaggi);
foreach ($b['escono']['gruppi'] as $x) { if ($x['cliente'] === 'Rossi SpA') { $g = $x; } }
uguale($g['trasporto'], null, 'due camion diversi: in testa non si scrive niente');
falso($g['schede'][0]['trasportoInTesta'], 'e ogni scheda scrive il suo');

$perMezzo = [];
foreach ($g['schede'] as $s) { $perMezzo[$s['mezzo']] = $s; }
uguale($perMezzo['R1']['trasporto']['chi'], 'AB123CD', 'la prima va col primo camion');
uguale($perMezzo['R2']['trasporto']['chi'], 'EF456GH', 'la seconda col secondo');
uguale($perMezzo['R3']['trasporto'], null, 'la terza e\' rimasta senza, e si vede');

// ── 4. Un viaggio annullato non conta ───────────────────────────────────
// Il primo viaggio portava tutte e tre: se gli annullati contassero, R3
// risulterebbe ancora caricata su un camion che non parte.
uguale($perMezzo['R3']['trasporto'], null, 'il viaggio annullato non resta attaccato');

// ── 5. Andata e ritorno non si scambiano ────────────────────────────────
// Bianchi rientra oggi: il viaggio di RITIRO e' il suo. Un'andata
// programmata sulla stessa riga non deve comparire su chi rientra.
$tr->salva($cid, ['data' => $oggi, 'tipo' => 'esterno', 'vettore' => 'Trasporti Neri'], [
    ['verso' => 'ritiro', 'noleggio_riga_id' => $rb],
], 42);
$viaggi = $tr->perRighe($cid, [$rb]);
vero(isset($viaggi["ritiro:$rb"]), 'il ritiro sta sotto la sua chiave');
falso(isset($viaggi["consegna:$rb"]), 'e non finisce sotto quella dell\'andata');

$b = Giornata::blocchi($repo->giornata($cid, $oggi), Giornata::MACCHINA, [], true, $viaggi);
$gr = $b['rientrano']['gruppi'][0];
uguale($gr['trasporto']['chi'], 'Trasporti Neri', 'chi rientra oggi ha il suo vettore');
falso($gr['trasporto']['nostro'], 'ed e\' esterno');

// ── 6. Le autocarrate non si trasportano ────────────────────────────────
$s = Giornata::scheda(['id' => 1, 'targa' => 'AA000BB', 'cliente' => 'Tizio',
                       'data_inizio' => $oggi, 'data_fine' => $fra5],
                      'escono', Giornata::AUTOCARRATA);
falso($s['trasportoServe'], 'sull\'autocarrata non si chiede un trasporto');

// ── 7. Le societa' non si mescolano ─────────────────────────────────────
uguale(count($tr->perRighe(9, $rr)), 0, 'un\'altra societa\' non vede i nostri viaggi');
uguale(count($tr->perRighe($cid, [])), 0, 'senza righe non si interroga niente');

esito();
