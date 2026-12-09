<?php
declare(strict_types=1);

/**
 * Il magazzino: dentro, fuori, e non si sa.
 *
 * Gira sulle tabelle vere create dalle migrazioni vere. Lo stato non e'
 * una colonna: e' l'ultimo movimento. Qui si verifica che lo sia davvero
 * anche nei casi scomodi — due segnature nello stesso secondo, un mezzo
 * uscito e rientrato piu' volte nello stesso noleggio, il giorno zero.
 */

require __DIR__ . '/comune.php';

$pdo = banco();
$cid = 7;      // la societa' di prova
$altra = 9;    // una seconda societa', per vedere che non si mescolano
$mag = new App\Service\Poti\Magazzino($pdo);

// ── Fixture ──────────────────────────────────────────────────────────────
$m1 = macchina($pdo, $cid, 'AAA111');   // sara' dentro
$m2 = macchina($pdo, $cid, 'BBB222');   // sara' fuori, segnata
$m3 = macchina($pdo, $cid, 'CCC333');   // mai segnata, su noleggio in corso
$m4 = macchina($pdo, $cid, 'DDD444');   // mai segnata, nessun noleggio
$mx = macchina($pdo, $altra, 'ZZZ999'); // di un'altra societa'
$a1 = attrezzatura($pdo, $cid, 'generatore', 'Gruppo 60 kVA');

$oggi = date('Y-m-d');
$nol  = noleggio($pdo, $cid, 'Rossi SpA', 'Milano');
riga($pdo, $nol, $m3, $oggi, date('Y-m-d', strtotime('+5 days')));

// ── 1. Nessun movimento: lo stato si deduce dal noleggio ────────────────
$s = $mag->stato($cid, [
    ['tipo' => 'macchina', 'id' => $m3],
    ['tipo' => 'macchina', 'id' => $m4],
]);
uguale($s["macchina:$m3"]['stato'], 'fuori', 'su noleggio in corso e mai segnata: fuori');
vero($s["macchina:$m3"]['presunto'], 'ed e\' una presunzione, non un fatto');
uguale($s["macchina:$m4"]['stato'], 'sconosciuto', 'nessun movimento e nessun noleggio: non si sa');

// ── 2. Il giorno zero ───────────────────────────────────────────────────
$scritte = $mag->inventario($cid, [
    ['tipo' => 'macchina', 'id' => $m1],
    ['tipo' => 'macchina', 'id' => $m2],
    ['tipo' => 'attrezzatura', 'id' => $a1],
], 42);
uguale($scritte, 3, 'inventario: tre righe scritte');

$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
uguale($s["macchina:$m1"]['stato'], 'dentro', 'spuntata all\'inventario: dentro');
falso($s["macchina:$m1"]['presunto'], 'e adesso e\' un fatto');

// ── 3. L'inventario non riscrive la storia ──────────────────────────────
$ancora = $mag->inventario($cid, [['tipo' => 'macchina', 'id' => $m1]], 42);
uguale($ancora, 0, 'rifare l\'inventario non tocca chi ha gia\' movimenti');

// ── 4. Esce ─────────────────────────────────────────────────────────────
$mag->registra($cid, [
    'oggetto_tipo' => 'macchina', 'oggetto_id' => $m2, 'verso' => 'uscita',
    'motivo' => 'noleggio', 'user_id' => 42, 'contaore' => 1234.5,
]);
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m2]]);
uguale($s["macchina:$m2"]['stato'], 'fuori', 'dopo l\'uscita: fuori');

// ── 5. Due movimenti nello stesso secondo: vince l'ultimo scritto ───────
// Il magazzino spunta otto macchine di fila e le date sono identiche.
// Senza il pari merito rotto sull'id, qui l'ordine lo deciderebbe il caso.
$istante = '2026-12-09 10:00:00';
$mag->registra($cid, ['oggetto_tipo' => 'macchina', 'oggetto_id' => $m1,
    'verso' => 'uscita', 'quando' => $istante, 'user_id' => 42]);
