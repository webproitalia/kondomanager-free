<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il contatore dei numeri di protocollo (Web Pro Italia, 23/11/2026).
 *
 * Il numero di protocollo di una scrittura o di una fattura (`INC-2026-00012`) si calcolava leggendo il più alto e
 * aggiungendo uno. Con due registrazioni nello stesso istante sullo stesso condominio le due letture davano lo stesso
 * numero, e la seconda cadeva sulla chiave unica (condominio, protocollo): un errore del server, niente scritto. A una
 * persona non capita, perché fa un clic alla volta; a un agente AI che manda più richieste insieme sì (27 volte in un
 * giorno, il 21/11/2026).
 *
 * Qui c'è una riga per condominio, prefisso e anno con l'ultimo numero dato: chi registra la blocca, prende il numero
 * dopo e la rilascia quando la sua registrazione è salvata. Chi arriva nello stesso istante aspetta il suo turno. La
 * riga nasce da sola al primo numero chiesto, partendo dal più alto che c'è già (`HasProtocolNumber`).
 *
 * Rieseguibile: la tabella si crea solo se non c'è.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('protocolli_contatori')) {
            return;
        }

        Schema::create('protocolli_contatori', function (Blueprint $table) {
            $table->id();
            $table->foreignId('condominio_id')->constrained('condomini')->cascadeOnDelete();
            $table->string('prefisso', 8);
            $table->unsignedSmallInteger('anno');
            $table->unsignedInteger('ultimo')->default(0);
            $table->timestamps();

            $table->unique(['condominio_id', 'prefisso', 'anno'], 'protocolli_contatori_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protocolli_contatori');
    }
};
