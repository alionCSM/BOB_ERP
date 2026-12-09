<?php

declare(strict_types=1);

namespace App\Service\Poti;

use PDO;

/**
 * Il magazzino: cosa c'e' dentro, cosa e' fuori, e cosa non si sa.
 *
 * DOV'E' ADESSO E' L'ULTIMO MOVIMENTO, non una colonna di stato. Una
 * colonna va aggiornata a ogni passaggio, e il giorno che qualcuno ne
 * salta uno resta sbagliata per mesi senza che nessuno se ne accorga.
 * L'ultimo movimento invece non puo' essere sbagliato: al massimo manca, e
 * quando manca si vede.
 *
 * Da qui i tre stati, e il terzo e' quello che serve davvero:
 *
 *   DENTRO       l'ultimo movimento e' un rientro
 *   FUORI        l'ultimo movimento e' un'uscita
 *   SCONOSCIUTO  non c'e' nessun movimento
 *
 * Lo sconosciuto si divide in due. Se l'oggetto sta su un noleggio in
 * corso, lo diamo per fuori e si dice che e' una presunzione, non un
 * fatto: e' il caso di tutto il parco il giorno in cui si parte, prima che
 * il magazzino abbia segnato qualcosa. Se invece non sta su nessun
 * noleggio, non si sa dove sia — ed e' l'unico elenco di questa pagina che
 * vale la pena guardare ogni mattina. Nasconderlo vorrebbe dire che quei
 * mezzi non li cerca piu' nessuno.
 */
final class Magazzino
{
    public const MACCHINA    = 'macchina';
    public const ATTREZZATURA = 'attrezzatura';

    public const USCITA  = 'uscita';
    public const RIENTRO = 'rientro';

    public const MOTIVI = ['noleggio', 'officina', 'inventario', 'altro'];

    public const DENTRO      = 'dentro';
    public const FUORI       = 'fuori';
    public const SCONOSCIUTO = 'sconosciuto';

    public function __construct(private PDO $conn) {}

