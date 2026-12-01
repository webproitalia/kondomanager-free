<?php

/*
 * La pagina «Quaderno di lavoro» per le persone dello studio (Web Pro Italia, 01/12/2026): le note dalla più recente con i
 * filtri, la nota scritta da una persona e corretta solo da lei, e chi la può aprire (chi ha il pannello, e nessun altro).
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

it('una persona scrive una nota dalla pagina: torna alla pagina con il messaggio; la nota è sua e la corregge solo lei', function () {
    $this->actingAs($this->utente);

    $this->withHeaders(['X-Inertia' => 'true'])->from('/admin/quaderno')->post('/admin/quaderno', [
        'condominio_id' => $this->condominio->id, 'da_fare' => 'Domani ricomincia dalla Residenza Le Ginestre: prima le fatture di ottobre.',
    ])->assertRedirect('/admin/quaderno')->assertSessionHas('message.message', 'Nota scritta nel quaderno.');

    $nota = QuadernoVoce::sole();
    expect($nota->user_id)->toBe($this->utente->id)
        ->and($nota->chiave_agente_id)->toBeNull()
        ->and($nota->autore)->toBe('Studio Prova');

    $this->withHeaders(['X-Inertia' => 'true'])->from('/admin/quaderno')->patch("/admin/quaderno/{$nota->id}", ['da_fare' => 'Prima i solleciti.'])
        ->assertRedirect('/admin/quaderno')->assertSessionHas('message.message', 'Nota corretta.');
    expect($nota->fresh()->da_fare)->toBe('Prima i solleciti.');

    // Una collega non la corregge.
    $collega = User::factory()->create(['name' => 'Segreteria']);
    $collega->assignRole('amministratore');
    $this->actingAs($collega)->patch("/admin/quaderno/{$nota->id}", ['da_fare' => 'No'])->assertForbidden();
});

it('mostra le note dalla più recente, con i numeri del registro sotto quelle degli assistenti e le opzioni dei filtri', function () {
    $claude = quaChiave($this->utente, 'Claude');
    quaFunzioniDiProva();
    $this->withToken($claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->travel(1)->minutes();
    $this->withToken($claude)->postJson('/admin/quaderno', ['condominio_id' => $this->condominio->id, 'fatto' => 'Pagate due fatture.'])->assertCreated();
    $this->flushHeaders();
    app('auth')->forgetGuards();

    $this->travel(1)->minutes();
    $this->actingAs($this->utente);
    $this->post('/admin/quaderno', ['da_sapere' => 'Il fornitore delle pulizie ha cambiato IBAN.'])->assertCreated();

    $this->get('/admin/quaderno')->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->component('quaderno/QuadernoIndex')
        ->has('note.data', 2)
        ->where('note.data.0.da_sapere', 'Il fornitore delle pulizie ha cambiato IBAN.')
        ->where('note.data.0.chi', ['nome' => 'Studio Prova', 'assistente' => false])
        ->where('note.data.0.propria', true)
        ->where('note.data.0.registro', null)
        ->where('note.data.1.chi', ['nome' => 'Claude', 'assistente' => true])
        ->where('note.data.1.propria', false)
        ->where('note.data.1.registro.scritture', 1)
        ->where('note.meta.total', 2)
        ->where('opzioni.condomini.0.nome', 'Residenza Le Ginestre')
        ->where('opzioni.chi', fn ($chi) => collect($chi)->pluck('nome')->all() === ['Claude', 'Studio Prova']));

    $this->get('/admin/quaderno?condominio=studio')->assertOk()->assertInertia(fn (Pagina $p) => $p->has('note.data', 1)->where('filtri.condominio', 'studio'));
});

it('⚠️ chi non ha il pannello non vede il quaderno e non ci scrive', function () {
    $condomino = User::factory()->create();
    $this->actingAs($condomino);

    $this->get('/admin/quaderno')->assertForbidden();
    $this->post('/admin/quaderno', ['fatto' => 'No'])->assertForbidden();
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
    $this->post('/admin/quaderno', ['fatto' => 'Telefonato al fornitore.'])->assertCreated()->assertJsonPath('nota.chi.nome', 'Collaboratrice');
});
