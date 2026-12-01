<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): le note che chi lavora nel gestionale lascia alla fine di un lavoro,
 * assistente AI o persona dello studio. Ogni conversazione di un assistente ripartiva da zero; qui chi comincia legge da
 * dove ripartire.
 *
 * `quaderno_voci`: una voce = una nota. Chi (il nome dell'assistente o della persona, in chiaro; dietro, l'utente e la
 * chiave dell'agente), quando (`created_at`), il condominio (facoltativo) e tre testi: che cosa è stato fatto, da dove
 * ripartire, che cosa sapere. I numeri del registro sotto ogni nota non si salvano: si contano da `agenti_azioni`, fra la
 * nota precedente della stessa chiave e questa. Il nome del condominio resta scritto anche se il condominio viene
 * eliminato. Tutte le chiavi esterne sono SET NULL: la nota resta.
 *
 * Rieseguibile: su MySQL la tabella, ogni indice e ogni chiave esterna sono statement distinti (il DDL non è
 * transazionale), quindi una guardia per ognuno. Nel dataset di `UpgradeMigrationsRerunTest`.
 */
return new class extends Migration
{
    /** Nome dell'indice => colonne. */
    private const INDICI = [
        'quaderno_voci_created_at_index'  => ['created_at'],
        'quaderno_voci_condominio_index'  => ['condominio_id', 'created_at'],
        'quaderno_voci_chiave_index'      => ['chiave_agente_id', 'created_at'],
    ];

    /** Colonna => tabella di arrivo. */
    private const CHIAVI = [
        'condominio_id'    => 'condomini',
        'user_id'          => 'users',
        'chiave_agente_id' => 'agenti_chiavi',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('quaderno_voci')) {
            Schema::create('quaderno_voci', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('condominio_id')->nullable()->comment('Vuoto: una nota di tutto lo studio.');
                $table->string('condominio_nome', 255)->nullable()->comment('Il nome del condominio quando la nota è stata scritta: resta se il condominio viene eliminato.');
                $table->unsignedBigInteger('user_id')->nullable()->comment('La persona, o l\'utente a cui appartiene la chiave dell\'assistente.');
                $table->unsignedBigInteger('chiave_agente_id')->nullable()->comment('La chiave dell\'assistente che ha scritto la nota; vuoto per una persona dalla pagina.');
                $table->string('autore', 255)->nullable()->comment('Chi, in chiaro: il nome dell\'assistente («Claude») o della persona.');
                $table->text('fatto')->nullable()->comment('Che cosa è stato fatto.');
                $table->text('da_fare')->nullable()->comment('Da dove ripartire, che cosa resta.');
                $table->text('da_sapere')->nullable()->comment('Problemi aperti e cose da sapere.');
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
    }

    public function down(): void
    {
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