    /**
     * L'ultimo movimento di ogni oggetto, per tipo e id.
     *
     * Il pari merito si rompe sull'id e non sulla data: due segnature nello
     * stesso secondo capitano (il magazzino spunta otto macchine di
     * seguito), e senza un secondo criterio l'ordine sarebbe quello che
     * decide il database, cioe' nessuno.
     *
     * @return array<string, array<string, mixed>>  chiave "tipo:id"
     */
    public function ultimiMovimenti(int $companyId): array
    {
        $sql = "
            SELECT m.*
            FROM   pn_movimenti m
            WHERE  m.group_company_id = :cid
              AND  m.id = (
                     SELECT m2.id
                     FROM   pn_movimenti m2
                     WHERE  m2.group_company_id = m.group_company_id
                       AND  m2.oggetto_tipo = m.oggetto_tipo
                       AND  m2.oggetto_id   = m.oggetto_id
                     ORDER BY m2.quando DESC, m2.id DESC
                     LIMIT 1
                   )
        ";
        $st = $this->conn->prepare($sql);
        $st->execute([':cid' => $companyId]);

        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['oggetto_tipo'] . ':' . (int)$r['oggetto_id']] = $r;
        }
        return $out;
    }

    /**
     * Gli oggetti che oggi stanno su un noleggio in corso, per poter dare
     * per fuori quello che il magazzino non ha ancora mai segnato.
     *
     * @return array<string, array<string, mixed>>  chiave "tipo:id"
     */
    public function suNoleggioOggi(int $companyId, ?string $data = null): array
    {
        $data ??= date('Y-m-d');
        $st = $this->conn->prepare("
            SELECT r.id AS riga_id, r.macchina_id, r.data_inizio, r.data_fine,
                   n.id AS noleggio_id, n.cliente, n.luogo
            FROM   pn_noleggi_righe r
            JOIN   pn_noleggi n ON n.id = r.noleggio_id
            WHERE  n.group_company_id = :cid
              AND  n.eliminato_at IS NULL
              AND  n.stato <> 'annullato'
              AND  r.macchina_id IS NOT NULL
              AND  r.data_inizio <= :d1
              AND  r.data_fine   >= :d2
        ");
        $st->execute([':cid' => $companyId, ':d1' => $data, ':d2' => $data]);

        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[self::MACCHINA . ':' . (int)$r['macchina_id']] = $r;
        }
        return $out;
    }

    /**
     * Lo stato di un elenco di oggetti.
     *
     * @param array<int, array{tipo:string, id:int}> $oggetti
     * @return array<string, array{stato:string, presunto:bool, movimento:?array, noleggio:?array}>
     */
    public function stato(int $companyId, array $oggetti, ?string $data = null): array
    {
        $ultimi   = $this->ultimiMovimenti($companyId);
        $noleggio = $this->suNoleggioOggi($companyId, $data);

        $out = [];
        foreach ($oggetti as $o) {
            $chiave = $o['tipo'] . ':' . (int)$o['id'];
            $mov    = $ultimi[$chiave] ?? null;
            $nol    = $noleggio[$chiave] ?? null;

            if ($mov) {
                $out[$chiave] = [
                    'stato'     => $mov['verso'] === self::USCITA ? self::FUORI : self::DENTRO,
                    'presunto'  => false,
                    'movimento' => $mov,
                    'noleggio'  => $nol,
                ];
                continue;
            }

            // Mai segnato. Se sta su un noleggio in corso, e' fuori — ma lo
            // diciamo come una deduzione, non come una constatazione.
            $out[$chiave] = [
                'stato'     => $nol ? self::FUORI : self::SCONOSCIUTO,
                'presunto'  => true,
                'movimento' => null,
                'noleggio'  => $nol,
            ];
        }
        return $out;
    }

    /**
     * Segna un movimento.
     *
     * Non impedisce due uscite di fila: il magazzino a volte corregge, e un
     * sistema che rifiuta quello che e' gia' successo fa solo smettere di
     * segnare. L'incoerenza si mostra, non si blocca.
     */
    public function registra(int $companyId, array $dati): int
    {
        $tipo = (string)($dati['oggetto_tipo'] ?? '');
        if (!in_array($tipo, [self::MACCHINA, self::ATTREZZATURA], true)) {
            throw new \InvalidArgumentException('Tipo di oggetto non valido');
        }
        $verso = (string)($dati['verso'] ?? '');
        if (!in_array($verso, [self::USCITA, self::RIENTRO], true)) {
            throw new \InvalidArgumentException('Il movimento e\' un\'uscita o un rientro');
        }
        $motivo = (string)($dati['motivo'] ?? 'noleggio');
        if (!in_array($motivo, self::MOTIVI, true)) {
            $motivo = 'altro';
        }
        $oggettoId = (int)($dati['oggetto_id'] ?? 0);
        if ($oggettoId <= 0) {
            throw new \InvalidArgumentException('Manca l\'oggetto');
        }

        $st = $this->conn->prepare("
            INSERT INTO pn_movimenti
                (group_company_id, oggetto_tipo, oggetto_id, verso, quando, motivo,
                 noleggio_riga_id, trasporto_id, contaore, carburante, note, user_id)
            VALUES
                (:cid, :tipo, :oid, :verso, :quando, :motivo,
                 :riga, :trasporto, :contaore, :carburante, :note, :uid)
        ");
        $st->execute([
            ':cid'        => $companyId,
            ':tipo'       => $tipo,
            ':oid'        => $oggettoId,
            ':verso'      => $verso,
            ':quando'     => $dati['quando'] ?? date('Y-m-d H:i:s'),
            ':motivo'     => $motivo,
            ':riga'       => !empty($dati['noleggio_riga_id']) ? (int)$dati['noleggio_riga_id'] : null,
            ':trasporto'  => !empty($dati['trasporto_id']) ? (int)$dati['trasporto_id'] : null,
            ':contaore'   => isset($dati['contaore']) && $dati['contaore'] !== ''
                                 ? (float)$dati['contaore'] : null,
            ':carburante' => $dati['carburante'] ?? null,
            ':note'       => $dati['note'] ?? null,
            ':uid'        => !empty($dati['user_id']) ? (int)$dati['user_id'] : null,
        ]);

        return (int)$this->conn->lastInsertId();
    }

    /**
     * Il giorno zero: il magazzino spunta cosa ha in piazzale.
     *
     * Ogni spunta e' un rientro con motivo 'inventario'. Non si tocca
     * niente di quello che gia' c'e': se un oggetto ha gia' dei movimenti
     * si lascia stare, perche' l'inventario serve a partire, non a
     * riscrivere la storia.
     *
     * @param array<int, array{tipo:string, id:int}> $presenti
     * @return int quante righe scritte
     */
    public function inventario(int $companyId, array $presenti, int $userId, ?string $quando = null): int
    {
        $gia = $this->ultimiMovimenti($companyId);
        $n   = 0;

        $this->conn->beginTransaction();
        try {
            foreach ($presenti as $o) {
                $chiave = $o['tipo'] . ':' . (int)$o['id'];
                if (isset($gia[$chiave])) {
                    continue;
                }
                $this->registra($companyId, [
                    'oggetto_tipo' => $o['tipo'],
                    'oggetto_id'   => (int)$o['id'],
                    'verso'        => self::RIENTRO,
                    'motivo'       => 'inventario',
                    'quando'       => $quando ?? date('Y-m-d H:i:s'),
                    'note'         => 'Inventario di partenza',
                    'user_id'      => $userId,
                    'contaore'     => null,
                ]);
                $n++;
            }
            $this->conn->commit();
        } catch (\Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }

        return $n;
    }

    /**
     * La storia di un oggetto, dal piu' recente.
     *
     * @return array<int, array<string, mixed>>
     */
    public function storia(int $companyId, string $tipo, int $oggettoId, int $quanti = 50): array
    {
        $st = $this->conn->prepare("
            SELECT m.*,
                   COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), ''),
                            u.username) AS chi
            FROM   pn_movimenti m
            LEFT JOIN bb_users u ON u.id = m.user_id
            WHERE  m.group_company_id = :cid
              AND  m.oggetto_tipo = :tipo
              AND  m.oggetto_id   = :oid
            ORDER BY m.quando DESC, m.id DESC
            LIMIT  " . max(1, min(500, $quanti)) . "
        ");
        $st->execute([':cid' => $companyId, ':tipo' => $tipo, ':oid' => $oggettoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
