<?php

/*
 * L'archivio dello storico usato da un agente AI con la sua chiave (Web Pro Italia, 23/11/2026): l'anteprima, la prova
 * senza salvare, la conferma, l'eliminazione, il registro delle azioni e il catalogo delle funzioni.
 */

use App\Models\AzioneAgente;
use App\Models\ChiaveAgente;
use App\Models\Storico\StoricoLotto;
use App\Models\Storico\StoricoRiga;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/StoricoHelpers.php';

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->mondo = stoCondominio();
    $this->condominio = $this->mondo['condominio'];
    $this->chiave = stoChiave($this->utente);
});

it('l\'anteprima di un agente arriva nella busta, non salva e resta nel registro delle azioni', function () {
    $risposta = $this->withToken($this->chiave)->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', stoVersamenti())]);

    $risposta->assertOk()->assertJson(['ok' => true, 'tipo' => 'dati', 'dati' => [
        'salvabile' => true, 'tipo' => 'versamento_rata', 'totali' => ['righe' => 5, 'totale' => 125050, 'totale_euro' => '1250.50'],
    ]]);
    expect($risposta->json('dati.mappa.colonne.importo'))->toBe('Importo')
        ->and(StoricoLotto::count())->toBe(0);

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->rotta)->toBe('admin.gestionale.storico.anteprima')
        ->and($riga->metodo)->toBe('POST')
        ->and($riga->stato)->toBe(200)
        ->and($riga->motivo)->toBeNull();
});

it('⚠️ la conferma in prova (X-Kondo-Prova) dice che cosa verrebbe salvato e non salva niente', function () {
    $risposta = $this->withToken($this->chiave)->withHeaders(['X-Kondo-Prova' => '1'])
        ->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti()), 'dichiarati' => ['righe' => 5, 'totale' => 1250.50]]);

    $risposta->assertOk()->assertJson(['ok' => true, 'prova' => true, 'dati' => ['salvato' => false, 'prova' => true, 'lotto' => ['id' => null, 'righe' => 5, 'totale' => 125050]]]);
    expect($risposta->json('dati.messaggio'))->toBe('Prova: il lotto verrebbe caricato (Versamenti rate Ordinario 2024, 5 righe, totale 1.250,50 €). Era una prova: non è stato salvato niente.')
        ->and(StoricoLotto::count())->toBe(0, 'In prova il lotto non deve restare.')
        ->and(StoricoRiga::count())->toBe(0)
        ->and(AzioneAgente::latest('id')->first()->prova)->toBeTrue();
});

it('la conferma vera di un agente salva il lotto con la sua chiave, e la scrittura resta nel registro', function () {
    $risposta = $this->withToken($this->chiave)->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())]);

    $risposta->assertStatus(201)->assertJson(['ok' => true, 'prova' => false, 'dati' => ['salvato' => true, 'lotto' => ['agente' => 'Assistente di prova', 'caricato_da' => 'Studio Prova']]]);

    $lotto = StoricoLotto::sole();
    expect($lotto->chiave_agente_id)->toBe(ChiaveAgente::value('id'))
        ->and($lotto->created_by)->toBe($this->utente->id)
        ->and(StoricoRiga::count())->toBe(5);

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->rotta)->toBe('admin.gestionale.storico.lotti.store')->and($riga->stato)->toBe(201)->and($riga->prova)->toBeFalse();
});

it('⚠️ un rifiuto arriva all\'agente con il motivo e le righe, e nel registro resta la frase senza i dati del file', function () {
    $righe = stoVersamenti();
    $righe[1][6] = 'quattrocentoventi';

    $risposta = $this->withToken($this->chiave)->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', $righe), 'dichiarati' => ['totale' => 99]]);

    $risposta->assertStatus(422)->assertJson(['ok' => false, 'tipo' => 'esito']);
    expect($risposta->json('avvisi.0.testo'))->toContain('1 riga non si legge')->toContain('il totale dichiarato non è la somma')
        ->and($risposta->json('errori.righe.1'))->toBe('Riga 8: l\'importo non si legge («quattrocentoventi»).')
        ->and(StoricoLotto::count())->toBe(0);

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->stato)->toBe(422)
        ->and($riga->motivo)->toContain('1 riga non si legge')
        ->and($riga->motivo)->not->toContain('quattrocentoventi')
        ->and($riga->campi)->toContain('righe')->toContain('dichiarati.totale');
});

it('un agente manda poche righe già tradotte, in JSON', function () {
    $risposta = $this->withToken($this->chiave)->postJson(stoUrl($this->condominio, 'lotti'), [
        'tipo' => 'movimento_gestione', 'esercizio' => '2019', 'sorgente' => 'Rendiconto in PDF',
        'righe' => [['data_competenza' => '2019-05-02', 'descrizione' => 'Assicurazione', 'importo' => -1200, 'controparte' => 'Idraulica Aurora S.R.L.']],
        'dichiarati' => ['righe' => 1, 'totale' => -1200],
    ]);

    $risposta->assertStatus(201);
    expect(StoricoRiga::sole()->only(['importo', 'verso', 'fornitore_id']))->toBe(['importo' => -120000, 'verso' => 'uscita', 'fornitore_id' => $this->mondo['fornitori']['Idraulica Aurora s.r.l.']->id]);
});

