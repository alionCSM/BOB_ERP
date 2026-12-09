<?php
declare(strict_types=1);

/**
 * L'impalcatura dei test Poti: database di prova, fixture, asserzioni.
 *
 * Lo schema nasce dalle MIGRAZIONI VERE, non da CREATE TABLE scritte a
 * mano: uno schema scritto a mano diverge da quello di produzione, e un
 * test che passa su uno schema sbagliato non dimostra niente. Si riusa il
 * mini-Phinx dei test della Zone, che esiste perche' qui vendor/ non c'e'.
 *
 * Il database si ricrea da zero a ogni esecuzione. Serve MariaDB in
 * ascolto sulla porta di prova: vedi tests/poti/README.md.
 */

require_once __DIR__ . '/../zone/miniphinx.php';

// Le classi del modulo: autoload a mano, perche' qui vendor/ non c'e'
// e quindi non c'e' la classmap di Composer.
spl_autoload_register(static function (string $classe): void {
    if (!str_starts_with($classe, 'App\\')) {
        return;
    }
    $file = __DIR__ . '/../../src/'
          . str_replace('\\', '/', substr($classe, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

const PORTA_PROVA = 3307;
const DB_PROVA    = 'pn_test';

$GLOBALS['pn_ok']     = 0;
$GLOBALS['pn_errori'] = [];

function banco(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }

    $dsn = 'mysql:host=127.0.0.1;port=' . PORTA_PROVA . ';charset=utf8mb4';
    try {
        $radice = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Throwable $e) {
        fwrite(STDERR, "Nessun MariaDB sulla porta " . PORTA_PROVA . ".\n"
            . "Avvialo come spiegato in tests/poti/README.md\n");
        exit(2);
    }

    $radice->exec('DROP DATABASE IF EXISTS ' . DB_PROVA);
    $radice->exec('CREATE DATABASE ' . DB_PROVA . ' CHARACTER SET utf8mb4');

    $pdo = new PDO($dsn . ';dbname=' . DB_PROVA, 'root', '', [
        PDO::ATTR_ERRMODE           => PDO::ERRMODE_EXCEPTION,
        // come in produzione: un segnaposto non si puo' ripetere
        PDO::ATTR_EMULATE_PREPARES  => false,
    ]);

    schema($pdo);
    return $pdo;
}

/** Le tabelle: quelle di BOB che servono, piu' le migrazioni Poti vere. */
function schema(PDO $pdo): void
{
    // bb_users non nasce da una migrazione Phinx: e' piu' vecchia di Phinx.
    // Qui bastano le colonne che il modulo legge davvero.
    $pdo->exec("
        CREATE TABLE bb_users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(80) NOT NULL,
            first_name VARCHAR(80) NULL,
            last_name VARCHAR(80) NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'worker',
            active CHAR(1) NOT NULL DEFAULT 'Y',
            removed CHAR(1) NOT NULL DEFAULT 'N'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("INSERT INTO bb_users (id, username, first_name, last_name)
                VALUES (42, 'magazzino', 'Luca', 'Bianchi')");

    foreach (migrazioniPoti() as $file) {
        $prima  = get_declared_classes();
        require_once $file;
        $nuove  = array_values(array_diff(get_declared_classes(), $prima));
        if (!$nuove) {
            continue;   // gia' caricata da un altro test nello stesso processo
        }
        $m = new $nuove[0]();
        $m->pdo = $pdo;
        $m->up();
    }
}

/**
 * Le migrazioni del modulo, scelte per CONTENUTO e non per nome del file.
 *
 * Sceglierle dal nome e' gia' costato caro una volta: due migrazioni nuove
 * non entravano nello schema di prova e i test passavano su tabelle che in
 * produzione erano diverse.
 */
function migrazioniPoti(): array
{
    $trovate = [];
    foreach (glob(__DIR__ . '/../../db/migrations/*.php') as $f) {
        $testo = (string)file_get_contents($f);
        if (preg_match('/\bpn_[a-z_]+/', $testo)) {
            $trovate[] = $f;
        }
    }
    sort($trovate);
    return $trovate;
}

// ── Fixture ──────────────────────────────────────────────────────────────

function macchina(PDO $pdo, int $cid, string $matricola, string $tipo = 'piattaforma'): int
{
    $st = $pdo->prepare('INSERT INTO pn_macchine (group_company_id, tipo, matricola)
                         VALUES (:c, :t, :m)');
    $st->execute([':c' => $cid, ':t' => $tipo, ':m' => $matricola]);
    return (int)$pdo->lastInsertId();
}

function attrezzatura(PDO $pdo, int $cid, string $tipo, string $nome): int
{
    $st = $pdo->prepare('INSERT INTO pn_attrezzature (group_company_id, tipo, nome)
                         VALUES (:c, :t, :n)');
    $st->execute([':c' => $cid, ':t' => $tipo, ':n' => $nome]);
    return (int)$pdo->lastInsertId();
}

function noleggio(PDO $pdo, int $cid, string $cliente, string $luogo): int
{
    $st = $pdo->prepare('INSERT INTO pn_noleggi (group_company_id, cliente, luogo)
                         VALUES (:c, :cl, :l)');
    $st->execute([':c' => $cid, ':cl' => $cliente, ':l' => $luogo]);
    return (int)$pdo->lastInsertId();
}

function riga(PDO $pdo, int $noleggioId, ?int $macchinaId, string $dal, string $al): int
{
    $st = $pdo->prepare('INSERT INTO pn_noleggi_righe
                         (noleggio_id, macchina_id, data_inizio, data_fine)
                         VALUES (:n, :m, :d, :a)');
    $st->execute([':n' => $noleggioId, ':m' => $macchinaId, ':d' => $dal, ':a' => $al]);
    return (int)$pdo->lastInsertId();
}

// ── Asserzioni ───────────────────────────────────────────────────────────

function uguale($avuto, $atteso, string $cosa): void
{
    if ($avuto === $atteso) {
        $GLOBALS['pn_ok']++;
        return;
    }
    $GLOBALS['pn_errori'][] = sprintf(
        "%s\n      atteso: %s\n      avuto:  %s",
        $cosa, var_export($atteso, true), var_export($avuto, true)
    );
}

function vero($v, string $cosa): void  { uguale((bool)$v, true, $cosa); }
function falso($v, string $cosa): void { uguale((bool)$v, false, $cosa); }

/** Si aspetta che la chiamata fallisca: un rifiuto che non arriva e' un buco. */
function rifiuta(callable $f, string $cosa): void
{
    try {
        $f();
    } catch (Throwable $e) {
        $GLOBALS['pn_ok']++;
        return;
    }
    $GLOBALS['pn_errori'][] = "$cosa: accettato, doveva essere rifiutato";
}

function esito(): void
{
    $n = $GLOBALS['pn_ok'];
    $e = $GLOBALS['pn_errori'];
    if (!$e) {
        echo "  $n controlli, tutto a posto\n";
        return;
    }
    echo "  $n a posto, " . count($e) . " NO:\n";
    foreach ($e as $x) {
        echo "    - $x\n";
    }
    exit(1);
}
