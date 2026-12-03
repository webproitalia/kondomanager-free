<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Il registro degli invii di una segnalazione al manutentore (Web Pro Italia, 03/12/2026).
 *
 * Dalla scheda di una segnalazione l'amministratore la gira a un fornitore dell'elenco: con un'email mandata dal
 * gestionale, oppure con la sola annotazione quando l'ha avvisato in un altro modo (telefono, WhatsApp, a voce). Lo stesso
 * può succedere nell'app dei condòmini, che è collegata al gestionale. La regola è una: UN REGISTRO SOLO, QUI. Chi fa
 * l'azione manda il messaggio al fornitore; l'altra parte riceve solo l'annotazione e non manda niente. Così la stessa
 * richiesta non parte mai due volte.
 *
 * `segnalazione_inoltri`: una riga = un invio. A chi (`fornitore_id`), come (`canale`), il testo mandato o annotato,
 * com'è andata la posta (`esito_invio`), da dove nasce (`origine`: «gestionale» oppure il nome del sistema esterno, per
 * esempio «portineria») e, per le righe che arrivano da fuori, il loro riferimento di là (`riferimento_esterno`): la
 * coppia origine + riferimento è unica, così l'app può rimandare lo stesso invio quante volte vuole senza doppioni.
 *
 * Le chiavi esterne: la riga se ne va con la sua segnalazione (CASCADE); il fornitore non si può eliminare finché ha
 * invii nel registro (RESTRICT, come per le fatture e i pagamenti: lo si mette «cessato»); chi l'ha fatto resta vuoto se
 * l'utente viene eliminato (SET NULL).
 *
 * Rieseguibile: su MySQL la tabella, ogni indice e ogni chiave esterna sono statement distinti (il DDL non è
 * transazionale), quindi una guardia per ognuno. Nel dataset di `UpgradeMigrationsRerunTest`.
 */
return new class extends Migration
{
    /** Colonna => [tabella di arrivo, che cosa succede alla cancellazione]. */
    private const CHIAVI = [
        'segnalazione_id' => ['segnalazioni', 'cascade'],
        'fornitore_id'    => ['fornitori', 'restrict'],
        'creato_da'       => ['users', 'set null'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('segnalazione_inoltri')) {
            Schema::create('segnalazione_inoltri', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('segnalazione_id');
                $table->unsignedBigInteger('fornitore_id');
                $table->string('canale', 20)->comment('email, whatsapp, telefono, pec, a_voce, altro');
                $table->text('messaggio')->nullable()->comment('Il testo mandato o annotato.');
                $table->string('email_destinatario', 255)->nullable()->comment('L\'indirizzo a cui il gestionale ha scritto.');
                $table->string('esito_invio', 20)->default('non_inviata')->comment('inviata, non_inviata (sola annotazione), errore');
                $table->string('origine', 50)->default('gestionale')->comment('«gestionale» oppure il nome del sistema esterno che ha fatto l\'invio.');
                $table->string('riferimento_esterno', 100)->nullable()->comment('Il riferimento dell\'invio nel sistema esterno: unico insieme all\'origine.');
                $table->unsignedBigInteger('creato_da')->nullable()->comment('L\'utente che l\'ha fatto, o quello della chiave del sistema esterno.');
                $table->string('autore_nome', 255)->nullable()->comment('Il nome di chi l\'ha fatto, quando arriva dal sistema esterno.');
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex('segnalazione_inoltri', 'segnalazione_inoltri_origine_rif_unique')) {
            Schema::table('segnalazione_inoltri', fn (Blueprint $table) => $table->unique(['origine', 'riferimento_esterno'], 'segnalazione_inoltri_origine_rif_unique'));
        }

        if (! Schema::hasIndex('segnalazione_inoltri', 'segnalazione_inoltri_segnalazione_index')) {
            Schema::table('segnalazione_inoltri', fn (Blueprint $table) => $table->index(['segnalazione_id', 'created_at'], 'segnalazione_inoltri_segnalazione_index'));
        }

        foreach (self::CHIAVI as $colonna => [$arrivo, $regola]) {
            if (Schema::hasTable($arrivo) && ! $this->foreignKeyEsiste('segnalazione_inoltri', $colonna)) {
                Schema::table('segnalazione_inoltri', function (Blueprint $table) use ($colonna, $arrivo, $regola) {
                    $table->foreign($colonna, "segnalazione_inoltri_{$colonna}_foreign")->references('id')->on($arrivo)->onDelete($regola);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('segnalazione_inoltri');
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
