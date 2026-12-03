<?php

use App\Jobs\Agenti\AvvisaSistemaEsterno;
use App\Models\CategoriaFornitore;
use App\Models\Condominio;
use App\Models\Fornitore;
use App\Models\Segnalazione;
use App\Models\SegnalazioneInoltro;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Storico/StoricoHelpers.php';

/*
 * Gli invii al manutentore nella sincronizzazione con l'app dei condòmini (Web Pro Italia, 03/12/2026).
 *
 * UN REGISTRO SOLO, NEL GESTIONALE. Chi fa l'azione manda il messaggio al fornitore; l'altra parte riceve solo
 * l'annotazione e non manda niente. Quando l'invio nasce nell'app, l'app ha già scritto al fornitore: qui arriva come
 * riga del registro, una volta sola anche se l'app la rimanda, e dal gestionale non parte nessuna email. Nella risposta
 * torna il registro intero, con gli invii fatti nel gestionale: l'app li mostra e non li rimanda al fornitore.
 *
 * Le chiamate passano dal ponte degli agenti, con una chiave, come fa l'app. Tutti i nomi sono finti.
 */

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->chiave = stoChiave($this->utente);
    $this->condominio = Condominio::factory()->create(['nome' => 'Condominio Aurora']);
    $this->fornitore = Fornitore::forceCreate([
        'ragione_sociale' => 'Termoidraulica Bianchi', 'email' => 'bianchi@prova.it',
        'categoria_id' => CategoriaFornitore::firstOrCreate(['name' => 'Idraulico'])->id,
    ]);

    // La posta accesa: se da qui partisse un'email, i test la vedrebbero.
    config(['mail.default' => 'array']);
    Mail::fake();
    Notification::fake();

    $this->corpo = fn (array $altro = []) => $altro + [
        'titolo' => 'Perdita in cantina', 'testo' => 'C\'è acqua sotto la scala B.', 'stato' => 'aperta', 'stato_base' => 'aperta',
        'condominio' => ['id' => $this->condominio->id],
    ];
    $this->sincronizza = fn (array $altro = [], string $rif = 'S-77') => $this->withToken($this->chiave)
        ->putJson("/agenti/esterni/portineria/segnalazioni/{$rif}", ($this->corpo)($altro));
});

