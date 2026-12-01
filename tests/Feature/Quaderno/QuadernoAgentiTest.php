<?php

/*
 * Il quaderno di lavoro usato dagli assistenti AI con la loro chiave (Web Pro Italia, 01/12/2026): scrivere la nota alla
 * fine di un lavoro, i numeri del registro che il gestionale aggiunge da solo (dalla nota precedente dello stesso
 * assistente fino a questa), correggere solo le proprie, la prova che non lascia niente, la chiave di sola lettura, i
 * filtri e il catalogo.
 */

use App\Models\AzioneAgente;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\QuadernoVoce;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/QuadernoHelpers.php';

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->claude = quaChiave($this->utente, 'Claude');
    $this->maeve = quaChiave($this->utente, 'Maeve');
    $this->condominio = Condominio::factory()->create(['nome' => 'Residenza Le Ginestre']);
    quaFunzioniDiProva();
});

it('un assistente scrive una nota: chi (il suo nome), condominio e i tre testi; la risposta la descrive', function () {
    $risposta = $this->withToken($this->claude)->postJson('/admin/quaderno', [
        'condominio_id' => $this->condominio->id,
        'fatto' => 'Registrati 14 incassi su 17.', 'da_fare' => 'Restano 3 bonifici senza causale.', 'da_sapere' => 'Il bonifico del 18/11 va diviso in due.',
    ]);

    $risposta->assertStatus(201)->assertJson(['ok' => true, 'tipo' => 'dati', 'dati' => [
        'salvato' => true, 'messaggio' => 'Nota scritta nel quaderno.',
        'nota' => [
            'chi' => ['nome' => 'Claude', 'assistente' => true],
            'condominio' => ['id' => $this->condominio->id, 'nome' => 'Residenza Le Ginestre', 'eliminato' => false],
            'fatto' => 'Registrati 14 incassi su 17.', 'da_fare' => 'Restano 3 bonifici senza causale.', 'da_sapere' => 'Il bonifico del 18/11 va diviso in due.',
            'propria' => true, 'corretta' => null,
        ],
    ]]);

    $nota = QuadernoVoce::sole();
    expect($nota->autore)->toBe('Claude')
        ->and($nota->chiave_agente_id)->toBe(ChiaveAgente::where('nome', 'Claude')->value('id'))
        ->and($nota->user_id)->toBe($this->utente->id)
        ->and(AzioneAgente::latest('id')->value('rotta'))->toBe('admin.quaderno.store');
});

it('una nota vuota non si scrive: lo dice con una frase', function () {
    $risposta = $this->withToken($this->claude)->postJson('/admin/quaderno', ['condominio_id' => $this->condominio->id, 'fatto' => '']);

    $risposta->assertStatus(422);
    expect($risposta->json('errori'))->toBe(['fatto' => ['La nota è vuota: scrivi almeno una cosa fra che cosa hai fatto, da dove ripartire e che cosa sapere.']])
        ->and(QuadernoVoce::count())->toBe(0);

    // Correggere senza toccare i testi va bene; svuotarli tutti no.
    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['fatto' => 'Qualcosa.'])->json('dati.nota.id');
    $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['condominio_id' => $this->condominio->id])->assertOk();
    $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['fatto' => ''])->assertStatus(422);
    $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['fatto' => '', 'da_fare' => 'Da qui.'])->assertOk();
});

