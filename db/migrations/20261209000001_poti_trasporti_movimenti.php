<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Poti Noleggi: i trasporti e i movimenti di magazzino.
 *
 * Nasce da un fatto fisico: l'ufficio e il magazzino non stanno piu' nello
 * stesso posto. Finche' stavano insieme bastava il contratto, perche' chi
 * firmava vedeva anche il piazzale. Adesso no: il contratto dice quando il
 * noleggio finisce, non quando il mezzo e' tornato dentro, e le due cose
 * non coincidono mai.
 *
 * LE QUATTRO DATE. Partenza, consegna, ritiro, rientro non sono quattro
 * colonne: sono DUE VIAGGI, ognuno con una partenza e un arrivo. Messe
 * come colonne sulla riga di noleggio verrebbero scritte due volte — una
 * qui e una sul viaggio — e divergerebbero il primo giorno in cui un
 * camion parte in ritardo. Quindi stanno sul trasporto, e la riga le
 * legge.
 *
 * Un viaggio porta piu' di una macchina, e spesso nello stesso giro ne
 * consegna una e ne ritira un'altra: per questo pn_trasporti_righe.
 *
 * I MOVIMENTI sono eventi, non due date. Un mezzo durante un noleggio puo'
 * uscire e rientrare piu' volte — si guasta e lo si sostituisce — e in
 * futuro esce anche per l'officina o per un collaudo, che con un noleggio
 * non c'entrano. Con due colonne niente di tutto questo si puo' scrivere.
 *
 * L'OGGETTO e' generico (tipo + id) perche' dal magazzino non escono solo
 * macchine: box ufficio, generatori, e quello che verra'. I cestelli no:
 * sono autocarrate e stanno nel loro modulo.
 *
 * Niente foreign key: in produzione l'utente del database non ha il
 * permesso REFERENCES. Si usano gli indici.
 */
final class PotiTrasportiMovimenti extends AbstractMigration
{
    public function up(): void
    {
        $this->camion();
        $this->attrezzature();
        $this->trasporti();
        $this->trasportiRighe();
        $this->movimenti();
    }

