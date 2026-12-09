<?php
declare(strict_types=1);

/**
 * La giornata raggruppata per noleggio, e il bottone "tutte".
 *
 * Due cose da dimostrare, e la seconda e' quella che puo' fare danno:
 * "tutte" deve segnare SOLO le macchine ancora da fare. Se invertisse come
 * fa il bottone della singola scheda, chi ne ha segnata una a mano e poi
 * preme "tutte" se la ritrova annullata.
 */

require __DIR__ . '/comune.php';

$pdo  = banco();
$cid  = 7;
$repo = new App\Repository\Poti\MacchinaRepository($pdo);

$oggi  = date('Y-m-d');
$fra5  = date('Y-m-d', strtotime('+5 days'));
$ieri  = date('Y-m-d', strtotime('-1 day'));

// ── Due noleggi che escono oggi, piu' uno in ritardo ────────────────────
$rossi = noleggio($pdo, $cid, 'Rossi SpA', 'Milano');
$righeRossi = [];
foreach (['R1', 'R2', 'R3'] as $m) {
    $righeRossi[] = riga($pdo, $rossi, macchina($pdo, $cid, $m), $oggi, $fra5);
}

$bianchi = noleggio($pdo, $cid, 'Bianchi Srl', 'Torino');
$rigaBianchi = riga($pdo, $bianchi, macchina($pdo, $cid, 'B1'), $oggi, $fra5);

$tardi = noleggio($pdo, $cid, 'Verdi', 'Como');
riga($pdo, $tardi, macchina($pdo, $cid, 'V1'), $ieri, $ieri);

// ── 1. Le schede si raggruppano per noleggio ────────────────────────────
$blocchi = App\Service\Poti\Giornata::blocchi(
    $repo->giornata($cid, $oggi), App\Service\Poti\Giornata::MACCHINA, [], true
);
$escono = $blocchi['escono']['gruppi'];
uguale(count($escono), 2, 'due noleggi escono oggi: due gruppi');

$perCliente = [];
foreach ($escono as $g) { $perCliente[$g['cliente']] = $g; }
uguale($perCliente['Rossi SpA']['quante'], 3, 'Rossi ha tre macchine in un gruppo solo');
uguale($perCliente['Rossi SpA']['luogo'], 'Milano', 'il gruppo porta il posto');

// ── 2. "tutte" compare dove serve e solo dove serve ─────────────────────
vero($perCliente['Rossi SpA']['tutte'], 'tre da fare: il bottone tutte c\'e\'');
falso($perCliente['Bianchi Srl']['tutte'],
      'una macchina sola: niente tutte, il bottone della scheda e\' piu\' vicino');

// Ne segno una a mano: ne restano due, il bottone resta.
$repo->segnaMomento($cid, $righeRossi[0], 'consegnato', 42, null);
$blocchi = App\Service\Poti\Giornata::blocchi(
    $repo->giornata($cid, $oggi), App\Service\Poti\Giornata::MACCHINA, [], true
);
$rossiG = null;
foreach ($blocchi['escono']['gruppi'] as $g) { if ($g['cliente'] === 'Rossi SpA') $rossiG = $g; }
uguale($rossiG['fatte'], 1, 'una segnata a mano');
uguale($rossiG['mancano'], 2, 'ne restano due');
vero($rossiG['tutte'], 'con due da fare il bottone resta');

// ── 3. "tutte" NON inverte quella gia' segnata ──────────────────────────
$n = $repo->segnaGruppo($cid, $rossi, 'consegnato', 'escono', $oggi, 42);
uguale($n, 2, 'tutte segna solo le due mancanti');

$st = $pdo->prepare('SELECT consegnato_at FROM pn_noleggi_righe WHERE id = :i');
$st->execute([':i' => $righeRossi[0]]);
vero($st->fetchColumn() !== null, 'quella segnata a mano resta segnata, non si annulla');

$st = $pdo->prepare('SELECT COUNT(*) FROM pn_noleggi_righe
                     WHERE noleggio_id = :n AND consegnato_at IS NOT NULL');
$st->execute([':n' => $rossi]);
uguale((int)$st->fetchColumn(), 3, 'adesso tutte e tre sono fuori');

// ── 4. Rifarlo non fa niente ────────────────────────────────────────────
uguale($repo->segnaGruppo($cid, $rossi, 'consegnato', 'escono', $oggi, 42), 0,
       'premerlo di nuovo non tocca niente');

// ── 5. Non tocca gli altri noleggi ──────────────────────────────────────
$st = $pdo->prepare('SELECT consegnato_at FROM pn_noleggi_righe WHERE id = :i');
$st->execute([':i' => $rigaBianchi]);
vero($st->fetchColumn() === null, 'il noleggio di Bianchi non e\' stato toccato');

// ── 6. Un'altra societa' non puo' segnare il nostro noleggio ────────────
uguale($repo->segnaGruppo(9, $bianchi, 'consegnato', 'escono', $oggi, 42), 0,
       'un\'altra societa\' non segna i nostri');

// ── 7. Una colonna inventata non segna niente ───────────────────────────
uguale($repo->segnaGruppo($cid, $bianchi, 'consegnato', 'inventata', $oggi, 42), 0,
       'una colonna che non esiste non segna niente');

// ── 8. I ritardi: il rientro si segna sulla colonna giusta ──────────────
uguale($repo->segnaGruppo($cid, $tardi, 'rientrato', 'ritardo', $oggi, 42), 1,
       'il noleggio in ritardo rientra');

// ── 9. Le autocarrate NON si raggruppano ────────────────────────────────
// Li' una prenotazione e' un mezzo solo: ogni gruppo avrebbe una scheda e
// la pagina si riempirebbe di intestazioni inutili.
$senza = App\Service\Poti\Giornata::blocchi(
    $repo->giornata($cid, $oggi), App\Service\Poti\Giornata::MACCHINA, []
);
uguale($senza['escono']['gruppi'], null, 'senza raggruppamento la chiave resta vuota');
vero(count($senza['escono']['schede']) > 0, 'ma le schede ci sono lo stesso');

esito();
