<?php

/*
 * La pagina «Quaderno di lavoro» per le persone dello studio (Web Pro Italia, 01/12/2026): le voci con i conteggi e i
 * filtri nell'indirizzo, la nota scritta da una persona, e chi la può aprire (chi ha il pannello, e nessun altro).
 */

use App\Models\Condominio;
use App\Models\QuadernoVoce;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Pagina;

require_once __DIR__.'/QuadernoHelpers.php';

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->condominio = Condominio::factory()->create(['nome' => 'Residenza Le Ginestre']);
});

it('una persona scrive una nota dalla pagina: torna alla pagina con il messaggio, e la voce è sua, senza chiave', function () {
    $this->actingAs($this->utente);

    $this->withHeaders(['X-Inertia' => 'true'])->from('/admin/quaderno')->post('/admin/quaderno', [
        'titolo' => 'Domani ricomincia dalla Residenza Le Ginestre', 'condominio_id' => $this->condominio->id,
        'da_fare' => 'Ricomincia dagli incassi di ottobre.', 'stato' => 'in_attesa',
    ])->assertRedirect('/admin/quaderno')->assertSessionHas('message.type', 'success');

    $voce = QuadernoVoce::sole();
    expect($voce->user_id)->toBe($this->utente->id)
        ->and($voce->chiave_agente_id)->toBeNull()
        ->and($voce->autore)->toBe('Studio Prova')
        ->and($voce->stato)->toBe('in_attesa')
        ->and($voce->fine_at)->not->toBeNull();

    // La stessa persona può chiuderla, e una sua voce in corso segue la regola di una per volta.
    $this->withHeaders(['X-Inertia' => 'true'])->from('/admin/quaderno')->post('/admin/quaderno', ['titolo' => 'Controllo dei saldi'])->assertRedirect('/admin/quaderno');
    $this->withHeaders(['X-Inertia' => 'true'])->from('/admin/quaderno')->post('/admin/quaderno', ['titolo' => 'Fatture'])
        ->assertRedirect('/admin/quaderno')->assertSessionHas('message.type', 'warning');
    expect(QuadernoVoce::where('stato', 'in_corso')->pluck('titolo')->all())->toBe(['Fatture']);

    $this->withHeaders(['X-Inertia' => 'true'])->from('/admin/quaderno')->post("/admin/quaderno/{$voce->id}/chiudi", ['da_fare' => 'Fatto da me.'])
        ->assertRedirect('/admin/quaderno')->assertSessionHas('message.message', fn ($m) => str_contains($m, 'è stata chiusa come finita'));
});

it('mostra le voci più recenti con i conteggi, le opzioni dei filtri e il lavoro degli agenti senza voce', function () {
    $claude = quaChiave($this->utente, 'Claude');
    quaFunzioniDiProva();
    $this->withToken($claude)->postJson('/admin/quaderno', ['titolo' => 'Fatture Residenza Le Ginestre', 'condominio_id' => $this->condominio->id])->assertCreated();
    $id = QuadernoVoce::value('id');
    $this->withToken($claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->withToken($claude)->postJson("/admin/quaderno/{$id}/chiudi", ['da_fare' => 'Niente.'])->assertOk();
    $this->withToken($claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->flushHeaders();
    app('auth')->forgetGuards();

    $this->actingAs($this->utente);
    $this->post('/admin/quaderno', ['titolo' => 'Nota dello studio'])->assertCreated();

    $this->get('/admin/quaderno')->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->component('quaderno/QuadernoIndex')
        ->has('voci.data', 2)
        ->where('voci.data.0.titolo', 'Nota dello studio')
        ->where('voci.data.0.chi.agente', false)
        ->where('voci.data.1.chi.nome', 'Claude')
        ->where('voci.data.1.registro.scritture', 1)
        ->where('voci.meta.total', 2)
        ->where('conteggi.in_corso', 1)
        ->where('conteggi.finito', 1)
        ->where('senza_voce.gruppi.0.chiave.nome', 'Claude')
        ->where('senza_voce.gruppi.0.scritture', 1)
        ->where('opzioni.condomini.0.nome', 'Residenza Le Ginestre')
        ->where('opzioni.chi', fn ($chi) => collect($chi)->pluck('valore')->contains('utente-'.$this->utente->id) && collect($chi)->pluck('nome')->contains('Claude'))
        // Le voci aperte e «tu» sono per gli agenti.
        ->missing('aperte')
        ->missing('tu'));

    $this->get('/admin/quaderno?stato=in_corso&condominio=studio')->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->has('voci.data', 1)
        ->where('filtri.stato', 'in_corso')
        ->where('filtri.condominio', 'studio')
        ->where('senza_voce.gruppi', []));
});

it('⚠️ chi non ha il pannello non vede il quaderno e non ci scrive', function () {
    $condomino = User::factory()->create();
    $this->actingAs($condomino);

    $this->get('/admin/quaderno')->assertForbidden();
    $this->post('/admin/quaderno', ['titolo' => 'No'])->assertForbidden();
    expect(QuadernoVoce::count())->toBe(0);

    auth()->logout();
    $this->get('/admin/quaderno')->assertRedirect('/login');
});

it('un collaboratore dello studio lo legge e ci scrive', function () {
    $ruolo = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'collaboratore', 'guard_name' => 'web']);
    $collaboratore = User::factory()->create(['name' => 'Collaboratrice']);
    $collaboratore->assignRole($ruolo);
    $this->actingAs($collaboratore);

    $this->get('/admin/quaderno')->assertOk();
    $this->post('/admin/quaderno', ['titolo' => 'Telefonato al fornitore'])->assertCreated()->assertJsonPath('voce.chi.nome', 'Collaboratrice');
});