it('⚠️ sotto la nota i numeri del registro: le scritture dello stesso assistente dalla sua nota precedente fino a questa', function () {
    // Prima della prima nota: conta (le 24 ore prima), tranne quello che è più vecchio.
    $this->travel(-30)->hours();
    $this->withToken($this->claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->travelBack();
    $this->withToken($this->claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->travel(1)->minutes();
    $prima = $this->withToken($this->claude)->postJson('/admin/quaderno', ['fatto' => 'Primo lavoro.'])->json('dati.nota');
    expect($prima['registro'])->toMatchArray(['scritture' => 1, 'rifiutate' => 0, 'dalla_nota_precedente' => false]);

    // Il lavoro dopo la prima nota.
    $this->travel(2)->minutes();
    $this->withToken($this->claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->withToken($this->claude)->postJson("/admin/gestionale/{$this->condominio->id}/prova-quaderno")->assertOk();
    $this->withToken($this->claude)->postJson('/prova-quaderno/rifiuta')->assertStatus(422);
    $this->withToken($this->claude)->postJson('/prova-quaderno/rifiuta')->assertStatus(422);
    // Una prova non è una scrittura; un altro assistente non entra nei numeri di questo.
    $this->withToken($this->claude)->withHeaders(['X-Kondo-Prova' => '1'])->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->flushHeaders();
    $this->withToken($this->maeve)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->travel(1)->minutes();
    $seconda = $this->withToken($this->claude)->postJson('/admin/quaderno', ['fatto' => 'Pagate due fatture.'])->json('dati.nota');

    expect($seconda['registro'])->toMatchArray(['scritture' => 2, 'rifiutate' => 2, 'dalla_nota_precedente' => true])
        ->and($seconda['registro']['dal'])->toBe(QuadernoVoce::find($prima['id'])->created_at->toIso8601String())
        ->and(collect($seconda['registro']['funzioni'])->pluck('nome')->all())->toEqualCanonicalizing(['prova · quaderno · scrivi', 'prova · quaderno · condominio', 'prova · quaderno · rifiuta'])
        ->and($seconda['registro']['rifiuti'])->toBe([['rotta' => 'prova.quaderno.rifiuta', 'nome' => 'prova · quaderno · rifiuta', 'motivo' => 'La cassa non ha abbastanza saldo per questo pagamento.', 'campi' => 'cassa_id', 'volte' => 2]]);

    // Rileggendo il quaderno i numeri sono gli stessi, e quelli della prima nota non cambiano; le note delle persone non ne hanno.
    $this->travel(1)->minutes();
    $note = collect($this->withToken($this->claude)->getJson('/admin/quaderno')->assertOk()->json('dati.note.data'))->keyBy('id');
    expect($note[$seconda['id']]['registro']['scritture'])->toBe(2)
        ->and($note[$prima['id']]['registro']['scritture'])->toBe(1);
});

it('un\'anteprima (una POST che non scrive) non è una scrittura; il suo rifiuto sì', function () {
    $riga = fn (string $rotta, int $stato) => new AzioneAgente(['metodo' => 'POST', 'rotta' => $rotta, 'percorso' => '/x', 'stato' => $stato, 'prova' => false, 'motivo' => $stato >= 400 ? 'No.' : null]);

    $r = app(\App\Services\Quaderno\RegistroQuaderno::class)->riassunto(collect([
        $riga('admin.gestionale.storico.anteprima', 200), $riga('admin.gestionale.lettere.pdf-anteprima', 200), $riga('admin.gestionale.movimenti-rate.ordine', 200),
        $riga('admin.gestionale.fatture.importa-xml', 200), $riga('admin.gestionale.storico.anteprima', 422), $riga('admin.gestionale.storico.lotti.store', 201),
        new AzioneAgente(['metodo' => 'POST', 'rotta' => 'admin.anagrafiche.store', 'percorso' => '/x', 'stato' => 422, 'prova' => false, 'motivo' => 'Il campo nome è richiesto (and 1 more error)']),
    ]));

    expect($r['scritture'])->toBe(1)->and($r['rifiutate'])->toBe(2)
        ->and(collect($r['funzioni'])->pluck('nome')->all())->toBe(['storico · lotti · crea', 'storico · anteprima', 'anagrafiche · crea'])
        ->and(collect($r['rifiuti'])->pluck('motivo')->all())->toContain('Il campo nome è richiesto');
});

it('⚠️ si corregge solo una nota propria: lo stesso assistente sì, un altro assistente o una persona no', function () {
    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['fatto' => 'Primo testo.', 'da_sapere' => 'Da tenere.'])->json('dati.nota.id');

    $this->withToken($this->maeve)->patchJson("/admin/quaderno/{$id}", ['fatto' => 'No'])
        ->assertForbidden()->assertJsonPath('messaggio', 'Si corregge solo una nota propria: questa l\'ha scritta Claude.');

    $this->travel(1)->minutes();
    $corretta = $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['fatto' => 'Testo corretto.', 'condominio_id' => $this->condominio->id]);
    $corretta->assertOk()->assertJsonPath('dati.nota.fatto', 'Testo corretto.')->assertJsonPath('dati.nota.da_sapere', 'Da tenere.')->assertJsonPath('dati.nota.condominio.nome', 'Residenza Le Ginestre');
    expect($corretta->json('dati.nota.corretta'))->not->toBeNull();

    $this->flushHeaders();
    $this->actingAs($this->utente)->patchJson("/admin/quaderno/{$id}", ['fatto' => 'No'])->assertForbidden();
    expect(QuadernoVoce::find($id)->fatto)->toBe('Testo corretto.');
});

it('⚠️ in prova (X-Kondo-Prova) dice che la nota verrebbe scritta, e non resta niente', function () {
    $prova = $this->withToken($this->claude)->withHeaders(['X-Kondo-Prova' => '1'])->postJson('/admin/quaderno', ['fatto' => 'Prova.']);

    $prova->assertOk()->assertJson(['ok' => true, 'prova' => true, 'dati' => ['salvato' => false, 'nota' => ['id' => null]]]);
    expect($prova->json('dati.messaggio'))->toBe('Prova: la nota verrebbe scritta nel quaderno. Era una prova: non è stato scritto niente.')
        ->and(QuadernoVoce::count())->toBe(0);
});

it('⚠️ una chiave di sola lettura legge il quaderno e non ci scrive', function () {
    $lettore = quaChiave($this->utente, 'Lettore', true);
    $this->withToken($this->claude)->postJson('/admin/quaderno', ['fatto' => 'Lavoro di Claude.'])->assertCreated();

    $this->withToken($lettore)->getJson('/admin/quaderno')->assertOk()->assertJsonPath('dati.note.data.0.fatto', 'Lavoro di Claude.')->assertJsonPath('dati.note.data.0.propria', false);
    $this->withToken($lettore)->postJson('/admin/quaderno', ['fatto' => 'No'])->assertForbidden()->assertJsonPath('messaggio', 'Questa chiave è di sola lettura: può consultare, non modificare.');
    expect(QuadernoVoce::count())->toBe(1);
});

it('leggere: dalla più recente, con i filtri per condominio (o tutto lo studio) e per chi', function () {
    $altro = Condominio::factory()->create(['nome' => 'Le Magnolie']);
    $a = $this->withToken($this->claude)->postJson('/admin/quaderno', ['condominio_id' => $this->condominio->id, 'fatto' => 'A'])->json('dati.nota.id');
    $this->travel(1)->minutes();
    $b = $this->withToken($this->maeve)->postJson('/admin/quaderno', ['condominio_id' => $altro->id, 'fatto' => 'B'])->json('dati.nota.id');
    $this->travel(1)->minutes();
    $c = $this->withToken($this->claude)->postJson('/admin/quaderno', ['da_fare' => 'C'])->json('dati.nota.id');

    $ids = fn (string $filtri = '') => collect($this->withToken($this->claude)->getJson('/admin/quaderno'.($filtri ? '?'.$filtri : ''))->assertOk()->json('dati.note.data'))->pluck('id')->all();
    expect($ids())->toBe([$c, $b, $a])
        ->and($ids('condominio='.$this->condominio->id))->toBe([$a])
        ->and($ids('condominio=studio'))->toBe([$c])
        ->and($ids('chi=chiave-'.ChiaveAgente::where('nome', 'Maeve')->value('id')))->toBe([$b]);

    $opzioni = $this->withToken($this->claude)->getJson('/admin/quaderno')->json('dati.opzioni.chi');
    expect(collect($opzioni)->pluck('nome')->all())->toBe(['Claude', 'Maeve']);

    $this->withToken($this->claude)->getJson('/admin/quaderno?chi=tutti')->assertStatus(422);
});

it('il catalogo degli agenti elenca le tre funzioni del quaderno, con i campi del modulo', function () {
    $rotte = collect($this->withToken($this->claude)->getJson('/agenti/catalogo')->assertOk()->json('dati.rotte'))->keyBy('nome');

    expect($rotte->keys()->filter(fn ($n) => str_starts_with($n, 'admin.quaderno.'))->sort()->values()->all())->toBe(['admin.quaderno.index', 'admin.quaderno.store', 'admin.quaderno.update'])
        ->and(array_keys($rotte['admin.quaderno.store']['campi']))->toBe(['condominio_id', 'fatto', 'da_fare', 'da_sapere'])
        ->and($rotte['admin.quaderno.store']['consentita'])->toBeTrue();

    $lettore = quaChiave($this->utente, 'Lettore', true);
    $perLettore = collect($this->withToken($lettore)->getJson('/agenti/catalogo')->json('dati.rotte'))->keyBy('nome');
    expect($perLettore['admin.quaderno.index']['consentita'])->toBeTrue()->and($perLettore['admin.quaderno.store']['consentita'])->toBeFalse();
});

it('⚠️ un condominio eliminato: la nota resta, con il nome di allora', function () {
    $this->withToken($this->claude)->postJson('/admin/quaderno', ['condominio_id' => $this->condominio->id, 'fatto' => 'Caricato Residenza Le Ginestre.'])->assertCreated();

    DB::table('condomini')->where('id', $this->condominio->id)->delete();

    expect($this->withToken($this->claude)->getJson('/admin/quaderno')->json('dati.note.data.0.condominio'))->toBe(['id' => null, 'nome' => 'Residenza Le Ginestre', 'eliminato' => true]);
});
