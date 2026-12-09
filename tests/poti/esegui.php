<?php
declare(strict_types=1);

/** Fa girare tutti i test del modulo Poti. */

$file = glob(__DIR__ . '/t*.php');
sort($file);

$falliti = 0;
foreach ($file as $f) {
    echo basename($f) . "\n";
    passthru(PHP_BINARY . ' ' . escapeshellarg($f), $codice);
    if ($codice !== 0) {
        $falliti++;
    }
    echo "\n";
}

if ($falliti) {
    echo "$falliti file con problemi.\n";
    exit(1);
}
echo "Tutto a posto.\n";
