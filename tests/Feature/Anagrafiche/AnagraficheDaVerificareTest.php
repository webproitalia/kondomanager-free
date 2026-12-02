<?php

/**
 * # Il segno «da verificare» sulle anagrafiche (Web Pro Italia, 02/12/2026)
 *
 * L'app dei condòmini, collegata con una chiave di agente, crea un'anagrafica nuova per ogni condòmino che si iscrive e
 * viene approvato senza essere riconosciuto, e la segna con il motivo in una frase (`anagrafiche.da_verificare`): può
 * essere il doppione di una persona già in rubrica. Lo studio la vede con il triangolino giallo nell'elenco, la trova con
 * il filtro «Da verificare», e dalla scheda la segna come verificata.
 *
 * Qui: la creazione con il segno; la modifica che lo tocca SOLO se la chiave c'è (senza resta, con `null` si toglie); «Segna
 * come verificata»; il filtro e il conteggio dell'elenco; il segno nel JSON delle pagine; i permessi; lo stesso giro fatto da
 * un agente, con il registro delle azioni; l'id della scheda nuova nell'indirizzo a cui si torna dopo la creazione.
 *
 * Cosa NON copre: il triangolino, il riquadro e il pulsante delle pagine (i test dei componenti in `resources/js`).
 */

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Anagrafica;
use App\Models\AzioneAgente;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\Models\Role as RuoloSpatie;

const DA_VERIFICARE_MOTIVO = 'Iscritto dall\'app dei condòmini il 02/12/2026: Residenza Le Ginestre, Torre A, interno 6 (proprietario). Non è stato collegato a una scheda esistente.';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->withoutVite();

    $this->aurora = Condominio::factory()->create(['nome' => 'Condominio Aurora']);

    $this->segnata = Anagrafica::create([
        'nome' => 'Anna Verdi', 'indirizzo' => 'Via Roma 1', 'email' => 'anna.verdi@example.com',
        'da_verificare' => DA_VERIFICARE_MOTIVO,
    ]);
    $this->segnata->condomini()->attach($this->aurora->id);

    $this->normale = Anagrafica::create(['nome' => 'Mario Rossi', 'indirizzo' => 'Via Roma 1']);
    $this->normale->condomini()->attach($this->aurora->id);

    $this->chi = daVerificareUtente(Role::COLLABORATORE->value);

    RuoloSpatie::findOrCreate('Solo pannello', 'web')->syncPermissions([Permission::ACCESS_ADMIN_PANEL->value]);
    RuoloSpatie::findOrCreate('Consultazione', 'web')->syncPermissions([Permission::ACCESS_ADMIN_PANEL->value, Permission::VIEW_ANAGRAFICHE->value]);
});

function daVerificareUtente(string $ruolo): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole($ruolo);

    return $user->fresh();
}

/** Una modifica come la manda l'app dei condòmini: i campi che le servono (email e telefono), e niente segno. */
function daVerificareModificaSenzaSegno(Anagrafica $anagrafica, array $altro = []): array
{
    return array_merge([
        'nome'      => $anagrafica->nome,
        'indirizzo' => $anagrafica->indirizzo,
        'email'     => 'anna.nuova@example.com',
        'telefono'  => '0612345678',
        'condomini' => $anagrafica->condomini()->pluck('condomini.id')->all(),
    ], $altro);
}

