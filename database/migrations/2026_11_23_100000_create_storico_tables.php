<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'archivio dello storico (Web Pro Italia, 23/11/2026): i movimenti e i versamenti del gestionale di prima, tenuti per
 * consultarli. NON sono registrazioni contabili: nessun conto, nessun saldo e nessuna rata li legge.
 *
 * - `storico_lotti`: un caricamento (un file, o poche righe scritte a mano). Dice di che condominio, di che tipo, di
 *   quale esercizio (un testo, perché l'esercizio del vecchio gestionale di solito in Kondo non esiste), da dove viene,
 *   con quale mappa delle colonne è stato letto, quante righe e che totali, chi l'ha caricato e con quale chiave di agente.
 * - `storico_righe`: le righe. I campi comuni a ogni sorgente, e in `originali` TUTTE le colonne del file com'erano.
 *
 * Un lotto per condominio, tipo ed esercizio: lo dice l'indice unico su `esercizio_chiave` (l'etichetta dell'esercizio
 * resa confrontabile: minuscola, senza spazi doppi). Eliminare un lotto toglie le sue righe (cascata) e nient'altro.
 * I collegamenti a persona, unità e fornitore sono facoltativi: se la cosa collegata sparisce la riga resta, senza legame.
 *
 * Rieseguibile: su MySQL la tabella, ogni indice e ogni chiave esterna sono statement distinti (il DDL non è
 * transazionale), quindi una guardia per ognuno. Nel dataset di `UpgradeMigrationsRerunTest`.
 */
