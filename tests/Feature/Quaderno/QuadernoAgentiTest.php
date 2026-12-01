<?php

/*
 * Il quaderno di lavoro usato dagli agenti AI con la loro chiave (Web Pro Italia, 01/12/2026): aprire, aggiornare e
 * chiudere una voce, una sola voce in corso per chiave, il «fatto» che il gestionale riempie da solo dal registro delle
 * azioni, la prova che non lascia niente, la chiave di sola lettura, i filtri e il catalogo.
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

it('un agente apre una voce: in corso, con la sua chiave e il suo utente, e la risposta la descrive', function () {
    $risposta = $this->withToken($this->claude)->postJson('/admin/quaderno', [
        'titolo' => 'Incassi di novembre', 'condominio_id' => $this->condominio->id,
        'da_fare' => 'Registrare gli incassi dell\'estratto conto di novembre.',
        'riferimenti' => [['tipo' => 'esercizio', 'id' => 4]],
    ]);

    $risposta->assertStatus(201)->assertJson(['ok' => true, 'tipo' => 'dati', 'dati' => [
        'salvato' => true,
        'voce' => [
            'titolo' => 'Incassi di novembre', 'stato' => 'in_corso', 'stato_nome' => 'In corso',
            'condominio' => ['id' => $this->condominio->id, 'nome' => 'Residenza Le Ginestre', 'eliminato' => false],
            'chi' => ['nome' => 'Claude', 'agente' => true, 'utente' => ['nome' => 'Studio Prova']],
            'riferimenti' => [['tipo' => 'esercizio', 'id' => '4', 'nota' => null]],
        ],
    ]]);
    expect($risposta->json('dati.messaggio'))->toStartWith('Aperta la voce n. ')
        ->and($risposta->json('dati.avvisi'))->toBe([]);

    $voce = QuadernoVoce::sole();
    expect($voce->chiave_agente_id)->toBe(ChiaveAgente::where('nome', 'Claude')->value('id'))
        ->and($voce->user_id)->toBe($this->utente->id)
        ->and($voce->autore)->toBe('Claude (con la chiave di Studio Prova)')
        ->and($voce->inizio_at)->not->toBeNull()
        ->and($voce->fine_at)->toBeNull();

    // L'apertura resta nel registro delle azioni, come ogni scrittura di un agente.
    expect(AzioneAgente::latest('id')->first()->rotta)->toBe('admin.quaderno.store');
});

it('⚠️ una sola voce in corso per chiave: la nuova mette in attesa quella di prima e lo dice; con «precedente: finito» la chiude', function () {
    $prima = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Fatture di ottobre'])->json('dati.voce.id');
    $diMaeve = $this->withToken($this->maeve)->postJson('/admin/quaderno', ['titolo' => 'Segnalazioni aperte'])->json('dati.voce.id');

    $seconda = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Incassi di novembre']);

    $seconda->assertCreated();
    expect($seconda->json('dati.avvisi.0'))->toContain("La voce n. {$prima} «Fatture di ottobre»")
        ->toContain('con la stessa chiave, era ancora in corso: ora è in attesa')
        ->toContain('un\'altra conversazione con la stessa chiave');

    $vecchia = QuadernoVoce::find($prima);
    expect($vecchia->stato)->toBe('in_attesa')
        ->and($vecchia->fine_at)->not->toBeNull()
        ->and($vecchia->messa_in_attesa_da)->toBe($seconda->json('dati.voce.id'))
        // La voce di un'altra chiave non si tocca.
        ->and(QuadernoVoce::find($diMaeve)->stato)->toBe('in_corso')
        ->and(QuadernoVoce::where('chiave_agente_id', ChiaveAgente::where('nome', 'Claude')->value('id'))->where('stato', 'in_corso')->count())->toBe(1);

    $terza = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Solleciti', 'precedente' => 'finito']);
    expect($terza->json('dati.avvisi.0'))->toContain('è stata chiusa come finita, come chiesto')
        ->and(QuadernoVoce::find($seconda->json('dati.voce.id'))->stato)->toBe('finito');
});

it('⚠️ il «fatto» si riempie da solo: le azioni della chiave finiscono sulla voce in corso, con riuscite, rifiutate, prove e le frasi dei rifiuti', function () {
    // Prima di aprire la voce: lavoro senza voce.
    $this->withToken($this->claude)->postJson('/prova-quaderno/scrivi')->assertOk();

    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Pagamenti fornitori', 'condominio_id' => $this->condominio->id])->json('dati.voce.id');

    $this->withToken($this->claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->withToken($this->claude)->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->withToken($this->claude)->postJson("/admin/gestionale/{$this->condominio->id}/prova-quaderno")->assertOk();
    $this->withToken($this->claude)->postJson('/prova-quaderno/rifiuta')->assertStatus(422);
    $this->withToken($this->claude)->postJson('/prova-quaderno/rifiuta')->assertStatus(422);
    $this->withToken($this->claude)->withHeaders(['X-Kondo-Prova' => '1'])->postJson('/prova-quaderno/scrivi')->assertOk();
    $this->flushHeaders();
    // Un'altra chiave nello stesso momento non entra nei numeri di questa voce.
    $this->withToken($this->maeve)->postJson('/prova-quaderno/scrivi')->assertOk();
    // Aggiornare la voce non è il lavoro: non si conta.
    $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['fatto' => 'Pagate due fatture.'])->assertOk();

    $registro = $this->withToken($this->claude)->getJson("/admin/quaderno/{$id}")->assertOk()->json('dati.voce.registro');

    expect($registro['scritture'])->toBe(3)
        ->and($registro['rifiutate'])->toBe(2)
        ->and($registro['prove'])->toBe(1)
        ->and(collect($registro['funzioni'])->pluck('rotta')->all())->toEqualCanonicalizing(['prova.quaderno.scrivi', 'prova.quaderno.condominio', 'prova.quaderno.rifiuta'])
        ->and(collect($registro['funzioni'])->firstWhere('rotta', 'prova.quaderno.scrivi'))->toMatchArray(['riuscite' => 2, 'rifiutate' => 0, 'prove' => 1])
        ->and($registro['rifiuti'])->toHaveCount(1)
        ->and($registro['rifiuti'][0])->toMatchArray(['rotta' => 'prova.quaderno.rifiuta', 'stato' => 422, 'motivo' => 'La cassa non ha abbastanza saldo per questo pagamento.', 'campi' => 'cassa_id', 'volte' => 2])
        ->and($registro['condomini'])->toBe([['id' => $this->condominio->id, 'nome' => 'Residenza Le Ginestre']]);

    // Chiusa la voce, il lavoro dopo è di nuovo senza voce: la pagina lo mostra per chiave e per giorno.
    $this->withToken($this->claude)->postJson("/admin/quaderno/{$id}/chiudi", ['da_fare' => 'Niente.'])->assertOk();
    $this->withToken($this->claude)->postJson('/prova-quaderno/rifiuta')->assertStatus(422);

    $senza = $this->withToken($this->claude)->getJson('/admin/quaderno')->assertOk()->json('dati.senza_voce.gruppi');
    $diClaude = collect($senza)->firstWhere('chiave.nome', 'Claude');
    expect($diClaude['scritture'])->toBe(1)
        ->and($diClaude['rifiutate'])->toBe(1)
        ->and($diClaude['chiave']['utente'])->toBe('Studio Prova')
        ->and($diClaude['giorno'])->toBe(now()->timezone('Europe/Rome')->toDateString())
        ->and($diClaude['rifiuti'][0]['motivo'])->toBe('La cassa non ha abbastanza saldo per questo pagamento.')
        ->and(collect($senza)->firstWhere('chiave.nome', 'Maeve')['scritture'])->toBe(1);

    // Nel registro le righe portano la voce; mai i dati mandati.
    expect(AzioneAgente::where('quaderno_voce_id', $id)->count())->toBeGreaterThanOrEqual(7);
});

it('un\'anteprima (una POST che non scrive) non è una scrittura; il suo rifiuto sì, è un rifiuto', function () {
    $registro = app(\App\Services\Quaderno\RegistroQuaderno::class);
    $riga = fn (string $rotta, int $stato, string $metodo = 'POST') => new AzioneAgente(['metodo' => $metodo, 'rotta' => $rotta, 'percorso' => '/admin/gestionale/9/x', 'stato' => $stato, 'prova' => false, 'motivo' => $stato >= 400 ? 'No.' : null]);

    $r = $registro->riassunto(collect([
        $riga('admin.gestionale.storico.anteprima', 200), $riga('admin.gestionale.lettere.pdf-anteprima', 200), $riga('admin.gestionale.movimenti-rate.ordine', 200),
        $riga('admin.gestionale.fatture.importa-xml', 200), $riga('admin.gestionale.assemblee.modelli.prova', 200),
        $riga('admin.gestionale.storico.anteprima', 422), $riga('admin.gestionale.storico.lotti.store', 201),
    ]));

    expect($r['scritture'])->toBe(1)->and($r['rifiutate'])->toBe(1)
        ->and(collect($r['funzioni'])->firstWhere('rotta', 'admin.gestionale.storico.lotti.store')['nome'])->toBe('storico · lotti · crea')
        ->and($r['condomini'])->toBe([['id' => 9, 'nome' => null]]);
});

it('aggiornare: i testi mandati si sostituiscono, i riferimenti si aggiungono, quello che non si manda resta', function () {
    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', [
        'titolo' => 'Assemblea Residenza Le Ginestre', 'fatto' => 'Creata l\'assemblea.', 'da_sapere' => 'Il quorum va controllato.',
        'riferimenti' => [['tipo' => 'assemblea', 'id' => '9']],
    ])->json('dati.voce.id');

    $risposta = $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", [
        'fatto' => 'Creata l\'assemblea e generata la convocazione.',
        'condominio_id' => $this->condominio->id,
        'riferimenti' => [['tipo' => 'modello', 'id' => 3, 'nota' => 'convocazione di serie'], ['tipo' => 'assemblea', 'id' => '9', 'nota' => 'seconda convocazione']],
    ]);

    $risposta->assertOk()->assertJsonPath('dati.voce.fatto', 'Creata l\'assemblea e generata la convocazione.')
        ->assertJsonPath('dati.voce.da_sapere', 'Il quorum va controllato.')
        ->assertJsonPath('dati.voce.condominio.nome', 'Residenza Le Ginestre')
        ->assertJsonPath('dati.voce.stato', 'in_corso');
    expect($risposta->json('dati.voce.riferimenti'))->toBe([
        ['tipo' => 'assemblea', 'id' => '9', 'nota' => 'seconda convocazione'],
        ['tipo' => 'modello', 'id' => '3', 'nota' => 'convocazione di serie'],
    ]);

    // Togliere il condominio: la voce diventa di tutto lo studio.
    $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['condominio_id' => null])->assertOk()->assertJsonPath('dati.voce.condominio', null);

    // Un titolo vuoto non passa.
    $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['titolo' => ''])->assertStatus(422)->assertJsonPath('errori.titolo.0', fn ($m) => is_string($m));
});

it('⚠️ rimettere «in corso» la voce di un\'altra chiave è rifiutato con una frase che dice come continuare quel lavoro', function () {
    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Importazione Danea'])->json('dati.voce.id');
    $this->withToken($this->claude)->postJson("/admin/quaderno/{$id}/chiudi", ['stato' => 'in_attesa', 'da_fare' => 'Manca il file dei saldi.'])->assertOk();

    $rifiuto = $this->withToken($this->maeve)->patchJson("/admin/quaderno/{$id}", ['stato' => 'in_corso']);

    $rifiuto->assertStatus(422);
    expect($rifiuto->json('errori.stato.0'))->toContain('Questa voce è di «Claude (con la chiave di Studio Prova)»')
        ->toContain('aprine una tua')->toContain("id {$id}")
        ->and(QuadernoVoce::find($id)->stato)->toBe('in_attesa');

    // La stessa chiave la riprende: torna in corso, e quella che aveva in corso passa in attesa.
    $altra = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Altro'])->json('dati.voce.id');
    $ripresa = $this->withToken($this->claude)->patchJson("/admin/quaderno/{$id}", ['stato' => 'in_corso']);
    $ripresa->assertOk()->assertJsonPath('dati.voce.stato', 'in_corso')->assertJsonPath('dati.voce.fine', null);
    expect($ripresa->json('dati.avvisi.0'))->toContain("La voce n. {$altra} «Altro»")
        ->and(QuadernoVoce::find($altra)->stato)->toBe('in_attesa');
});

it('due conversazioni con la stessa chiave: chi aggiorna la voce messa in attesa dall\'altra lo viene a sapere', function () {
    $mia = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Fatture di ottobre'])->json('dati.voce.id');
    $altra = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Solleciti di novembre'])->json('dati.voce.id');

    $risposta = $this->withToken($this->claude)->patchJson("/admin/quaderno/{$mia}", ['fatto' => 'Registrate 4 fatture.']);

    $risposta->assertOk()->assertJsonPath('dati.voce.stato', 'in_attesa')->assertJsonPath('dati.voce.messa_in_attesa_da.id', $altra);
    expect($risposta->json('dati.avvisi.0'))->toContain("è stata aperta la n. {$altra} «Solleciti di novembre» (In corso)")
        ->toContain('forse da un\'altra conversazione');
});

it('chiudere: finita (di serie) o in attesa, con l\'avviso se non c\'è scritto che cosa resta', function () {
    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Rendiconto 2025'])->json('dati.voce.id');

    $finita = $this->withToken($this->claude)->postJson("/admin/quaderno/{$id}/chiudi", ['fatto' => 'Controlli tutti verdi.']);
    $finita->assertOk()->assertJsonPath('dati.voce.stato', 'finito');
    expect($finita->json('dati.messaggio'))->toContain('è stata chiusa come finita')
        ->and($finita->json('dati.avvisi.0'))->toContain('Non c\'è scritto che cosa resta da fare')
        ->and(QuadernoVoce::find($id)->fine_at)->not->toBeNull();

    // Una voce chiusa con «che cosa resta» non ha l'avviso; ferma in attesa di qualcuno si chiude con stato in_attesa.
    $id2 = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Verbale assemblea'])->json('dati.voce.id');
    $ferma = $this->withToken($this->claude)->postJson("/admin/quaderno/{$id2}/chiudi", ['stato' => 'in_attesa', 'da_fare' => 'Aspetta che lo studio approvi il verbale.']);
    $ferma->assertOk()->assertJsonPath('dati.voce.stato', 'in_attesa')->assertJsonPath('dati.avvisi', []);
    expect($ferma->json('dati.messaggio'))->toContain('messa in attesa');

    // «In corso» non è un modo di chiudere.
    $this->withToken($this->claude)->postJson("/admin/quaderno/{$id2}/chiudi", ['stato' => 'in_corso'])->assertStatus(422);
});

it('⚠️ in prova (X-Kondo-Prova) aprire, aggiornare e chiudere dicono che cosa farebbero, e non resta niente', function () {
    $prova = $this->withToken($this->claude)->withHeaders(['X-Kondo-Prova' => '1'])->postJson('/admin/quaderno', ['titolo' => 'Prova']);

    $prova->assertOk()->assertJson(['ok' => true, 'prova' => true, 'dati' => ['salvato' => false, 'prova' => true, 'voce' => ['id' => null]]]);
    expect($prova->json('dati.messaggio'))->toBe('Prova: verrebbe aperta la voce «Prova» (in corso). Era una prova: non è stato scritto niente.')
        ->and(QuadernoVoce::count())->toBe(0);
    $this->flushHeaders();

    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Vera'])->json('dati.voce.id');
    $this->withToken($this->claude)->withHeaders(['X-Kondo-Prova' => '1'])->postJson("/admin/quaderno/{$id}/chiudi")->assertOk()->assertJsonPath('dati.salvato', false);
    expect(QuadernoVoce::find($id)->stato)->toBe('in_corso');
});

it('⚠️ una chiave di sola lettura legge il quaderno e non scrive', function () {
    $lettore = quaChiave($this->utente, 'Lettore', true);
    $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Lavoro di Claude'])->assertCreated();

    $this->withToken($lettore)->getJson('/admin/quaderno')->assertOk()->assertJsonPath('dati.voci.data.0.titolo', 'Lavoro di Claude');
    $this->withToken($lettore)->getJson('/admin/quaderno/'.QuadernoVoce::value('id'))->assertOk();
    $this->withToken($lettore)->postJson('/admin/quaderno', ['titolo' => 'No'])->assertForbidden()->assertJsonPath('messaggio', 'Questa chiave è di sola lettura: può consultare, non modificare.');
    $this->withToken($lettore)->postJson('/admin/quaderno/'.QuadernoVoce::value('id').'/chiudi')->assertForbidden();

    expect(QuadernoVoce::count())->toBe(1);
});

it('leggere: a un agente le voci aperte e la sua in corso; i filtri per condominio, stato, chi e testo', function () {
    $altro = Condominio::factory()->create(['nome' => 'Le Magnolie']);
    $a = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Fatture Residenza Le Ginestre', 'condominio_id' => $this->condominio->id])->json('dati.voce.id');
    $this->withToken($this->claude)->postJson("/admin/quaderno/{$a}/chiudi", ['da_fare' => 'Niente.'])->assertOk();
    $b = $this->withToken($this->maeve)->postJson('/admin/quaderno', ['titolo' => 'Solleciti Magnolie', 'condominio_id' => $altro->id, 'da_sapere' => 'Il signor Neri ha un accordo di rientro.'])->json('dati.voce.id');
    $c = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Ricevute di tutto lo studio'])->json('dati.voce.id');

    $tutto = $this->withToken($this->claude)->getJson('/admin/quaderno')->assertOk();
    expect(collect($tutto->json('dati.voci.data'))->pluck('id')->all())->toBe([$c, $b, $a])
        ->and(collect($tutto->json('dati.aperte'))->pluck('id')->all())->toBe([$c, $b])
        ->and($tutto->json('dati.tu.chiave.nome'))->toBe('Claude')
        ->and($tutto->json('dati.tu.in_corso.id'))->toBe($c)
        ->and($tutto->json('dati.conteggi'))->toBe(['in_corso' => 2, 'in_attesa' => 0, 'finito' => 1]);

    $ids = fn (string $filtri) => collect($this->withToken($this->claude)->getJson('/admin/quaderno?'.$filtri)->assertOk()->json('dati.voci.data'))->pluck('id')->all();
    expect($ids('condominio='.$this->condominio->id))->toBe([$a])
        ->and($ids('condominio=studio'))->toBe([$c])
        ->and($ids('stato=finito'))->toBe([$a])
        ->and($ids('stato=aperte'))->toBe([$c, $b])
        ->and($ids('chi=chiave-'.ChiaveAgente::where('nome', 'Maeve')->value('id')))->toBe([$b])
        ->and($ids('chi=persone'))->toBe([])
        ->and($ids('search=accordo+di+rientro'))->toBe([$b]);

    // Un filtro scritto male si dice, non si ignora.
    $this->withToken($this->claude)->getJson('/admin/quaderno?stato=chiuso')->assertStatus(422);
});

it('il catalogo degli agenti elenca le cinque funzioni del quaderno, con i campi dei moduli', function () {
    $rotte = collect($this->withToken($this->claude)->getJson('/agenti/catalogo')->assertOk()->json('dati.rotte'))->keyBy('nome');

    foreach (['index', 'show', 'store', 'update', 'chiudi'] as $n) {
        expect($rotte->has('admin.quaderno.'.$n))->toBeTrue('admin.quaderno.'.$n)
            ->and($rotte['admin.quaderno.'.$n]['consentita'])->toBeTrue();
    }
    expect($rotte['admin.quaderno.store']['campi']['titolo'])->toContain('required')
        ->and(array_keys($rotte['admin.quaderno.store']['campi']))->toContain('condominio_id', 'fatto', 'da_fare', 'da_sapere', 'stato', 'precedente', 'riferimenti.*.tipo')
        ->and($rotte['admin.quaderno.update']['metodi'])->toBe(['PATCH'])
        ->and($rotte['admin.quaderno.chiudi']['campi']['stato'])->toContain('in:"finito","in_attesa"');

    $lettore = quaChiave($this->utente, 'Lettore', true);
    $perLettore = collect($this->withToken($lettore)->getJson('/agenti/catalogo')->json('dati.rotte'))->keyBy('nome');
    expect($perLettore['admin.quaderno.index']['consentita'])->toBeTrue()
        ->and($perLettore['admin.quaderno.store']['consentita'])->toBeFalse();
});

it('⚠️ un condominio eliminato: la voce resta, con il nome di allora', function () {
    $id = $this->withToken($this->claude)->postJson('/admin/quaderno', ['titolo' => 'Caricamento Residenza Le Ginestre', 'condominio_id' => $this->condominio->id])->json('dati.voce.id');

    DB::table('condomini')->where('id', $this->condominio->id)->delete();

    $voce = $this->withToken($this->claude)->getJson("/admin/quaderno/{$id}")->assertOk()->json('dati.voce');
    expect($voce['condominio'])->toBe(['id' => null, 'nome' => 'Residenza Le Ginestre', 'eliminato' => true]);
});
