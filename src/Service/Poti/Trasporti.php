<?php

declare(strict_types=1);

namespace App\Service\Poti;

use PDO;

/**
 * Il libro dei trasporti.
 *
 * LE QUATTRO DATE STANNO QUI. Partenza, consegna, ritiro e rientro non
 * sono quattro colonne sulla riga di noleggio: sono due viaggi, ognuno con
 * una partenza e un arrivo.
 *
 *   andata   parte dal magazzino  -> arriva dal cliente   (partenza, consegna)
 *   ritorno  parte dal cliente    -> arriva in magazzino  (ritiro,  rientro)
 *
 * Tenerle come colonne vorrebbe dire scriverle due volte, qui e sul
 * viaggio, e vederle divergere il primo giorno che un camion parte in
 * ritardo.
 *
 * UN VIAGGIO PORTA PIU' COSE, e nello stesso giro ne consegna una e ne
 * ritira un'altra: e' il caso normale, non l'eccezione.
 *
 * IL MAGAZZINO SI AGGIORNA DA SOLO. Quando un viaggio parte con delle
 * consegne, quei mezzi sono usciti; quando torna con dei ritiri, quei
 * mezzi sono rientrati. I movimenti li scrive questo servizio, non il
 * magazziniere una seconda volta: una doppia scrittura la si salta, e i
 * due elenchi iniziano a raccontare cose diverse.
 */
final class Trasporti
{
    public const NOSTRO  = 'nostro';
    public const ESTERNO = 'esterno';

    public const CONSEGNA = 'consegna';
    public const RITIRO   = 'ritiro';

    public const PROGRAMMATO = 'programmato';
    public const IN_CORSO    = 'in_corso';
    public const FATTO       = 'fatto';
    public const ANNULLATO   = 'annullato';

    public const STATI = [self::PROGRAMMATO, self::IN_CORSO, self::FATTO, self::ANNULLATO];

    public function __construct(private PDO $conn) {}

    // ── Leggere ─────────────────────────────────────────────────────────

