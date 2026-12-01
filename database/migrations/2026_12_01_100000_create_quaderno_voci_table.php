<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): il passaggio di consegne fra chi lavora nel gestionale, persone e
 * assistenti AI (Claude, Maeve…). Ogni chat di un assistente ripartiva da zero e non sapeva che cosa aveva fatto la
 * precedente; qui chi comincia legge da dove ripartire, e chi finisce scrive che cosa resta.
 *
 * - `quaderno_voci`: una voce = un lavoro. Chi (l'utente e, se c'è, la chiave dell'agente), quando è cominciato e finito,
 *   il condominio (facoltativo: alcune voci sono di tutto lo studio), un titolo, che cosa è stato fatto, che cosa resta e
 *   da dove ripartire, le cose da sapere, lo stato (in corso, in attesa, finito) e i riferimenti (fatture, assemblee…).
 *   Nome del condominio, dell'autore e della chiave sono anche fotografati in chiaro: se il condominio viene eliminato
 *   (e ricaricato, come succede a chi sbaglia un caricamento) la voce resta, con il nome di allora.
 * - `agenti_azioni.quaderno_voce_id`: ogni azione registrata di un agente porta la voce che quella chiave aveva in corso
 *   in quel momento. Così il «fatto» di una voce si riempie anche da solo, con i numeri veri del registro (quante
 *   scritture, quali funzioni, quali rifiuti), senza finestre di tempo da indovinare. Niente chiave esterna: il registro
 *   è un archivio, e un id che non c'è più non fa danni.
 *
 * Rieseguibile: su MySQL la tabella, ogni indice, ogni chiave esterna e la colonna nuova del registro sono statement
 * distinti (il DDL non è transazionale), quindi una guardia per ognuno. Nel dataset di `UpgradeMigrationsRerunTest`.
 */
return new class extends Migration
{
    /** Nome dell'indice => colonne. */
    private const INDICI = [
        'quaderno_voci_stato_index'            => ['stato'],
        'quaderno_voci_chiave_stato_index'     => ['chiave_agente_id', 'stato'],
        'quaderno_voci_utente_stato_index'     => ['user_id', 'stato'],
        'quaderno_voci_condominio_index'       => ['condominio_id', 'updated_at'],
        'quaderno_voci_updated_at_index'       => ['updated_at'],
    ];

    /** Colonna => tabella di arrivo. Tutte SET NULL: la voce resta anche quando la cosa a cui puntava non c'è più. */
    private const CHIAVI = [
        'condominio_id'      => 'condomini',
        'user_id'            => 'users',
        'chiave_agente_id'   => 'agenti_chiavi',
        'messa_in_attesa_da' => 'quaderno_voci',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('quaderno_voci')) {
            Schema::create('quaderno_voci', function (Blueprint $table) {
                $table->id();
                $table->string('titolo', 150);
                $table->string('stato', 20)->default('in_corso')->comment('in_corso, in_attesa (fermo, aspetta qualcuno), finito.');
                $table->unsignedBigInteger('condominio_id')->nullable()->comment('Vuoto: una voce di tutto lo studio.');
                $table->string('condominio_nome', 255)->nullable()->comment('Il nome del condominio quando la voce è stata scritta: resta se il condominio viene eliminato.');
                $table->unsignedBigInteger('user_id')->nullable()->comment('Chi: la persona, o l\'utente della chiave dell\'agente.');
                $table->unsignedBigInteger('chiave_agente_id')->nullable()->comment('La chiave dell\'agente che lavora, se non è una persona dalla pagina.');
                $table->string('autore', 255)->nullable()->comment('Chi, in chiaro: «Claude (con la chiave di Studio Prova)» o «Segreteria».');
                $table->text('fatto')->nullable()->comment('Che cosa è stato fatto, scritto da chi ha lavorato.');
                $table->text('da_fare')->nullable()->comment('Che cosa resta da fare, e da dove ripartire.');
                $table->text('da_sapere')->nullable()->comment('Problemi aperti e cose da sapere (un rifiuto del gestionale e il perché).');
                $table->json('riferimenti')->nullable()->comment('[{tipo, id, nota}]: fatture, assemblee, lotti… su cui si è lavorato.');
                $table->timestamp('inizio_at')->nullable()->comment('Quando il lavoro è cominciato.');
                $table->timestamp('fine_at')->nullable()->comment('Quando ha smesso di essere «in corso» (finito o messo in attesa).');
                $table->unsignedBigInteger('messa_in_attesa_da')->nullable()->comment('La voce che, aperta dalla stessa chiave, ha messo in attesa questa.');
                $table->string('aggiornata_da', 255)->nullable()->comment('Chi l\'ha toccata per ultimo, in chiaro.');
                $table->timestamps();
            });
        }

        foreach (self::INDICI as $nome => $colonne) {
            if (! Schema::hasIndex('quaderno_voci', $nome)) {
                Schema::table('quaderno_voci', fn (Blueprint $table) => $table->index($colonne, $nome));
            }
        }

        foreach (self::CHIAVI as $colonna => $arrivo) {
            if (Schema::hasTable($arrivo) && ! $this->foreignKeyEsiste('quaderno_voci', $colonna)) {
                Schema::table('quaderno_voci', function (Blueprint $table) use ($colonna, $arrivo) {
                    $table->foreign($colonna, "quaderno_voci_{$colonna}_foreign")->references('id')->on($arrivo)->nullOnDelete();
                });
            }
        }

        if (Schema::hasTable('agenti_azioni')) {
            if (! Schema::hasColumn('agenti_azioni', 'quaderno_voce_id')) {
                Schema::table('agenti_azioni', function (Blueprint $table) {
                    $table->unsignedBigInteger('quaderno_voce_id')->nullable()->comment('La voce del quaderno che la chiave aveva in corso.');
                });
            }

            if (! Schema::hasIndex('agenti_azioni', 'agenti_azioni_quaderno_voce_id_index')) {
                Schema::table('agenti_azioni', fn (Blueprint $table) => $table->index(['quaderno_voce_id'], 'agenti_azioni_quaderno_voce_id_index'));
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('agenti_azioni') && Schema::hasColumn('agenti_azioni', 'quaderno_voce_id')) {
            if (Schema::hasIndex('agenti_azioni', 'agenti_azioni_quaderno_voce_id_index')) {
                Schema::table('agenti_azioni', fn (Blueprint $table) => $table->dropIndex('agenti_azioni_quaderno_voce_id_index'));
            }
            Schema::table('agenti_azioni', fn (Blueprint $table) => $table->dropColumn('quaderno_voce_id'));
        }

        Schema::dropIfExists('quaderno_voci');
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