    /**
     * I camion di Poti.
     *
     * Non si riusa bb_fleet_vehicles: quella tabella non ha la societa' —
     * e' la flotta del consorzio — e intorno le stanno carte carburante,
     * telepass e assegnazioni agli operai, che qui non servono. Metterci
     * dentro i camion di Poti vorrebbe dire aggiungere la societa' a sei
     * tabelle in produzione per due righe.
     */
    private function camion(): void
    {
        if ($this->hasTable('pn_camion')) {
            return;
        }
        $this->table('pn_camion', ['id' => true, 'primary_key' => 'id'])
            ->addColumn('group_company_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('targa',      'string',  ['limit' => 16, 'null' => false])
            // come lo chiamano in magazzino: "il piccolo", "il bilico"
            ->addColumn('nome',       'string',  ['limit' => 60, 'null' => true])
            ->addColumn('portata_kg', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('note',       'text',    ['null' => true])
            ->addColumn('attivo',     'boolean', ['null' => false, 'default' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['group_company_id', 'targa'], ['unique' => true, 'name' => 'uq_camion_targa'])
            ->addIndex(['group_company_id', 'attivo'], ['name' => 'idx_camion_attivi'])
            ->create();
    }

    /**
     * Quello che esce dal magazzino e non e' una macchina: box ufficio,
     * generatori. Tabella sua e non una riga in pn_macchine, perche' una
     * macchina ha matricola, altezza e portata, si noleggia a giorni e
     * finisce nella disponibilita': un generatore no.
     */
    private function attrezzature(): void
    {
        if ($this->hasTable('pn_attrezzature')) {
            return;
        }
        $this->table('pn_attrezzature', ['id' => true, 'primary_key' => 'id'])
            ->addColumn('group_company_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('tipo',   'string', ['limit' => 60, 'null' => false,
                                             'comment' => 'Box ufficio, generatore, ...'])
            ->addColumn('nome',   'string', ['limit' => 120, 'null' => false])
            // non tutto ha una matricola: un box ufficio spesso no
            ->addColumn('codice', 'string', ['limit' => 40, 'null' => true])
            ->addColumn('note',   'text',   ['null' => true])
            ->addColumn('stato',  'string', ['limit' => 20, 'null' => false, 'default' => 'attiva',
                                             'comment' => 'attiva | manutenzione | dismessa'])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['group_company_id', 'tipo'], ['name' => 'idx_attr_tipo'])
            ->addIndex(['group_company_id', 'stato'], ['name' => 'idx_attr_stato'])
            ->create();
    }

    /** Il libro dei trasporti: un viaggio. */
    private function trasporti(): void
    {
        if ($this->hasTable('pn_trasporti')) {
            return;
        }
        $this->table('pn_trasporti', ['id' => true, 'primary_key' => 'id'])
            ->addColumn('group_company_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('data', 'date', ['null' => false, 'comment' => 'Giorno previsto del viaggio'])
            ->addColumn('ora',  'time', ['null' => true])
            ->addColumn('tipo', 'string', ['limit' => 10, 'null' => false, 'default' => 'nostro',
                                           'comment' => 'nostro | esterno'])
            // se nostro
            ->addColumn('camion_id',       'integer', ['null' => true, 'signed' => false])
            ->addColumn('autista_user_id', 'integer', ['null' => true, 'signed' => false])
            // se esterno. Il costo e' quello che paghiamo al vettore: quello
            // che paga il cliente resta 'trasporto' sulla testata del
            // noleggio, dove gia' sta.
            ->addColumn('vettore',   'string',  ['limit' => 160, 'null' => true])
            ->addColumn('contratto_vettore', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('costo',     'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->addColumn('stato', 'string', ['limit' => 20, 'null' => false, 'default' => 'programmato',
                                            'comment' => 'programmato | in_corso | fatto | annullato'])
            // le date vere. Il magazzino preme un bottone e si scrivono qui.
            ->addColumn('partito_at',  'datetime', ['null' => true])
            ->addColumn('partito_da',  'integer',  ['null' => true, 'signed' => false])
            ->addColumn('arrivato_at', 'datetime', ['null' => true])
            ->addColumn('arrivato_da', 'integer',  ['null' => true, 'signed' => false])
            ->addColumn('note',        'text',     ['null' => true])
            ->addColumn('created_by',  'integer',  ['null' => true, 'signed' => false])
            ->addColumn('created_at',  'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('eliminato_at', 'datetime', ['null' => true])
            ->addIndex(['group_company_id', 'data'], ['name' => 'idx_trasp_giorno'])
            ->addIndex(['group_company_id', 'stato'], ['name' => 'idx_trasp_stato'])
            ->addIndex(['camion_id', 'data'], ['name' => 'idx_trasp_camion'])
            ->create();
    }

    /**
     * Cosa c'e' sul camion.
     *
     * Una riga per oggetto trasportato. Il verso dice se lo stiamo
     * portando al cliente o riportando indietro: nello stesso viaggio ce ne
     * stanno di tutti e due i tipi, ed e' il caso normale, non l'eccezione.
     */
    private function trasportiRighe(): void
    {
        if ($this->hasTable('pn_trasporti_righe')) {
            return;
        }
        $this->table('pn_trasporti_righe', ['id' => true, 'primary_key' => 'id'])
            ->addColumn('trasporto_id', 'integer', ['null' => false, 'signed' => false])
            // il caso normale: si porta la macchina di un noleggio
            ->addColumn('noleggio_riga_id', 'integer', ['null' => true, 'signed' => false])
            // il caso fuori noleggio (officina, rientro da una fiera):
            // l'oggetto si indica diretto
            ->addColumn('oggetto_tipo', 'string',  ['limit' => 20, 'null' => true,
                                                    'comment' => 'macchina | attrezzatura'])
            ->addColumn('oggetto_id',   'integer', ['null' => true, 'signed' => false])
            ->addColumn('verso', 'string', ['limit' => 10, 'null' => false,
                                            'comment' => 'consegna | ritiro'])
            ->addColumn('note',  'string', ['limit' => 200, 'null' => true])
            ->addIndex(['trasporto_id'], ['name' => 'idx_tr_trasporto'])
            ->addIndex(['noleggio_riga_id'], ['name' => 'idx_tr_riga'])
            ->addIndex(['oggetto_tipo', 'oggetto_id'], ['name' => 'idx_tr_oggetto'])
            ->create();
    }

    /**
     * Il magazzino: una cosa esce, una cosa rientra.
     *
     * Dov'e' un mezzo adesso e' l'ULTIMO movimento, non una colonna di
     * stato. Una colonna di stato va aggiornata, e prima o poi qualcuno
     * salta un passaggio e resta sbagliata per mesi senza che si veda:
     * l'ultimo movimento invece non puo' mentire, al massimo manca.
     *
     * Il giorno zero il magazzino spunta cosa ha in piazzale: sono
     * movimenti di rientro con motivo 'inventario'. Tutto il resto con un
     * noleggio attivo risulta fuori. Quello che non e' ne' dentro ne' su un
     * noleggio e' il gruppo che conta: la pagina lo deve far vedere.
     */
    private function movimenti(): void
    {
        if ($this->hasTable('pn_movimenti')) {
            return;
        }
        $this->table('pn_movimenti', ['id' => true, 'primary_key' => 'id'])
            ->addColumn('group_company_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('oggetto_tipo', 'string',  ['limit' => 20, 'null' => false,
                                                    'comment' => 'macchina | attrezzatura'])
            ->addColumn('oggetto_id',   'integer', ['null' => false, 'signed' => false])
            ->addColumn('verso', 'string', ['limit' => 10, 'null' => false,
                                            'comment' => 'uscita | rientro'])
            ->addColumn('quando', 'datetime', ['null' => false])
            ->addColumn('motivo', 'string', ['limit' => 20, 'null' => false, 'default' => 'noleggio',
                                             'comment' => 'noleggio | officina | inventario | altro'])
            ->addColumn('noleggio_riga_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('trasporto_id',     'integer', ['null' => true, 'signed' => false])
            ->addColumn('contaore',   'decimal', ['precision' => 10, 'scale' => 1, 'null' => true])
            ->addColumn('carburante', 'string',  ['limit' => 20, 'null' => true])
            ->addColumn('note',       'string',  ['limit' => 255, 'null' => true])
            ->addColumn('user_id',    'integer', ['null' => true, 'signed' => false])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            // il piu' importante: regge "dov'e' adesso", che e' l'ultima
            // riga per oggetto, ed e' la domanda che la pagina fa sempre
            ->addIndex(['group_company_id', 'oggetto_tipo', 'oggetto_id', 'quando'],
                       ['name' => 'idx_mov_oggetto'])
            ->addIndex(['group_company_id', 'quando'], ['name' => 'idx_mov_giorno'])
            ->addIndex(['noleggio_riga_id'], ['name' => 'idx_mov_riga'])
            ->create();
    }

    public function down(): void
    {
        foreach (['pn_movimenti', 'pn_trasporti_righe', 'pn_trasporti',
                  'pn_attrezzature', 'pn_camion'] as $t) {
            if ($this->hasTable($t)) {
                $this->table($t)->drop()->update();
            }
        }
    }
}
