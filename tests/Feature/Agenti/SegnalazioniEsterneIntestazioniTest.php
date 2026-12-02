<?php

use App\Models\Commento;
use App\Models\Condominio;

require_once __DIR__.'/../Storico/StoricoHelpers.php';

/*
 * Le intestazioni dei commenti che arrivano dall'app dei condòmini (Web Pro Italia, 02/12/2026).
 *
 * Un commento dell'app diventa un commento della segnalazione con un'intestazione che dice chi l'ha scritto. Nei testi
 * che si leggono c'è «amministratore», non «studio»: «{autore} (amministratore, dall'app)» per chi risponde dallo studio,
 * «[Nota interna dell'amministratore] {autore}» per una nota interna, «{autore} (dall'app)» per il condòmino. Il prefisso
 * «[Nota interna» resta quello di prima: è da lì che l'app riconosce le note interne. `da: studio` è il valore che manda
 * l'app, e non cambia.
 */

it('i commenti dall\'app hanno l\'intestazione con «amministratore», non con «studio», e la nota interna comincia ancora con «[Nota interna»', function () {
    $utente = stoAmministratore();
    $condominio = Condominio::factory()->create(['nome' => 'Condominio Aurora']);

    $this->actingAs($utente)->putJson('/agenti/esterni/app/segnalazioni/R1', [
        'titolo'     => 'Perdita in cantina',
        'testo'      => 'C\'è acqua sotto la scala B.',
        'condominio' => ['id' => $condominio->id],
        'commenti'   => [
            ['rif' => 'c1', 'testo' => 'Domani passa l\'idraulico.', 'da' => 'studio', 'autore' => 'Ufficio'],
            ['rif' => 'c2', 'testo' => 'Chiave dal portiere.', 'da' => 'studio', 'interna' => true, 'autore' => 'Ufficio'],
            ['rif' => 'c3', 'testo' => 'Grazie.', 'da' => 'condomino', 'autore' => 'Anna Verdi'],
        ],
    ])->assertOk();

    $corpi = Commento::orderBy('id')->pluck('corpo')->all();

    expect($corpi)->toBe([
        'Ufficio (amministratore, dall\'app): Domani passa l\'idraulico.',
        '[Nota interna dell\'amministratore] Ufficio: Chiave dal portiere.',
        'Anna Verdi (dall\'app): Grazie.',
    ]);

    foreach ($corpi as $corpo) {
        expect($corpo)->not->toContain('studio');
    }
    expect($corpi[1])->toStartWith('[Nota interna');
});