it('un agente legge lo storico e lo scarica in Excel', function () {
    $this->withToken($this->chiave)->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertStatus(201);

    $pagina = $this->withToken($this->chiave)->get(stoUrl($this->condominio).'?persona=ROSSI+MARIO');
    $pagina->assertOk()->assertJson(['ok' => true, 'tipo' => 'pagina', 'pagina' => 'gestionale/storico/StoricoIndex']);
    expect($pagina->json('dati.righe.data'))->toHaveCount(2)
        ->and($pagina->json('dati.totali.totale'))->toBe(25000)
        ->and($pagina->json('dati.lotti.0.righe'))->toBe(5)
        ->and($pagina->json('dati.righe.data.0.originali.Riconciliato'))->not->toBeNull();

    $this->withToken($this->chiave)->get(stoUrl($this->condominio, 'scarica'))->assertOk()->assertHeader('X-Kondo-Agente', '1');
});

it('un agente può eliminare un lotto dello storico (toglie solo le sue righe), e resta nel registro', function () {
    $this->withToken($this->chiave)->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertStatus(201);
    $lotto = StoricoLotto::sole();

    // In prova non sparisce.
    $this->withToken($this->chiave)->withHeaders(['X-Kondo-Prova' => '1'])->deleteJson(stoUrl($this->condominio, 'lotti/'.$lotto->id))
        ->assertOk()->assertJson(['prova' => true, 'dati' => ['eliminato' => false, 'prova' => true]])
        ->assertJsonPath('dati.messaggio', 'Prova: verrebbe eliminato dallo storico Versamenti rate Ordinario 2024 (lotto n. '.$lotto->id.'), con le sue 5 righe. Era una prova: non è stato eliminato niente.');
    expect(StoricoLotto::count())->toBe(1)->and(StoricoRiga::count())->toBe(5);

    // `withHeaders` resta sul test: prima della richiesta vera l'intestazione della prova si toglie.
    $this->flushHeaders()->withToken($this->chiave)->deleteJson(stoUrl($this->condominio, 'lotti/'.$lotto->id))->assertOk()->assertJson(['ok' => true, 'prova' => false, 'dati' => ['eliminato' => true]]);
    expect(StoricoLotto::count())->toBe(0)->and(StoricoRiga::count())->toBe(0);

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->rotta)->toBe('admin.gestionale.storico.lotti.destroy')->and($riga->metodo)->toBe('DELETE')->and($riga->stato)->toBe(200);
});

it('una chiave di sola consultazione legge lo storico ma non carica e non elimina', function () {
    $this->withToken($this->chiave)->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertStatus(201);
    $lettura = stoChiave($this->utente, solaLettura: true);
    $lotto = StoricoLotto::sole();

    $this->withToken($lettura)->get(stoUrl($this->condominio))->assertOk();
    $this->withToken($lettura)->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('gestione', stoGestione())])->assertStatus(403);
    $this->withToken($lettura)->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione())])->assertStatus(403);
    $this->withToken($lettura)->deleteJson(stoUrl($this->condominio, 'lotti/'.$lotto->id))->assertStatus(403);

    expect(StoricoLotto::count())->toBe(1);
});

it('il catalogo degli agenti elenca le funzioni dello storico, con i campi della mappa e l\'Excel segnato come file', function () {
    Cache::flush();

    $rotte = collect($this->withToken($this->chiave)->get('/agenti/catalogo')->assertOk()->json('dati.rotte'))->keyBy('nome');

    expect($rotte->keys()->filter(fn ($n) => str_starts_with($n, 'admin.gestionale.storico.'))->values()->all())->toBe([
        'admin.gestionale.storico.anteprima', 'admin.gestionale.storico.index', 'admin.gestionale.storico.lotti.destroy',
        'admin.gestionale.storico.lotti.store', 'admin.gestionale.storico.scarica',
    ])
        ->and($rotte['admin.gestionale.storico.scarica']['file'])->toBeTrue()
        ->and($rotte['admin.gestionale.storico.index']['scrive'])->toBeFalse()
        ->and($rotte['admin.gestionale.storico.lotti.store']['modulo'])->toBe('CaricaStoricoRequest')
        ->and($rotte['admin.gestionale.storico.lotti.store']['consentita'])->toBeTrue();

    $campi = $rotte['admin.gestionale.storico.lotti.store']['campi'];
    expect($campi)->toHaveKeys(['file', 'righe', 'tipo', 'esercizio', 'esercizio_dal', 'esercizio_al', 'esercizio_id', 'sorgente', 'mappa.foglio', 'mappa.riga_intestazione',
        'mappa.colonne.importo', 'mappa.colonne.data_competenza', 'mappa.colonne.risorsa_destinazione', 'mappa.salta.righe', 'mappa.salta.se_contiene', 'dichiarati.righe',
        'dichiarati.totale', 'sostituisci_lotto'])
        ->and($campi['tipo'])->toContain('in:"movimento_gestione","movimento_personale","versamento_rata","giroconto","operazione_fondo"');
});
