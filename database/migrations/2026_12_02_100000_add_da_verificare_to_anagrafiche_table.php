<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il segno «da verificare» sulle anagrafiche (Web Pro Italia, 02/12/2026).
 *
 * L'app dei condòmini, collegata con una chiave di agente, crea un'anagrafica nuova per ogni condòmino che si iscrive e
 * viene approvato senza essere riconosciuto. Quella scheda può essere il doppione di una persona già in rubrica (la
 * moglie, un'email diversa…): lo studio la vede segnata con un triangolino giallo e la controlla con calma.
 *
 * `anagrafiche.da_verificare` contiene il MOTIVO, in una frase («Iscritto dall'app dei condòmini il 02/12/2026: …»).
 * NULL è la scheda normale; «Segna come verificata» lo rimette a NULL.
 *
 * Rieseguibile: una colonna, con la sua guardia. Nel dataset di `UpgradeMigrationsRerunTest`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('anagrafiche') && ! Schema::hasColumn('anagrafiche', 'da_verificare')) {
            Schema::table('anagrafiche', function (Blueprint $table) {
                $table->text('da_verificare')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('anagrafiche') && Schema::hasColumn('anagrafiche', 'da_verificare')) {
            Schema::table('anagrafiche', fn (Blueprint $table) => $table->dropColumn('da_verificare'));
        }
    }
};
