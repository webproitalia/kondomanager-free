<?php

/**
 * Le voci del preventivo per un piano rate (`fetch-capitoli-gestione`): un parametro che manca o che è di un altro
 * condominio è un rifiuto spiegato, non un guasto (Web Pro Italia, 01/12/2026).
 *
 * Il 30/11/2026 l'agente dello studio ha chiesto le voci e si è preso un 500, con «Errore interno del
 * gestionale: non dipende dai dati che hai mandato». Dipendeva proprio da quelli: la validazione dei due parametri stava
 * dentro il `try` che trasforma ogni eccezione in «Errore interno», e un `gestione_id` o un `esercizio_id` mancante usciva
 * come guasto. Una gestione di un altro condominio rispondeva 403 «Unauthorized», un esercizio di un altro condominio
 * passava e contava lo speso di quello. Solo dati finti.
 */

use App\Models\AzioneAgente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;

require_once __DIR__.'/GestionaleTestHelpers.php';
require_once __DIR__.'/../Storico/StoricoHelpers.php';

uses(RefreshDatabase::class);

function fcgUtente(): \App\Models\User
{
    Permission::firstOrCreate(['name' => 'Accesso pannello amministratore', 'guard_name' => 'web']);
    $utente = \App\Models\User::factory()->create();
    $utente->givePermissionTo('Accesso pannello amministratore');

    return $utente;
}

function fcgUrl($condominio, array $parametri = []): string
{
    return route('admin.gestionale.fetch-capitoli-gestione', $condominio->id).($parametri ? '?'.http_build_query($parametri) : '');
}

it('⚠️ senza esercizio_id: 422 che dice che cosa manca, non «Errore interno»', function () {
    [$condominio, , $gestione] = setupContabile();

    $r = $this->actingAs(fcgUtente())->getJson(fcgUrl($condominio, ['gestione_id' => $gestione->id]));

    $r->assertStatus(422)->assertJsonValidationErrors(['esercizio_id']);
    expect($r->json('errors.esercizio_id.0'))->toContain('esercizio_id')->toContain('esercizio');
});

it('senza nessuno dei due: 422 con tutti e due i campi', function () {
    [$condominio] = setupContabile();

    $this->actingAs(fcgUtente())->getJson(fcgUrl($condominio))
        ->assertStatus(422)->assertJsonValidationErrors(['gestione_id', 'esercizio_id']);
});

it('⚠️ una gestione di un altro condominio: rifiutata con la frase, non «Unauthorized»', function () {
    [$condominio, $esercizio] = setupContabile();
    [, , $altrui] = setupContabile();

    $r = $this->actingAs(fcgUtente())->getJson(fcgUrl($condominio, ['gestione_id' => $altrui->id, 'esercizio_id' => $esercizio->id]));

    $r->assertStatus(422)->assertJsonValidationErrors(['gestione_id']);
    expect($r->json('errors.gestione_id.0'))->toContain((string) $altrui->id)->toContain('non è di questo condominio');
});

it('⚠️ un esercizio di un altro condominio: rifiutato, invece di contare lo speso di quello', function () {
    [$condominio, , $gestione] = setupContabile();
    [, $altrui] = setupContabile();

    $r = $this->actingAs(fcgUtente())->getJson(fcgUrl($condominio, ['gestione_id' => $gestione->id, 'esercizio_id' => $altrui->id]));

    $r->assertStatus(422)->assertJsonValidationErrors(['esercizio_id']);
    expect($r->json('errors.esercizio_id.0'))->toContain('non è di questo condominio');
});

it('⚠️ all\'agente: 422 con la frase, e nel registro il rifiuto, non un guasto', function () {
    [$condominio, , $gestione] = setupContabile();

    $r = $this->withToken(stoChiave(stoAmministratore()))->getJson(fcgUrl($condominio, ['gestione_id' => $gestione->id]));

    $r->assertStatus(422)->assertJsonPath('ok', false);
    expect($r->json('avvisi.0.testo'))->toContain('esercizio_id')->not->toContain('Errore interno')
        ->and($r->json('errori.esercizio_id.0'))->toContain('Manca esercizio_id');

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->stato)->toBe(422)->and($riga->motivo)->toContain('esercizio_id')->not->toContain('Guasto');
});

it('controprova: con la gestione e l\'esercizio del condominio risponde con le voci', function () {
    [$condominio, $esercizio, $gestione, , $capitolo] = setupContabile();

    $r = $this->actingAs(fcgUtente())->getJson(fcgUrl($condominio, ['gestione_id' => $gestione->id, 'esercizio_id' => $esercizio->id]));

    $r->assertOk();
    expect(collect($r->json())->pluck('id'))->toContain($capitolo->id);
});