return new class extends Migration
{
    /** Tabella => [nome dell'indice => [colonne, unico]]. */
    private const INDICI = [
        'storico_lotti' => [
            'storico_lotti_condominio_tipo_esercizio_unique' => [['condominio_id', 'tipo', 'esercizio_chiave'], true],
        ],
        'storico_righe' => [
            'storico_righe_lotto_id_index'            => [['lotto_id'], false],
            'storico_righe_condominio_data_index'     => [['condominio_id', 'data_competenza'], false],
            'storico_righe_condominio_tipo_index'     => [['condominio_id', 'tipo'], false],
            'storico_righe_anagrafica_id_index'       => [['anagrafica_id'], false],
            'storico_righe_immobile_id_index'         => [['immobile_id'], false],
            'storico_righe_fornitore_id_index'        => [['fornitore_id'], false],
        ],
    ];

    /** Tabella => [colonna => [tabella di arrivo, regola alla cancellazione]]. */
    private const CHIAVI = [
        'storico_lotti' => [
            'condominio_id'    => ['condomini', 'cascade'],
            'esercizio_id'     => ['esercizi', 'set null'],
            'created_by'       => ['users', 'set null'],
            'chiave_agente_id' => ['agenti_chiavi', 'set null'],
        ],
        'storico_righe' => [
            'lotto_id'      => ['storico_lotti', 'cascade'],
            'condominio_id' => ['condomini', 'cascade'],
            'anagrafica_id' => ['anagrafiche', 'set null'],
            'immobile_id'   => ['immobili', 'set null'],
            'fornitore_id'  => ['fornitori', 'set null'],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('storico_lotti')) {
            Schema::create('storico_lotti', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('condominio_id');
                $table->string('tipo', 30)->comment('movimento_gestione, movimento_personale, versamento_rata, giroconto, operazione_fondo.');
                $table->string('esercizio_etichetta', 100)->comment('Il nome dell\'esercizio com\'era nel vecchio gestionale, es. «2024» o «2023/2024».');
                $table->string('esercizio_chiave', 100)->comment('L\'etichetta resa confrontabile (minuscola, spazi compattati): regge l\'indice unico.');
                $table->date('esercizio_dal')->nullable();
                $table->date('esercizio_al')->nullable();
                $table->unsignedBigInteger('esercizio_id')->nullable()->comment('L\'esercizio di Kondo, se ce n\'è uno che corrisponde. Facoltativo.');
                $table->string('sorgente', 100)->nullable()->comment('Da dove viene, es. «Danea Domustudio».');
                $table->string('nome_file', 255)->nullable()->comment('Vuoto se le righe sono state mandate senza un file.');
                $table->unsignedInteger('numero_righe')->default(0);
                $table->bigInteger('totale')->default(0)->comment('La somma degli importi, in centesimi, con il segno del file.');
                $table->bigInteger('totale_entrate')->default(0)->comment('La somma degli importi positivi, in centesimi.');
                $table->bigInteger('totale_uscite')->default(0)->comment('La somma degli importi negativi, in centesimi (numero negativo).');
                $table->json('dichiarati')->nullable()->comment('I totali dichiarati da chi ha caricato: {righe, totale in centesimi}.');
                $table->json('mappa')->nullable()->comment('La mappa delle colonne usata: foglio, riga dell\'intestazione, colonne, righe saltate.');
                $table->json('saltate')->nullable()->comment('Le righe del file non caricate, con il motivo.');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('chiave_agente_id')->nullable()->comment('La chiave dell\'agente AI che ha caricato il lotto, se non l\'ha caricato una persona dalla pagina.');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('storico_righe')) {
            Schema::create('storico_righe', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('lotto_id');
                $table->unsignedBigInteger('condominio_id');
                $table->string('tipo', 30);
                $table->unsignedInteger('riga_file')->nullable()->comment('Il numero della riga nel file, come lo mostra Excel.');
                $table->string('numero', 100)->nullable()->comment('Numero o protocollo.');
                $table->date('data_competenza')->nullable();
                $table->date('data_pagamento')->nullable();
                $table->text('descrizione')->nullable();
                $table->bigInteger('importo')->default(0)->comment('In centesimi, con il segno del file (oppure entrata meno uscita).');
                $table->string('verso', 10)->nullable()->comment('entrata o uscita, dal segno dell\'importo; vuoto nei giroconti e con importo zero.');
                $table->string('conto', 255)->nullable()->comment('Il conto o la voce di spesa, il testo com\'era.');
                $table->string('controparte', 255)->nullable()->comment('Il fornitore, il testo com\'era.');
                $table->string('unita', 255)->nullable();
                $table->string('anagrafica', 255)->nullable()->comment('La persona, il testo com\'era.');
                $table->string('risorsa', 255)->nullable()->comment('Cassa o banca; nei giroconti quella di partenza.');
                $table->string('risorsa_destinazione', 255)->nullable()->comment('Solo nei giroconti: la cassa o la banca di arrivo.');
                $table->string('documento', 255)->nullable();
                $table->string('riferimento_pagamento', 255)->nullable();
                $table->unsignedBigInteger('anagrafica_id')->nullable();
                $table->unsignedBigInteger('immobile_id')->nullable();
                $table->unsignedBigInteger('fornitore_id')->nullable();
                $table->json('originali')->nullable()->comment('Tutte le colonne della riga com\'erano nel file: intestazione => valore.');
            });
        }

        foreach (self::INDICI as $tabella => $indici) {
            foreach ($indici as $nome => [$colonne, $unico]) {
                if (! Schema::hasIndex($tabella, $nome)) {
                    Schema::table($tabella, fn (Blueprint $table) => $unico ? $table->unique($colonne, $nome) : $table->index($colonne, $nome));
                }
            }
        }

        foreach (self::CHIAVI as $tabella => $chiavi) {
            foreach ($chiavi as $colonna => [$arrivo, $regola]) {
                if (Schema::hasTable($arrivo) && ! $this->foreignKeyEsiste($tabella, $colonna)) {
                    Schema::table($tabella, function (Blueprint $table) use ($tabella, $colonna, $arrivo, $regola) {
                        $chiave = $table->foreign($colonna, "{$tabella}_{$colonna}_foreign")->references('id')->on($arrivo);
                        $regola === 'cascade' ? $chiave->cascadeOnDelete() : $chiave->nullOnDelete();
                    });
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('storico_righe');
        Schema::dropIfExists('storico_lotti');
    }

    /** Esiste una chiave esterna su questa colonna? Su SQLite si legge `PRAGMA foreign_key_list`. */
    private function foreignKeyEsiste(string $tabella, string $colonna): bool
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            foreach (DB::select("PRAGMA foreign_key_list({$tabella})") as $fk) {
                if (($fk->from ?? null) === $colonna) {
                    return true;
                }
            }

            return false;
        }

        return DB::selectOne('
            SELECT COUNT(*) AS n
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE table_schema = DATABASE()
              AND table_name = ?
              AND column_name = ?
              AND referenced_table_name IS NOT NULL
        ', [$tabella, $colonna])->n > 0;
    }
};