test('la creazione accetta il segno con il motivo, e senza segno la scheda nasce normale', function () {
    $this->actingAs($this->chi)->post(route('admin.anagrafiche.store'), [
        'nome' => 'Luca Bianchi', 'indirizzo' => 'Via Po 2', 'condomini' => [$this->aurora->id], 'da_verificare' => DA_VERIFICARE_MOTIVO,
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->chi)->post(route('admin.anagrafiche.store'), [
        'nome' => 'Sara Neri', 'indirizzo' => 'Via Po 3', 'condomini' => [$this->aurora->id],
    ])->assertSessionHasNoErrors();

    expect(Anagrafica::where('nome', 'Luca Bianchi')->value('da_verificare'))->toBe(DA_VERIFICARE_MOTIVO)
        ->and(Anagrafica::where('nome', 'Sara Neri')->value('da_verificare'))->toBeNull();
});

test('il motivo è una frase: più di 1000 caratteri non si accettano', function () {
    $this->actingAs($this->chi)->post(route('admin.anagrafiche.store'), [
        'nome' => 'Luca Bianchi', 'indirizzo' => 'Via Po 2', 'condomini' => [$this->aurora->id], 'da_verificare' => str_repeat('a', 1001),
    ])->assertSessionHasErrors('da_verificare');

    expect(Anagrafica::where('nome', 'Luca Bianchi')->exists())->toBeFalse();
});

test('dopo una creazione riuscita l\'indirizzo dell\'elenco porta l\'id della scheda nuova (`?creata=`)', function () {
    $risposta = $this->actingAs($this->chi)->post(route('admin.anagrafiche.store'), [
        'nome' => 'Luca Bianchi', 'indirizzo' => 'Via Po 2', 'condomini' => [$this->aurora->id],
    ]);

    $nuova = Anagrafica::where('nome', 'Luca Bianchi')->firstOrFail();
    $risposta->assertSessionHasNoErrors()->assertRedirect(route('admin.anagrafiche.index', ['creata' => $nuova->id]));

    // La modifica torna all'elenco come prima, senza `creata`.
    $this->actingAs($this->chi)->put(route('admin.anagrafiche.update', $nuova), daVerificareModificaSenzaSegno($nuova))
        ->assertRedirect(route('admin.anagrafiche.index'));
});

test('⚠️ la modifica SENZA il campo non toglie il segno (l\'app dei condòmini scrive email e telefono così)', function () {
    $this->actingAs($this->chi)->put(route('admin.anagrafiche.update', $this->segnata), daVerificareModificaSenzaSegno($this->segnata))
        ->assertSessionHasNoErrors();

    $dopo = $this->segnata->fresh();
    expect($dopo->email)->toBe('anna.nuova@example.com')
        ->and($dopo->telefono)->toBe('0612345678')
        ->and($dopo->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);
});

test('la modifica che rimanda il modulo della pagina, che il segno non lo contiene, non lo toglie', function () {
    $a = $this->actingAs($this->chi)->get(route('admin.anagrafiche.edit', $this->segnata))->assertOk()->viewData('page')['props']['anagrafica'];
    expect($a['da_verificare'])->toBe(DA_VERIFICARE_MOTIVO);

    // I campi di `useForm` di AnagraficheEdit.vue, come li riceve: `da_verificare` non è fra questi.
    $corpo = array_merge(collect($a)->only([
        'nome', 'indirizzo', 'codice_fiscale', 'luogo_nascita', 'data_nascita', 'numero_documento', 'tipologia_documento',
        'scadenza_documento', 'email', 'email_secondaria', 'pec', 'telefono', 'cellulare', 'note',
    ])->all(), ['condomini' => collect($a['condomini'])->pluck('id')->all(), 'note' => 'Nota nuova']);

    $this->actingAs($this->chi)->put(route('admin.anagrafiche.update', $this->segnata), $corpo)->assertSessionHasNoErrors();

    expect($this->segnata->fresh()->note)->toBe('Nota nuova')
        ->and($this->segnata->fresh()->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);
});

test('la modifica con il campo a null toglie il segno, con un testo lo mette o lo riscrive', function () {
    $this->actingAs($this->chi)->put(route('admin.anagrafiche.update', $this->segnata), daVerificareModificaSenzaSegno($this->segnata, ['da_verificare' => null]))
        ->assertSessionHasNoErrors();
    expect($this->segnata->fresh()->da_verificare)->toBeNull();

    // Una stringa vuota è come null (ConvertEmptyStringsToNull).
    $this->normale->update(['da_verificare' => 'Da controllare']);
    $this->actingAs($this->chi)->put(route('admin.anagrafiche.update', $this->normale), daVerificareModificaSenzaSegno($this->normale, ['email' => 'mario@example.com', 'da_verificare' => '']))
        ->assertSessionHasNoErrors();
    expect($this->normale->fresh()->da_verificare)->toBeNull();

    $this->actingAs($this->chi)->put(route('admin.anagrafiche.update', $this->normale), daVerificareModificaSenzaSegno($this->normale, ['email' => 'mario@example.com', 'da_verificare' => 'Possibile doppione di Anna Verdi.']))
        ->assertSessionHasNoErrors();
    expect($this->normale->fresh()->da_verificare)->toBe('Possibile doppione di Anna Verdi.');
});

test('«Segna come verificata» toglie il segno, lascia il resto com\'è e torna alla pagina da cui si è premuto', function () {
    $this->actingAs($this->chi)
        ->from(route('admin.anagrafiche.show', $this->segnata))
        ->patch(route('admin.anagrafiche.verificata', $this->segnata))
        ->assertRedirect(route('admin.anagrafiche.show', $this->segnata))
        ->assertSessionHas('message');

    $dopo = $this->segnata->fresh();
    expect($dopo->da_verificare)->toBeNull()
        ->and($dopo->nome)->toBe('Anna Verdi')
        ->and($dopo->email)->toBe('anna.verdi@example.com')
        ->and($this->segnata->condomini()->pluck('condomini.id')->all())->toBe([$this->aurora->id]);

    // Senza una pagina di provenienza (come un agente, che ha una sessione nuova a ogni richiesta) si torna al modulo di modifica.
    $this->normale->update(['da_verificare' => 'Da controllare']);
    $this->flushSession()->flushHeaders();
    $this->actingAs($this->chi)->patch(route('admin.anagrafiche.verificata', $this->normale))
        ->assertRedirect(route('admin.anagrafiche.edit', $this->normale));
    expect($this->normale->fresh()->da_verificare)->toBeNull();
});

test('il filtro «Da verificare» dell\'elenco dà solo le schede segnate, e il conteggio è su tutta la rubrica', function () {
    $tutte = $this->actingAs($this->chi)->get(route('admin.anagrafiche.index'))->assertOk()->viewData('page')['props'];
    expect(collect($tutte['anagrafiche'])->pluck('nome')->sort()->values()->all())->toBe(['Anna Verdi', 'Mario Rossi'])
        ->and($tutte['da_verificare_count'])->toBe(1)
        // Il motivo arriva nel JSON della riga: lo usano il triangolino e gli assistenti collegati.
        ->and(collect($tutte['anagrafiche'])->firstWhere('nome', 'Anna Verdi')['da_verificare'])->toBe(DA_VERIFICARE_MOTIVO)
        ->and(collect($tutte['anagrafiche'])->firstWhere('nome', 'Mario Rossi')['da_verificare'])->toBeNull();

    $filtrate = $this->actingAs($this->chi)->get(route('admin.anagrafiche.index', ['da_verificare' => 1]))->assertOk()->viewData('page')['props'];
    expect(collect($filtrate['anagrafiche'])->pluck('nome')->all())->toBe(['Anna Verdi'])
        ->and($filtrate['meta']['total'])->toBe(1)
        ->and($filtrate['filters'])->toMatchArray(['da_verificare' => '1'])
        ->and($filtrate['da_verificare_count'])->toBe(1);

    // Spento (`0`) è come assente; il filtro si somma agli altri.
    $spento = $this->actingAs($this->chi)->get(route('admin.anagrafiche.index', ['da_verificare' => 0]))->assertOk()->viewData('page')['props'];
    expect($spento['anagrafiche'])->toHaveCount(2);

    $conNome = $this->actingAs($this->chi)->get(route('admin.anagrafiche.index', ['da_verificare' => 1, 'nome' => 'Mario']))->assertOk()->viewData('page')['props'];
    expect($conNome['anagrafiche'])->toHaveCount(0);

    $this->actingAs($this->chi)->get(route('admin.anagrafiche.index', ['da_verificare' => 'forse']))->assertSessionHasErrors('da_verificare');
});

test('la scheda dell\'anagrafica dà il motivo nel suo JSON', function () {
    $props = $this->actingAs($this->chi)->get(route('admin.anagrafiche.show', $this->segnata))->assertOk()->viewData('page')['props'];

    expect($props['anagrafica']['da_verificare'])->toBe(DA_VERIFICARE_MOTIVO);
});

test('senza «Modifica anagrafiche» non si segna come verificata, e il segno resta', function () {
    foreach (['Solo pannello', 'Consultazione'] as $ruolo) {
        $this->actingAs(daVerificareUtente($ruolo))
            ->patch(route('admin.anagrafiche.verificata', $this->segnata))
            ->assertForbidden();

        expect($this->segnata->fresh()->da_verificare, $ruolo)->toBe(DA_VERIFICARE_MOTIVO);
    }

    // Chi non è del pannello non arriva nemmeno alla rotta.
    $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
        ->patch(route('admin.anagrafiche.verificata', $this->segnata))
        ->assertForbidden();

    // E da ospite si va all'accesso.
    auth()->logout();
    $this->patch(route('admin.anagrafiche.verificata', $this->segnata))->assertRedirect(route('login'));

    expect($this->segnata->fresh()->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);
});

test('senza «Modifica anagrafiche» la modifica non tocca il segno, senza «Crea anagrafiche» la creazione non lo scrive', function () {
    $consulta = daVerificareUtente('Consultazione');

    $this->actingAs($consulta)->put(route('admin.anagrafiche.update', $this->segnata), daVerificareModificaSenzaSegno($this->segnata, ['da_verificare' => null]))
        ->assertForbidden();
    expect($this->segnata->fresh()->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);

    $this->actingAs($consulta)->post(route('admin.anagrafiche.store'), [
        'nome' => 'Luca Bianchi', 'indirizzo' => 'Via Po 2', 'condomini' => [$this->aurora->id], 'da_verificare' => DA_VERIFICARE_MOTIVO,
    ])->assertForbidden();
    expect(Anagrafica::where('nome', 'Luca Bianchi')->exists())->toBeFalse();
});

test('un agente (l\'app dei condòmini) crea con il segno e legge l\'id, modifica senza toglierlo, lo toglie con «Segna come verificata»; il registro tiene le scritture', function () {
    [$chiave, $testo] = ChiaveAgente::genera('App dei condòmini', $this->chi, false);

    // Creazione: l'id della scheda nuova arriva in `rimanda_a`.
    $creata = $this->withToken($testo)->postJson('/admin/anagrafiche', [
        'nome' => 'Luca Bianchi', 'indirizzo' => 'Via Po 2', 'condomini' => [$this->aurora->id], 'da_verificare' => DA_VERIFICARE_MOTIVO,
    ]);
    $nuova = Anagrafica::where('nome', 'Luca Bianchi')->firstOrFail();
    $creata->assertOk()->assertJsonPath('ok', true)->assertJsonPath('rimanda_a', '/admin/anagrafiche?creata='.$nuova->id);
    expect($nuova->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);

    // Modifica di email e telefono, senza il campo: il segno resta.
    $this->withToken($testo)->putJson('/admin/anagrafiche/'.$nuova->id, daVerificareModificaSenzaSegno($nuova, ['email' => 'luca@example.com']))
        ->assertOk()->assertJsonPath('ok', true);
    expect($nuova->fresh()->email)->toBe('luca@example.com')
        ->and($nuova->fresh()->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);

    // Il segno si legge dalla pagina della scheda.
    $this->withToken($testo)->getJson('/admin/anagrafiche/'.$nuova->id)
        ->assertOk()->assertJsonPath('dati.anagrafica.da_verificare', DA_VERIFICARE_MOTIVO);

    // «Segna come verificata».
    $this->withToken($testo)->patchJson('/admin/anagrafiche/'.$nuova->id.'/verificata')
        ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('rimanda_a', '/admin/anagrafiche/'.$nuova->id.'/edit');
    expect($nuova->fresh()->da_verificare)->toBeNull();

    expect(AzioneAgente::where('chiave_id', $chiave->id)->orderBy('id')->get(['metodo', 'rotta', 'stato'])->map->only(['metodo', 'rotta', 'stato'])->all())
        ->toBe([
            ['metodo' => 'POST', 'rotta' => 'admin.anagrafiche.store', 'stato' => 200],
            ['metodo' => 'PUT', 'rotta' => 'admin.anagrafiche.update', 'stato' => 200],
            ['metodo' => 'PATCH', 'rotta' => 'admin.anagrafiche.verificata', 'stato' => 200],
        ]);
});

test('una chiave di sola lettura non segna come verificata', function () {
    [, $testo] = ChiaveAgente::genera('Solo lettura', $this->chi, true);

    $this->withToken($testo)->patchJson('/admin/anagrafiche/'.$this->segnata->id.'/verificata')->assertForbidden();

    expect($this->segnata->fresh()->da_verificare)->toBe(DA_VERIFICARE_MOTIVO);
});