$mag->registra($cid, ['oggetto_tipo' => 'macchina', 'oggetto_id' => $m1,
    'verso' => 'rientro', 'quando' => $istante, 'user_id' => 42]);
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m1]]);
uguale($s["macchina:$m1"]['stato'], 'dentro', 'stesso secondo: conta l\'ultimo scritto');

// ── 6. Esce e rientra piu' volte nello stesso noleggio ──────────────────
// Il mezzo si guasta, torna, riparte. Con due colonne di data non si
// potrebbe scrivere: e' il motivo per cui i movimenti sono eventi.
foreach ([['uscita', '2026-12-01 08:00:00'], ['rientro', '2026-12-03 17:00:00'],
          ['uscita', '2026-12-04 08:00:00']] as [$v, $q]) {
    $mag->registra($cid, ['oggetto_tipo' => 'macchina', 'oggetto_id' => $m4,
        'verso' => $v, 'quando' => $q, 'user_id' => 42]);
}
$s = $mag->stato($cid, [['tipo' => 'macchina', 'id' => $m4]]);
uguale($s["macchina:$m4"]['stato'], 'fuori', 'tre movimenti: conta il piu\' recente');
uguale(count($mag->storia($cid, 'macchina', $m4)), 3, 'la storia li tiene tutti e tre');

// ── 7. Le societa' non si mescolano ─────────────────────────────────────
$mag->registra($altra, ['oggetto_tipo' => 'macchina', 'oggetto_id' => $mx,
    'verso' => 'uscita', 'user_id' => 42]);
$ultimi = $mag->ultimiMovimenti($cid);
falso(isset($ultimi["macchina:$mx"]), 'il movimento di un\'altra societa\' non si vede');

// ── 7b. L'uscita dice anche verso dove ──────────────────────────────────
// La pagina manda la riga di noleggio; l'ultimo movimento deve riportare
// cliente e cantiere. Senza, il magazzino sa che il mezzo e' uscito e non
// dove sia andato, ed e' proprio la domanda che gli viene fatta.
$nol2 = noleggio($pdo, $cid, 'Bianchi srl', 'Brescia');
$rg2  = riga($pdo, $nol2, $m1, $oggi, date('Y-m-d', strtotime('+3 days')));
$mag->registra($cid, [
    'oggetto_tipo' => 'macchina', 'oggetto_id' => $m1, 'verso' => 'uscita',
    'motivo' => 'noleggio', 'noleggio_riga_id' => $rg2,
    'quando' => date('Y-m-d H:i:s', strtotime('+1 hour')), 'user_id' => 42,
]);
$ultimi = $mag->ultimiMovimenti($cid);
uguale($ultimi["macchina:$m1"]['mov_cliente'], 'Bianchi srl', 'uscita su noleggio: il cliente resta scritto');
uguale($ultimi["macchina:$m1"]['mov_luogo'], 'Brescia', 'e il cantiere');

// Un'uscita per l'officina non ha noleggio: il campo resta vuoto invece
// di prendersi il cliente del noleggio che scade addosso al mezzo.
$mag->registra($cid, [
    'oggetto_tipo' => 'macchina', 'oggetto_id' => $m3, 'verso' => 'uscita',
    'motivo' => 'officina', 'user_id' => 42,
]);
$ultimi = $mag->ultimiMovimenti($cid);
falso((bool)$ultimi["macchina:$m3"]['mov_cliente'], 'uscita per officina: nessun cliente');
uguale($ultimi["macchina:$m3"]['motivo'], 'officina', 'e il motivo resta officina');

// ── 8. Dati sbagliati: si rifiutano ─────────────────────────────────────
rifiuta(fn() => $mag->registra($cid, ['oggetto_tipo' => 'cestello',
    'oggetto_id' => 1, 'verso' => 'uscita']), 'un tipo inventato');
rifiuta(fn() => $mag->registra($cid, ['oggetto_tipo' => 'macchina',
    'oggetto_id' => 1, 'verso' => 'sparito']), 'un verso inventato');
rifiuta(fn() => $mag->registra($cid, ['oggetto_tipo' => 'macchina',
    'oggetto_id' => 0, 'verso' => 'uscita']), 'nessun oggetto');

esito();
