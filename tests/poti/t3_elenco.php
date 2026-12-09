<?php
declare(strict_types=1);

/**
 * L'elenco del magazzino: macchine e attrezzature insieme, con lo stato.
 *
 * La cosa che conta: quello che non si sa dov'e' sta in cima e non si
 * perde. Un mezzo che sparisce dall'elenco e' un mezzo che non cerca piu'
 * nessuno.
 */

require __DIR__ . '/comune.php';

$pdo = banco();
$cid = 7;
$mag = new App\Service\Poti\Magazzino($pdo);

$oggi = date('Y-m-d');
$fra5 = date('Y-m-d', strtotime('+5 days'));

// ── Fixture ──────────────────────────────────────────────────────────────
$dentro = macchina($pdo, $cid, 'MAT-001', 'piattaforma');
$fuori  = macchina($pdo, $cid, 'MAT-002', 'telescopico');
$boh    = macchina($pdo, $cid, 'MAT-003', 'carrello');
$gen    = attrezzatura($pdo, $cid, 'generatore', 'Gruppo 60 kVA');

// una dismessa: non si cerca piu', non deve comparire
$pdo->exec("INSERT INTO pn_macchine (group_company_id, tipo, matricola, stato)
            VALUES (7, 'piattaforma', 'VECCHIA', 'dismessa')");
// una in manutenzione: e' li', deve comparire
$pdo->exec("INSERT INTO pn_macchine (group_company_id, tipo, matricola, stato)
            VALUES (7, 'piattaforma', 'ROTTA', 'manutenzione')");

$nol = noleggio($pdo, $cid, 'Rossi SpA', 'Milano');
riga($pdo, $nol, $fuori, $oggi, $fra5);

// ── 1. Il giorno zero ───────────────────────────────────────────────────
vero(!$mag->giaPartito($cid), 'senza movimenti la pagina si apre in inventario');

$elenco = $mag->elenco($cid);
uguale(count($elenco), 5, 'cinque cose: quattro piu\' la rotta, niente dismessa');

$per = [];
foreach ($elenco as $r) { $per[$r['etichetta']] = $r; }
falso(isset($per['VECCHIA']), 'la dismessa non c\'e\'');
vero(isset($per['ROTTA']), 'quella in manutenzione c\'e\'');
vero($per['ROTTA']['manutenzione'], 'ed e\' segnata come tale');

uguale($per['MAT-002']['stato'], 'fuori', 'su noleggio in corso: fuori');
vero($per['MAT-002']['presunto'], 'ma e\' una deduzione');
uguale($per['MAT-002']['noleggio']['cliente'], 'Rossi SpA', 'e si sa da chi e\'');
uguale($per['MAT-001']['stato'], 'sconosciuto', 'senza noleggio e senza movimenti: non si sa');

// ── 2. L'attrezzatura sta nello stesso elenco ───────────────────────────
vero(isset($per['Gruppo 60 kVA']), 'il generatore sta nell\'elenco con le macchine');
uguale($per['Gruppo 60 kVA']['tipo_oggetto'], 'attrezzatura', 'ma si sa cos\'e\'');

// ── 3. Dopo l'inventario ────────────────────────────────────────────────
$mag->inventario($cid, [
    ['tipo' => 'macchina', 'id' => $dentro],
    ['tipo' => 'attrezzatura', 'id' => $gen],
], 42);
vero($mag->giaPartito($cid), 'adesso la pagina e\' quella normale');

$elenco = $mag->elenco($cid);
$per = [];
foreach ($elenco as $r) { $per[$r['etichetta']] = $r; }
uguale($per['MAT-001']['stato'], 'dentro', 'spuntata: in magazzino');
falso($per['MAT-001']['presunto'], 'e non e\' piu\' una deduzione');
uguale($per['MAT-003']['stato'], 'sconosciuto', 'non spuntata e senza noleggio: resta non si sa');

// ── 4. I conti ──────────────────────────────────────────────────────────
$c = $mag->conti($elenco);
uguale($c['dentro'], 2, 'due dentro');
uguale($c['fuori'], 1, 'una fuori');
uguale($c['sconosciuto'], 2, 'due non si sa');
uguale($c['totale'], 5, 'cinque in tutto');

// ── 5. L'ordine: prima quelle che non si trovano ────────────────────────
uguale($elenco[0]['stato'], 'sconosciuto', 'in cima c\'e\' quello che non si sa');
uguale($elenco[count($elenco) - 1]['stato'], 'dentro', 'in fondo quello che e\' li\'');

// ── 6. Ricerca e filtro ─────────────────────────────────────────────────
uguale(count($mag->elenco($cid, ['q' => 'telescopico'])), 1, 'cerca per tipo');
uguale(count($mag->elenco($cid, ['q' => 'MAT-00'])), 3, 'cerca per matricola');
uguale(count($mag->elenco($cid, ['q' => 'KVA'])), 1, 'la ricerca ignora maiuscole e minuscole');
uguale(count($mag->elenco($cid, ['stato' => 'dentro'])), 2, 'filtro per stato');
uguale(count($mag->elenco($cid, ['stato' => 'dentro', 'q' => 'kva'])), 1, 'i due insieme');

// ── 7. Un'altra societa' non vede niente di nostro ──────────────────────
uguale(count($mag->elenco(9)), 0, 'un\'altra societa\' ha il suo magazzino');

esito();