it('⚠️ l\'app manda un invio: nasce una riga sola anche rimandandolo, dal gestionale non parte nessuna email, e torna nella risposta', function () {
    $invio = ['rif' => 'inv-1', 'fornitore_id' => $this->fornitore->id, 'canale' => 'whatsapp', 'quando' => '2026-12-03T10:30:00+01:00',
        'da' => 'Portiere Prova', 'messaggio' => 'Gli ho scritto su WhatsApp, passa domani.'];

    $prima = ($this->sincronizza)(['inoltri' => [$invio]]);
    $id = Segnalazione::sole()->id;
    $riga = SegnalazioneInoltro::sole();

    // La busta del ponte degli agenti e, dentro `dati`, la risposta della sincronizzazione con `inoltri`.
    $prima->assertOk()->assertExactJson([
        'ok' => true, 'stato' => 200, 'prova' => false, 'tipo' => 'dati',
        'dati' => [
            'id' => $id, 'creata' => true, 'stato' => 'aperta', 'urgente' => false, 'priorita' => 'media',
            'condominio' => ['id' => $this->condominio->id], 'persona_trovata' => null,
            'url' => route('admin.segnalazioni.show', $id), 'commenti' => [],
            'inoltri' => [[
                'id' => $riga->id, 'rif' => 'inv-1', 'origine' => 'portineria',
                'fornitore' => ['id' => $this->fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => 'Idraulico'],
                'canale' => 'whatsapp', 'esito_invio' => 'non_inviata', 'quando' => $riga->created_at->toIso8601String(), 'da' => 'Portiere Prova',
            ]],
            'inoltri_saltati' => [],
        ],
    ]);

    expect($riga->only(['segnalazione_id', 'fornitore_id', 'canale', 'messaggio', 'email_destinatario', 'esito_invio', 'origine', 'riferimento_esterno', 'creato_da', 'autore_nome']))->toBe([
        'segnalazione_id' => $id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'whatsapp', 'messaggio' => 'Gli ho scritto su WhatsApp, passa domani.',
        'email_destinatario' => null, 'esito_invio' => 'non_inviata', 'origine' => 'portineria', 'riferimento_esterno' => 'inv-1',
        'creato_da' => $this->utente->id, 'autore_nome' => 'Portiere Prova',
    ])->and($riga->created_at->copy()->utc()->toDateTimeString())->toBe('2026-12-03 09:30:00');

    // Rimandato uguale, e poi con dati cambiati: non si duplica e non si modifica.
    ($this->sincronizza)(['inoltri' => [$invio]])->assertOk()->assertJsonCount(1, 'dati.inoltri');
    ($this->sincronizza)(['inoltri' => [['canale' => 'telefono', 'da' => 'Un altro', 'messaggio' => 'Cambiato'] + $invio]])->assertOk()
        ->assertJsonPath('dati.inoltri.0.canale', 'whatsapp')->assertJsonPath('dati.inoltri.0.da', 'Portiere Prova')->assertJsonPath('dati.creata', false);

    expect(SegnalazioneInoltro::count())->toBe(1)->and(SegnalazioneInoltro::sole()->messaggio)->toBe('Gli ho scritto su WhatsApp, passa domani.');

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('⚠️ anche un invio «per email» fatto dall\'app non fa partire niente da qui: l\'email l\'ha già mandata l\'app', function () {
    ($this->sincronizza)(['inoltri' => [['rif' => 'inv-2', 'fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'esito_invio' => 'inviata', 'da' => 'Portiere Prova']]])
        ->assertOk()->assertJsonPath('dati.inoltri.0.esito_invio', 'inviata')->assertJsonPath('dati.inoltri.0.canale', 'email');

    Mail::assertNothingSent();
    Notification::assertNothingSent();
    expect(SegnalazioneInoltro::sole()->email_destinatario)->toBeNull();
});

it('`inoltri_tolti`: l\'app toglie i suoi invii, e solo i suoi', function () {
    ($this->sincronizza)(['inoltri' => [
        ['rif' => 'inv-1', 'fornitore_id' => $this->fornitore->id, 'canale' => 'whatsapp'],
        ['rif' => 'inv-2', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono'],
    ]])->assertOk()->assertJsonCount(2, 'dati.inoltri');

    $segnalazione = Segnalazione::sole();
    // Uno fatto nel gestionale, e uno di un altro sistema esterno con lo stesso riferimento: non sono suoi.
    $delGestionale = SegnalazioneInoltro::create(['segnalazione_id' => $segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'email',
        'esito_invio' => 'inviata', 'origine' => 'gestionale', 'creato_da' => $this->utente->id]);
    $diUnAltro = SegnalazioneInoltro::create(['segnalazione_id' => $segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'a_voce',
        'esito_invio' => 'non_inviata', 'origine' => 'altra-app', 'riferimento_esterno' => 'inv-1']);

    $risposta = ($this->sincronizza)(['inoltri_tolti' => ['inv-1', 'mai-esistito']]);

    $risposta->assertOk()->assertJsonCount(3, 'dati.inoltri');
    expect(collect($risposta->json('dati.inoltri'))->map(fn ($i) => [$i['origine'], $i['rif']])->all())->toEqualCanonicalizing([
        ['portineria', 'inv-2'], ['gestionale', null], ['altra-app', 'inv-1'],
    ])->and($delGestionale->fresh())->not->toBeNull()->and($diUnAltro->fresh())->not->toBeNull();

    // Tolto e rimandato nella stessa chiamata: vince il «tolto».
    ($this->sincronizza)(['inoltri' => [['rif' => 'inv-2', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono']], 'inoltri_tolti' => ['inv-2']])
        ->assertOk()->assertJsonCount(2, 'dati.inoltri');
    expect(SegnalazioneInoltro::where('origine', 'portineria')->count())->toBe(0);
});

it('⚠️ un fornitore che non esiste: quella riga si salta e lo si dice, il resto della sincronizzazione va avanti', function () {
    $risposta = ($this->sincronizza)([
        'commenti' => [['rif' => 'c1', 'testo' => 'Grazie.', 'da' => 'condomino', 'autore' => 'Anna Verdi']],
        'inoltri' => [
            ['rif' => 'inv-1', 'fornitore_id' => 999999, 'canale' => 'telefono'],
            ['rif' => 'inv-2', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono'],
        ],
    ]);

    $risposta->assertOk()->assertJsonPath('dati.creata', true)->assertJsonCount(1, 'dati.inoltri')->assertJsonPath('dati.inoltri.0.rif', 'inv-2')
        ->assertJsonPath('dati.inoltri_saltati', [['rif' => 'inv-1', 'motivo' => 'Il fornitore 999999 non c\'è nell\'elenco dei fornitori del gestionale.']]);

    expect(SegnalazioneInoltro::count())->toBe(1)->and(Segnalazione::sole()->tuttiICommenti()->count())->toBe(1);
});

it('un riferimento già usato per un\'altra segnalazione si salta, e lo si dice', function () {
    ($this->sincronizza)(['inoltri' => [['rif' => 'inv-1', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono']]])->assertOk();

    ($this->sincronizza)(['inoltri' => [['rif' => 'inv-1', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono']]], 'S-78')
        ->assertOk()->assertJsonPath('dati.inoltri', [])
        ->assertJsonPath('dati.inoltri_saltati', [['rif' => 'inv-1', 'motivo' => 'Questo riferimento è già usato per un invio di un\'altra segnalazione.']]);

    expect(SegnalazioneInoltro::count())->toBe(1);
});

it('i campi sbagliati di un invio si rifiutano con la frase: senza riferimento, canale non previsto', function () {
    ($this->sincronizza)(['inoltri' => [['fornitore_id' => $this->fornitore->id, 'canale' => 'piccione']]])
        ->assertStatus(422)->assertJsonPath('ok', false)->assertJsonStructure(['errori' => ['inoltri.0.rif', 'inoltri.0.canale']]);

    expect(Segnalazione::count())->toBe(0)->and(SegnalazioneInoltro::count())->toBe(0);
});

it('⚠️ un invio che arriva dall\'app non forza lo stato e non rimanda l\'avviso all\'app (sarebbe un\'eco)', function () {
    config(['agenti.webhook_url' => 'https://app.prova.it/kondo', 'agenti.webhook_segreto' => 'segreto-di-prova']);
    ($this->sincronizza)()->assertOk();
    Queue::fake();

    // L'app manda lo stato di sempre («aperta») e un invio nuovo: qui resta «aperta», lo stato lo decide la regola di prima.
    ($this->sincronizza)(['inoltri' => [['rif' => 'inv-1', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono']]])
        ->assertOk()->assertJsonPath('dati.stato', 'aperta')->assertJsonCount(1, 'dati.inoltri');
    expect(Segnalazione::sole()->stato)->toBe('aperta');

    // Se l'app, facendo l'invio, ha anche cambiato lo stato, arriva con la regola di sempre.
    ($this->sincronizza)(['stato' => 'in_lavorazione', 'inoltri' => [['rif' => 'inv-1', 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono']]])
        ->assertOk()->assertJsonPath('dati.stato', 'in_lavorazione');
    expect(Segnalazione::sole()->stato)->toBe('in lavorazione');

    ($this->sincronizza)(['stato' => 'in_lavorazione', 'stato_base' => 'in_lavorazione', 'inoltri_tolti' => ['inv-1']])->assertOk()->assertJsonPath('dati.inoltri', []);

    Queue::assertNotPushed(AvvisaSistemaEsterno::class);
});

it('nella risposta tornano anche gli invii fatti nel gestionale, con il nome di chi li ha fatti: l\'app li mostra e non manda niente', function () {
    ($this->sincronizza)()->assertOk()->assertJsonPath('dati.inoltri', [])->assertJsonPath('dati.inoltri_saltati', []);
    $segnalazione = Segnalazione::sole();
    $this->utente->update(['name' => 'Giulia Prova']);

    // Dal pannello, con il login e senza la chiave.
    $this->withoutToken()->actingAs($this->utente)->post("/admin/segnalazioni/{$segnalazione->id}/inoltri", ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?'])->assertRedirect();
    $riga = SegnalazioneInoltro::sole();

    // Dopo l'avviso «è cambiata» l'app si rimette in pari: manda il suo stato di prima e riceve quello del gestionale.
    ($this->sincronizza)()->assertOk()
        ->assertJsonPath('dati.stato', 'in_lavorazione')
        ->assertJsonPath('dati.inoltri', [[
            'id' => $riga->id, 'rif' => null, 'origine' => 'gestionale',
            'fornitore' => ['id' => $this->fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => 'Idraulico'],
            'canale' => 'email', 'esito_invio' => 'inviata', 'quando' => $riga->created_at->toIso8601String(), 'da' => 'Giulia Prova',
        ]]);
});