    /**
     * I viaggi di un periodo, con sopra quello che portano.
     *
     * @return array<int, array<string, mixed>>
     */
    public function elenco(int $companyId, string $dal, string $al, bool $conAnnullati = false): array
    {
        $st = $this->conn->prepare("
            SELECT t.*,
                   c.targa AS camion_targa, c.nome AS camion_nome,
                   COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), ''),
                            u.username) AS autista
            FROM   pn_trasporti t
            LEFT JOIN pn_camion c ON c.id = t.camion_id
            LEFT JOIN bb_users  u ON u.id = t.autista_user_id
            WHERE  t.group_company_id = :cid
              AND  t.eliminato_at IS NULL
              AND  t.data BETWEEN :dal AND :al
              " . ($conAnnullati ? '' : "AND t.stato <> 'annullato'") . "
            ORDER BY t.data ASC, t.ora IS NULL, t.ora ASC, t.id ASC
        ");
        $st->execute([':cid' => $companyId, ':dal' => $dal, ':al' => $al]);
        $viaggi = $st->fetchAll(PDO::FETCH_ASSOC);

        if (!$viaggi) {
            return [];
        }

        $righe = $this->righeDi(array_map(static fn(array $t): int => (int)$t['id'], $viaggi));
        foreach ($viaggi as &$t) {
            $t['righe'] = $righe[(int)$t['id']] ?? [];
            $t['quante'] = count($t['righe']);
        }
        unset($t);

        return $viaggi;
    }

    /** Un viaggio solo, con le sue righe. */
    public function trova(int $companyId, int $id): ?array
    {
        $st = $this->conn->prepare("
            SELECT * FROM pn_trasporti
            WHERE id = :id AND group_company_id = :cid AND eliminato_at IS NULL
        ");
        $st->execute([':id' => $id, ':cid' => $companyId]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) {
            return null;
        }
        $t['righe'] = $this->righeDi([$id])[$id] ?? [];
        return $t;
    }

    /**
     * Cosa c'e' su ogni viaggio, gia' con il nome del mezzo e dove va.
     *
     * @param int[] $trasportoIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function righeDi(array $trasportoIds): array
    {
        if (!$trasportoIds) {
            return [];
        }
        $segni = [];
        $par   = [];
        foreach (array_values($trasportoIds) as $i => $id) {
            $segni[] = ":t$i";
            $par[":t$i"] = (int)$id;
        }

        // Il mezzo si prende dalla riga di noleggio dove c'e', altrimenti
        // dall'oggetto indicato a mano (un viaggio per l'officina non ha
        // un noleggio dietro).
        $st = $this->conn->prepare("
            SELECT tr.*,
                   n.cliente, n.luogo,
                   r.data_inizio, r.data_fine, r.mezzo_esterno, r.fornitore,
                   COALESCE(NULLIF(m.numero, ''), m.matricola, mo.numero, mo.matricola,
                            a.codice, a.nome, r.mezzo_esterno) AS mezzo,
                   COALESCE(m.tipo, mo.tipo, a.tipo) AS mezzo_tipo
            FROM   pn_trasporti_righe tr
            LEFT JOIN pn_noleggi_righe r  ON r.id = tr.noleggio_riga_id
            LEFT JOIN pn_noleggi       n  ON n.id = r.noleggio_id
            LEFT JOIN pn_macchine      m  ON m.id = r.macchina_id
            LEFT JOIN pn_macchine      mo ON tr.oggetto_tipo = 'macchina'
                                         AND mo.id = tr.oggetto_id
            LEFT JOIN pn_attrezzature  a  ON tr.oggetto_tipo = 'attrezzatura'
                                         AND a.id = tr.oggetto_id
            WHERE  tr.trasporto_id IN (" . implode(',', $segni) . ")
            ORDER BY tr.verso ASC, mezzo ASC
        ");
        $st->execute($par);

        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['trasporto_id']][] = $r;
        }
        return $out;
    }

    /**
     * Le quattro date di una macchina noleggiata.
     *
     * Vuote finche' il viaggio non e' stato segnato: una data prevista
     * messa al posto di una vera farebbe credere che il mezzo sia partito.
     *
     * @return array{partenza:?string, consegna:?string, ritiro:?string, rientro:?string}
     */
    public function dateRiga(int $companyId, int $noleggioRigaId): array
    {
        $st = $this->conn->prepare("
            SELECT tr.verso, t.partito_at, t.arrivato_at
            FROM   pn_trasporti_righe tr
            JOIN   pn_trasporti t ON t.id = tr.trasporto_id
            WHERE  tr.noleggio_riga_id = :r
              AND  t.group_company_id = :cid
              AND  t.eliminato_at IS NULL
              AND  t.stato <> 'annullato'
            ORDER BY t.data ASC, t.id ASC
        ");
        $st->execute([':r' => $noleggioRigaId, ':cid' => $companyId]);

        $date = ['partenza' => null, 'consegna' => null, 'ritiro' => null, 'rientro' => null];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
            if ($v['verso'] === self::CONSEGNA) {
                $date['partenza'] ??= $v['partito_at'];
                $date['consegna'] ??= $v['arrivato_at'];
            } else {
                $date['ritiro']  ??= $v['partito_at'];
                $date['rientro'] ??= $v['arrivato_at'];
            }
        }
        return $date;
    }

    /**
     * Le righe di noleggio che un viaggio non ce l'hanno ancora.
     *
     * E' la lista da cui l'ufficio costruisce la giornata dei camion: ogni
     * macchina va portata e riportata, e se nessuno se ne accorge il mezzo
     * resta in cantiere a noleggio finito.
     *
     * @return array<int, array<string, mixed>>
     */
    public function daProgrammare(int $companyId, string $dal, string $al): array
    {
        $st = $this->conn->prepare("
            SELECT r.id AS riga_id, r.data_inizio, r.data_fine,
                   n.id AS noleggio_id, n.cliente, n.luogo,
                   COALESCE(NULLIF(m.numero, ''), m.matricola, r.mezzo_esterno) AS mezzo,
                   m.tipo AS mezzo_tipo,
                   EXISTS (SELECT 1 FROM pn_trasporti_righe tr
                           JOIN pn_trasporti t ON t.id = tr.trasporto_id
                           WHERE tr.noleggio_riga_id = r.id AND tr.verso = 'consegna'
                             AND t.eliminato_at IS NULL AND t.stato <> 'annullato') AS ha_consegna,
                   EXISTS (SELECT 1 FROM pn_trasporti_righe tr
                           JOIN pn_trasporti t ON t.id = tr.trasporto_id
                           WHERE tr.noleggio_riga_id = r.id AND tr.verso = 'ritiro'
                             AND t.eliminato_at IS NULL AND t.stato <> 'annullato') AS ha_ritiro
            FROM   pn_noleggi_righe r
            JOIN   pn_noleggi n ON n.id = r.noleggio_id
            LEFT JOIN pn_macchine m ON m.id = r.macchina_id
            WHERE  n.group_company_id = :cid
              AND  n.eliminato_at IS NULL
              AND  n.stato <> 'annullato'
              AND  (r.data_inizio BETWEEN :dal1 AND :al1
                 OR r.data_fine   BETWEEN :dal2 AND :al2)
            ORDER BY r.data_inizio ASC, n.cliente ASC
        ");
        $st->execute([
            ':cid' => $companyId,
            ':dal1' => $dal, ':al1' => $al,
            ':dal2' => $dal, ':al2' => $al,
        ]);

        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Una riga puo' avere da programmare l'andata, il ritorno o
            // tutte e due: ne esce una voce per ciascuna, perche' sono due
            // viaggi diversi e spesso con due camion diversi.
            if (!$r['ha_consegna'] && $r['data_inizio'] >= $dal && $r['data_inizio'] <= $al) {
                $out[] = ['verso' => self::CONSEGNA, 'quando' => $r['data_inizio']] + $r;
            }
            if (!$r['ha_ritiro'] && $r['data_fine'] >= $dal && $r['data_fine'] <= $al) {
                $out[] = ['verso' => self::RITIRO, 'quando' => $r['data_fine']] + $r;
            }
        }

        usort($out, static fn(array $a, array $b): int
            => [$a['quando'], $a['cliente']] <=> [$b['quando'], $b['cliente']]);

        return $out;
    }

    // ── Scrivere ────────────────────────────────────────────────────────

    /**
     * Crea o aggiorna un viaggio, con il suo carico.
     *
     * Le righe si riscrivono per intero a ogni salvataggio: tenere il
     * conto di quali sono cambiate, dal modulo di una pagina, e' il modo
     * piu' sicuro per perderne una.
     *
     * @param array<string, mixed> $dati
     * @param array<int, array{verso:string, noleggio_riga_id?:int, oggetto_tipo?:string, oggetto_id?:int, note?:string}> $righe
     */
    public function salva(int $companyId, array $dati, array $righe, int $userId): int
    {
        $tipo = ($dati['tipo'] ?? '') === self::ESTERNO ? self::ESTERNO : self::NOSTRO;
        $data = (string)($dati['data'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            throw new \InvalidArgumentException('Data del viaggio non valida');
        }
        $stato = in_array($dati['stato'] ?? '', self::STATI, true)
            ? (string)$dati['stato'] : self::PROGRAMMATO;

        // Un viaggio senza niente sopra non e' un viaggio: sarebbe una riga
        // in agenda che nessuno sa cosa debba portare.
        $righe = $this->righeValide($righe);
        if (!$righe) {
            throw new \InvalidArgumentException('Indicare almeno un mezzo da trasportare');
        }

        $campi = [
            ':cid'   => $companyId,
            ':data'  => $data,
            ':ora'   => ($dati['ora'] ?? '') !== '' ? (string)$dati['ora'] : null,
            ':tipo'  => $tipo,
            ':cam'   => $tipo === self::NOSTRO && !empty($dati['camion_id'])
                            ? (int)$dati['camion_id'] : null,
            ':aut'   => $tipo === self::NOSTRO && !empty($dati['autista_user_id'])
                            ? (int)$dati['autista_user_id'] : null,
            ':vet'   => $tipo === self::ESTERNO ? (trim((string)($dati['vettore'] ?? '')) ?: null) : null,
            ':conv'  => $tipo === self::ESTERNO
                            ? (trim((string)($dati['contratto_vettore'] ?? '')) ?: null) : null,
            ':costo' => ($dati['costo'] ?? '') !== '' ? (float)$dati['costo'] : null,
            ':stato' => $stato,
            ':note'  => trim((string)($dati['note'] ?? '')) ?: null,
        ];

        $id = (int)($dati['id'] ?? 0);

        $this->conn->beginTransaction();
        try {
            if ($id > 0) {
                if (!$this->trova($companyId, $id)) {
                    throw new \RuntimeException('Viaggio non trovato');
                }
                $st = $this->conn->prepare("
                    UPDATE pn_trasporti
                    SET    data = :data, ora = :ora, tipo = :tipo,
                           camion_id = :cam, autista_user_id = :aut,
                           vettore = :vet, contratto_vettore = :conv, costo = :costo,
                           stato = :stato, note = :note
                    WHERE  id = :id AND group_company_id = :cid
                ");
                $st->execute($campi + [':id' => $id]);

                $this->conn->prepare('DELETE FROM pn_trasporti_righe WHERE trasporto_id = :t')
                           ->execute([':t' => $id]);
            } else {
                $st = $this->conn->prepare("
                    INSERT INTO pn_trasporti
                        (group_company_id, data, ora, tipo, camion_id, autista_user_id,
                         vettore, contratto_vettore, costo, stato, note, created_by)
                    VALUES (:cid, :data, :ora, :tipo, :cam, :aut,
                            :vet, :conv, :costo, :stato, :note, :uid)
                ");
                $st->execute($campi + [':uid' => $userId]);
                $id = (int)$this->conn->lastInsertId();
            }

            $ins = $this->conn->prepare("
                INSERT INTO pn_trasporti_righe
                    (trasporto_id, noleggio_riga_id, oggetto_tipo, oggetto_id, verso, note)
                VALUES (:t, :r, :ot, :oi, :v, :n)
            ");
            foreach ($righe as $r) {
                $ins->execute([
                    ':t'  => $id,
                    ':r'  => $r['noleggio_riga_id'],
                    ':ot' => $r['oggetto_tipo'],
                    ':oi' => $r['oggetto_id'],
                    ':v'  => $r['verso'],
                    ':n'  => $r['note'],
                ]);
            }

            $this->conn->commit();
        } catch (\Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }

        return $id;
    }

    /**
     * Le righe buone, ripulite.
     *
     * Una riga deve dire COSA si porta: o una riga di noleggio, o un
     * oggetto. Senza, sul camion ci sarebbe un posto occupato da niente.
     *
     * @return array<int, array<string, mixed>>
     */
    private function righeValide(array $righe): array
    {
        $out  = [];
        $viste = [];
        foreach ($righe as $r) {
            $verso = ($r['verso'] ?? '') === self::RITIRO ? self::RITIRO : self::CONSEGNA;
            $rigaId = !empty($r['noleggio_riga_id']) ? (int)$r['noleggio_riga_id'] : null;
            $oTipo  = in_array($r['oggetto_tipo'] ?? '', [Magazzino::MACCHINA, Magazzino::ATTREZZATURA], true)
                        ? (string)$r['oggetto_tipo'] : null;
            $oId    = !empty($r['oggetto_id']) ? (int)$r['oggetto_id'] : null;

            if ($rigaId === null && ($oTipo === null || $oId === null)) {
                continue;
            }
            // Lo stesso mezzo nello stesso verso due volte sullo stesso
            // camion e' un doppio clic, non due mezzi.
            $chiave = $verso . '|' . ($rigaId ?? $oTipo . ':' . $oId);
            if (isset($viste[$chiave])) {
                continue;
            }
            $viste[$chiave] = true;

            $out[] = [
                'verso'            => $verso,
                'noleggio_riga_id' => $rigaId,
                'oggetto_tipo'     => $rigaId === null ? $oTipo : null,
                'oggetto_id'       => $rigaId === null ? $oId : null,
                'note'             => trim((string)($r['note'] ?? '')) ?: null,
            ];
        }
        return $out;
    }

    /**
     * Il viaggio parte, o arriva.
     *
     * Qui si scrivono anche i movimenti di magazzino: alla partenza escono
     * le consegne, all'arrivo rientrano i ritiri. Il magazziniere non deve
     * segnarlo una seconda volta — una doppia scrittura la si salta, e i
     * due elenchi cominciano a dire cose diverse.
     *
     * E si riempiono consegnato_at e rientrato_at sulla riga di noleggio,
     * che e' quello che guarda la pagina della giornata. Solo se sono
     * vuoti: se qualcuno ha gia' segnato a mano, ha visto il mezzo, e
     * quello che ha visto vale piu' di quello che deduciamo.
     *
     * @param string $cosa 'partito' | 'arrivato'
     */
    public function segna(int $companyId, int $id, string $cosa, int $userId): bool
    {
        if (!in_array($cosa, ['partito', 'arrivato'], true)) {
            return false;
        }
        $t = $this->trova($companyId, $id);
        if (!$t || $t['stato'] === self::ANNULLATO) {
            return false;
        }

        $campo  = $cosa . '_at';
        $chi    = $cosa . '_da';
        $adesso = date('Y-m-d H:i:s');

        // Partito accende il viaggio, arrivato lo chiude. Lo stato si
        // ricava dal fatto, non si sceglie a parte: due posti dove dire la
        // stessa cosa vuol dire due posti dove dirla diversa.
        $stato = $cosa === 'partito' ? self::IN_CORSO : self::FATTO;

        $this->conn->beginTransaction();
        try {
            $st = $this->conn->prepare("
                UPDATE pn_trasporti
                SET    {$campo} = :q, {$chi} = :u, stato = :s
                WHERE  id = :id AND group_company_id = :cid AND {$campo} IS NULL
            ");
            $st->execute([':q' => $adesso, ':u' => $userId, ':s' => $stato,
                          ':id' => $id, ':cid' => $companyId]);

            // Gia' segnato: non si riscrive e non si rifanno i movimenti.
            if ($st->rowCount() === 0) {
                $this->conn->rollBack();
                return false;
            }

            $verso = $cosa === 'partito' ? self::CONSEGNA : self::RITIRO;
            $mov   = new Magazzino($this->conn);

            foreach ($t['righe'] as $r) {
                if ($r['verso'] !== $verso) {
                    continue;
                }
                [$oTipo, $oId] = $this->oggettoDi($r);
                if ($oTipo !== null && $oId !== null) {
                    $mov->registra($companyId, [
                        'oggetto_tipo'     => $oTipo,
                        'oggetto_id'       => $oId,
                        'verso'            => $cosa === 'partito' ? Magazzino::USCITA : Magazzino::RIENTRO,
                        'motivo'           => $r['noleggio_riga_id'] ? 'noleggio' : 'altro',
                        'quando'           => $adesso,
                        'noleggio_riga_id' => $r['noleggio_riga_id'] ?: null,
                        'trasporto_id'     => $id,
                        'user_id'          => $userId,
                    ]);
                }
            }

            // consegnato_at / rientrato_at sulla riga di noleggio: la
            // consegna al cliente e' l'ARRIVO dell'andata, il rientro e'
            // l'ARRIVO del ritorno. Tutti e due all'arrivo, quindi.
            if ($cosa === 'arrivato') {
                $this->allineaNoleggio($companyId, $t['righe'], $userId, $adesso);
            }

            $this->conn->commit();
        } catch (\Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }

        return true;
    }

    /**
     * Che oggetto c'e' su una riga di trasporto.
     *
     * @return array{0:?string, 1:?int}
     */
    private function oggettoDi(array $r): array
    {
        if (!empty($r['oggetto_tipo']) && !empty($r['oggetto_id'])) {
            return [(string)$r['oggetto_tipo'], (int)$r['oggetto_id']];
        }
        if (empty($r['noleggio_riga_id'])) {
            return [null, null];
        }
        // Una riga di sotto-noleggio non ha una macchina nostra: il mezzo
        // non entra ne' esce dal nostro magazzino, quindi niente movimento.
        $st = $this->conn->prepare('SELECT macchina_id FROM pn_noleggi_righe WHERE id = :r');
        $st->execute([':r' => (int)$r['noleggio_riga_id']]);
        $m = $st->fetchColumn();

        return $m ? [Magazzino::MACCHINA, (int)$m] : [null, null];
    }

    /** Riempie consegnato_at / rientrato_at, senza toccare quelli gia' scritti. */
    private function allineaNoleggio(int $companyId, array $righe, int $userId, string $quando): void
    {
        foreach ($righe as $r) {
            if (empty($r['noleggio_riga_id'])) {
                continue;
            }
            $campo = $r['verso'] === self::CONSEGNA ? 'consegnato' : 'rientrato';
            $st = $this->conn->prepare("
                UPDATE pn_noleggi_righe r
                JOIN   pn_noleggi n ON n.id = r.noleggio_id
                SET    r.{$campo}_at = :q, r.{$campo}_da = :u
                WHERE  r.id = :r AND n.group_company_id = :cid AND r.{$campo}_at IS NULL
            ");
            $st->execute([':q' => $quando, ':u' => $userId,
                          ':r' => (int)$r['noleggio_riga_id'], ':cid' => $companyId]);
        }
    }

    /**
     * Annulla un viaggio.
     *
     * Non lo cancella: un viaggio fatto e poi sparito lascia dei movimenti
     * di magazzino senza piu' niente che li spieghi. Si segna annullato e
     * resta nel libro.
     */
    public function annulla(int $companyId, int $id): bool
    {
        $st = $this->conn->prepare("
            UPDATE pn_trasporti SET stato = 'annullato'
            WHERE  id = :id AND group_company_id = :cid AND eliminato_at IS NULL
        ");
        $st->execute([':id' => $id, ':cid' => $companyId]);
        return $st->rowCount() > 0;
    }

    // ── I camion ────────────────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    public function camion(int $companyId, bool $soloAttivi = true): array
    {
        $st = $this->conn->prepare('
            SELECT * FROM pn_camion
            WHERE  group_company_id = :cid' . ($soloAttivi ? ' AND attivo = 1' : '') . '
            ORDER BY attivo DESC, nome IS NULL, nome ASC, targa ASC
        ');
        $st->execute([':cid' => $companyId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Chi puo' guidare: gli utenti della societa'.
     *
     * Non c'e' un elenco di autisti separato e non lo si fa: sarebbero due
     * anagrafiche da tenere allineate per quattro nomi. Chi guida e' un
     * utente di BOB, e se cambia squadra lo si cambia in un posto solo.
     *
     * @return array<int, array{id:int, nome:string}>
     */
    public function autisti(int $companyId): array
    {
        $st = $this->conn->prepare("
            SELECT u.id,
                   COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), ''),
                            u.username) AS nome
            FROM   bb_users u
            JOIN   bb_user_companies uc ON uc.user_id = u.id
            WHERE  uc.group_company_id = :cid
              AND  u.active = 'Y' AND u.removed = 'N'
            ORDER BY nome ASC
        ");
        $st->execute([':cid' => $companyId]);

        return array_map(
            static fn(array $r): array => ['id' => (int)$r['id'], 'nome' => (string)$r['nome']],
            $st->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function salvaCamion(int $companyId, array $dati): int
    {
        $targa = strtoupper(trim((string)($dati['targa'] ?? '')));
        if ($targa === '') {
            throw new \InvalidArgumentException('La targa e\' obbligatoria');
        }

        $campi = [
            ':cid'   => $companyId,
            ':targa' => $targa,
            ':nome'  => trim((string)($dati['nome'] ?? '')) ?: null,
            ':port'  => ($dati['portata_kg'] ?? '') !== '' ? (int)$dati['portata_kg'] : null,
            ':note'  => trim((string)($dati['note'] ?? '')) ?: null,
            ':att'   => !empty($dati['attivo']) ? 1 : 0,
        ];

        $id = (int)($dati['id'] ?? 0);
        if ($id > 0) {
            $st = $this->conn->prepare('
                UPDATE pn_camion
                SET    targa = :targa, nome = :nome, portata_kg = :port,
                       note = :note, attivo = :att
                WHERE  id = :id AND group_company_id = :cid
            ');
            $st->execute($campi + [':id' => $id]);
            return $id;
        }

        $st = $this->conn->prepare('
            INSERT INTO pn_camion (group_company_id, targa, nome, portata_kg, note, attivo)
            VALUES (:cid, :targa, :nome, :port, :note, :att)
        ');
        $st->execute($campi);
        return (int)$this->conn->lastInsertId();
    }
}
