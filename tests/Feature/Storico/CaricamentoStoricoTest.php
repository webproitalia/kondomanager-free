<?php

/*
 * La porta dell'archivio dello storico (Web Pro Italia, 23/11/2026): l'anteprima che non salva, la conferma che
 * salva tutto o niente, i rifiuti dei controlli certi (riga che non si legge, totali dichiarati diversi, doppione),
 * le righe mandate senza file, l'eliminazione di un lotto.
 */

use App\Models\Storico\StoricoLotto;
use App\Models\Storico\StoricoRiga;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/StoricoHelpers.php';

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->actingAs($this->utente);
    $this->mondo = stoCondominio();
    $this->condominio = $this->mondo['condominio'];
});

it('l\'anteprima di un file di Danea propone tipo, esercizio e mappa, fa i conti e non salva niente', function () {
    $risposta = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', stoVersamenti())]);

    $risposta->assertOk()->assertJson([
        'salvabile' => true,
        'nessuna_riga' => false,
        'motivi' => [],
        'tipo' => 'versamento_rata',
        'tipo_nome' => 'Versamenti rate',
        'sorgente' => 'Danea Domustudio',
        'mappa_proposta' => true,
        'esercizio' => ['etichetta' => 'Ordinario 2024', 'dal' => '2024-01-01', 'al' => '2024-12-31', 'esercizio_id' => $this->mondo['esercizio']->id],
        'conteggi' => ['lette' => 5, 'saltate' => 0, 'illeggibili' => 0, 'senza_data_competenza' => 0, 'fuori_esercizio' => 0],
        'totali' => ['righe' => 5, 'totale' => 125050, 'totale_euro' => '1250.50', 'entrate' => 130050, 'uscite' => -5000],
        'colonne_non_mappate' => ['Riconciliato'],
        'condominio_del_file' => ['nome' => 'Le Magnolie', 'corrisponde' => true],
        // Tre persone e le quattro unità si riconoscono dal nome; «NERI SARA / NERI PAOLO» sono due persone, e non si collega.
        'collegamenti' => ['persone' => 4, 'unita' => 5, 'fornitori' => 0],
        'doppione' => null,
    ]);

    expect($risposta->json('prime.0'))->toMatchArray(['riga_file' => 7, 'numero' => 'R1', 'data_competenza' => '2024-01-15', 'importo' => 30000, 'importo_euro' => '300.00', 'verso' => 'entrata'])
        ->and($risposta->json('prime.4.verso'))->toBe('uscita')
        ->and($risposta->json('file.colonne.3'))->toMatchArray(['lettera' => 'D', 'nome' => 'Unità', 'campo' => 'unita', 'esempio' => 'Interno 1'])
        ->and($risposta->json('file.prime_righe.0'))->toBe(['riga' => 1, 'celle' => ['Movimenti']])
        ->and(StoricoLotto::count())->toBe(0)
        ->and(StoricoRiga::count())->toBe(0);
});

it('la conferma salva il lotto con tutte le righe, i totali, il verso, gli originali e i collegamenti certi', function () {
    $risposta = $this->post(stoUrl($this->condominio, 'lotti'), [
        'file' => stoFileDanea('versamenti', stoVersamenti(), ['nome' => 'Movimenti_1.xls']),
        'dichiarati' => ['righe' => 5, 'totale' => '1.250,50'],
    ]);

    $risposta->assertCreated()->assertJson(['salvato' => true, 'lotto' => ['tipo' => 'versamento_rata', 'esercizio' => 'Ordinario 2024', 'righe' => 5, 'totale' => 125050, 'caricato_da' => 'Studio Prova', 'agente' => null]]);
    expect($risposta->json('messaggio'))->toContain('Lotto caricato nello storico')->toContain('5 righe')->toContain('1.250,50 €')->toContain('non entra nei conti');

    $lotto = StoricoLotto::sole();
    expect($lotto->condominio_id)->toBe($this->condominio->id)
        ->and($lotto->nome_file)->toBe('Movimenti_1.xls')
        ->and($lotto->sorgente)->toBe('Danea Domustudio')
        ->and($lotto->esercizio_chiave)->toBe('ordinario 2024')
        ->and($lotto->esercizio_dal->format('Y-m-d'))->toBe('2024-01-01')
        ->and($lotto->esercizio_id)->toBe($this->mondo['esercizio']->id)
        ->and($lotto->numero_righe)->toBe(5)
        ->and($lotto->totale)->toBe(125050)
        ->and($lotto->totale_entrate)->toBe(130050)
        ->and($lotto->totale_uscite)->toBe(-5000)
        ->and($lotto->dichiarati)->toBe(['righe' => 5, 'totale' => 125050])
        ->and($lotto->mappa['riga_intestazione'])->toBe(6)
        ->and($lotto->mappa['colonne']['importo'])->toBe('Importo')
        ->and($lotto->created_by)->toBe($this->utente->id)
        ->and($lotto->chiave_agente_id)->toBeNull();

    $righe = StoricoRiga::orderBy('riga_file')->get();
    expect($righe)->toHaveCount(5)
        ->and($righe[0]->only(['tipo', 'numero', 'importo', 'verso', 'unita', 'anagrafica', 'risorsa', 'riferimento_pagamento']))->toBe([
            'tipo' => 'versamento_rata', 'numero' => 'R1', 'importo' => 30000, 'verso' => 'entrata', 'unita' => 'Interno 1', 'anagrafica' => 'ROSSI MARIO',
            'risorsa' => 'Banca Demo c/c', 'riferimento_pagamento' => 'Bonifico',
        ])
        ->and($righe[0]->data_competenza->format('Y-m-d'))->toBe('2024-01-15')
        ->and($righe[0]->originali)->toMatchArray(['Protoc.' => 'R1', 'Dt.pagam.' => '14/01/2024', 'Riconciliato' => 'Sì'])
        // «ROSSI MARIO» è Mario Rossi, «Verdi Luca» è Luca Verdi; due nomi insieme non sono nessuno.
        ->and($righe[0]->anagrafica_id)->toBe($this->mondo['persone']['Mario Rossi']->id)
        ->and($righe[2]->anagrafica_id)->toBe($this->mondo['persone']['Luca Verdi']->id)
        ->and($righe[3]->anagrafica_id)->toBeNull()
        ->and($righe[3]->immobile_id)->toBe($this->mondo['unita']['Attico']->id)
        ->and($righe[4]->verso)->toBe('uscita');
});

it('dei movimenti di gestione conta a parte le righe senza data di competenza, collega i fornitori e segna le spese come uscite', function () {
    $anteprima = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('gestione', stoGestione())])->assertOk();

    expect($anteprima->json('conteggi.lette'))->toBe(4)
        ->and($anteprima->json('conteggi.senza_data_competenza'))->toBe(1)
        ->and(implode(' ', $anteprima->json('avvisi')))->toContain('1 riga senza data di competenza')
        ->and($anteprima->json('salvabile'))->toBeTrue();

    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione())])->assertCreated();

    $righe = StoricoRiga::orderBy('riga_file')->get();
    expect($righe->pluck('verso')->unique()->all())->toBe(['uscita'])
        ->and($righe[1]->data_competenza)->toBeNull()
        ->and($righe[0]->fornitore_id)->toBe($this->mondo['fornitori']['Idraulica Aurora s.r.l.']->id)
        // «Pulizie Alba s.n.c. (pulizie)»: Danea aggiunge una parentesi in fondo, e il fornitore si riconosce lo stesso.
        ->and($righe[2]->fornitore_id)->toBe($this->mondo['fornitori']['Pulizie Alba s.n.c.']->id)
        ->and($righe[1]->fornitore_id)->toBeNull();
});

it('un giroconto non è né un\'entrata né un\'uscita', function () {
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('giroconti', [['I1', '2024-04-10', 'Accantonamento', 1500.00, 'Banca Demo c/c', 'Fondo lavori', null, null, 'No']])])->assertCreated();

    expect(StoricoRiga::sole()->only(['tipo', 'verso', 'risorsa', 'risorsa_destinazione', 'importo']))
        ->toBe(['tipo' => 'giroconto', 'verso' => null, 'risorsa' => 'Banca Demo c/c', 'risorsa_destinazione' => 'Fondo lavori', 'importo' => 150000])
        // Anche nei totali del lotto: la somma c'è, ma non conta né fra le entrate né fra le uscite.
        ->and(StoricoLotto::sole()->only(['totale', 'totale_entrate', 'totale_uscite']))->toBe(['totale' => 150000, 'totale_entrate' => 0, 'totale_uscite' => 0]);
});

it('⚠️ con una riga che non si legge non si salva niente: tutto o niente', function () {
    $righe = stoVersamenti();
    $righe[2][6] = 'trecentottanta';

    $anteprima = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', $righe)])->assertOk();
    expect($anteprima->json('salvabile'))->toBeFalse()
        ->and($anteprima->json('motivi.righe'))->toContain('1 riga non si legge (riga 9)')
        ->and($anteprima->json('illeggibili'))->toBe([['riga' => 9, 'campo' => 'importo', 'valore' => 'trecentottanta', 'motivo' => 'l\'importo non si legge']])
        ->and($anteprima->json('conteggi.lette'))->toBe(4);

    $conferma = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', $righe)]);

    $conferma->assertStatus(422);
    expect($conferma->json('message'))->toContain('non è stato caricato')->toContain('1 riga non si legge')->toContain('Niente è stato salvato')
        // La frase breve è quella che finisce nel registro delle azioni: non ripete i dati del file.
        ->not->toContain('trecentottanta')
        ->and($conferma->json('errors.righe.1'))->toBe('Riga 9: l\'importo non si legge («trecentottanta»).')
        ->and(StoricoLotto::count())->toBe(0)
        ->and(StoricoRiga::count())->toBe(0);
});

it('⚠️ i totali dichiarati devono tornare al centesimo e alla riga, altrimenti niente', function () {
    $file = fn () => stoFileDanea('versamenti', stoVersamenti());

    $somma = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => $file(), 'dichiarati' => ['righe' => 5, 'totale' => 1250.49]]);
    $somma->assertStatus(422);
    expect($somma->json('message'))->toContain('il totale dichiarato non è la somma delle righe lette')
        ->and($somma->json('errors')['dichiarati.totale'][0])->toContain('1.250,49 €')->toContain('1.250,50 €')->toContain('differenza 0,01 €');

    $numero = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => $file(), 'dichiarati' => ['righe' => 6]]);
    $numero->assertStatus(422);
    expect($numero->json('errors')['dichiarati.righe'][0])->toContain('dichiarate sono 6')->toContain('lette 5')
        ->and(StoricoLotto::count())->toBe(0);

    // In anteprima il confronto si vede, senza essere un errore.
    $anteprima = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => $file(), 'dichiarati' => ['righe' => 5, 'totale' => '1250.50']])->assertOk();
    expect($anteprima->json('dichiarati'))->toBe(['righe' => 5, 'righe_ok' => true, 'totale' => 125050, 'totale_euro' => '1250.50', 'totale_ok' => true]);
});

it('⚠️ lo stesso tipo per lo stesso esercizio non si carica due volte: la frase dice quale lotto c\'è e come sostituirlo', function () {
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti(), ['nome' => 'primo.xls'])])->assertCreated();
    $primo = StoricoLotto::sole();

    // Stesso tipo, stesso esercizio (anche scritto con altre maiuscole e più spazi): rifiutato.
    $doppione = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', array_slice(stoVersamenti(), 0, 2), ['esercizio' => 'ORDINARIO  2024'])]);
    $doppione->assertStatus(422);
    expect($doppione->json('errors.doppione.0'))->toContain("C'è già il lotto n. {$primo->id} «Versamenti rate Ordinario 2024»")->toContain('5 righe')->toContain('dal file «primo.xls»')
        ->toContain("«sostituisci_lotto»: {$primo->id}")->toContain('eliminalo prima')
        ->and($doppione->json('message'))->toContain("c'è già il lotto n. {$primo->id}")
        ->and(StoricoRiga::count())->toBe(5);

    // Un altro tipo, o un altro esercizio, entrano.
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione())])->assertCreated();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', array_slice(stoVersamenti(), 0, 2), ['esercizio' => 'Ordinario 2023', 'periodo' => '01/01/2023 - 31/12/2023'])])->assertCreated();
    expect(StoricoLotto::count())->toBe(3);

    // Con «sostituisci_lotto» quello vecchio se ne va e questo prende il suo posto, in un colpo solo.
    $sostituito = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', array_slice(stoVersamenti(), 0, 3)), 'sostituisci_lotto' => $primo->id]);
    $sostituito->assertCreated();
    expect($sostituito->json('messaggio'))->toContain("Ha preso il posto del lotto n. {$primo->id}")
        ->and(StoricoLotto::find($primo->id))->toBeNull()
        ->and(StoricoRiga::where('lotto_id', $primo->id)->count())->toBe(0)
        ->and(StoricoLotto::count())->toBe(3)
        ->and(StoricoRiga::where('lotto_id', $sostituito->json('lotto.id'))->count())->toBe(3);
});

it('una sostituzione che non passa i controlli lascia il lotto vecchio dov\'è', function () {
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertCreated();
    $primo = StoricoLotto::sole();

    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti()), 'sostituisci_lotto' => $primo->id, 'dichiarati' => ['totale' => 1]])->assertStatus(422);
    $altroTipo = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione()), 'sostituisci_lotto' => $primo->id]);

    $altroTipo->assertStatus(422);
    expect($altroTipo->json('errors.sostituisci_lotto.0'))->toContain('è di un altro tipo')
        ->and(StoricoLotto::sole()->id)->toBe($primo->id)
        ->and(StoricoRiga::count())->toBe(5);
});

it('un file con la sola intestazione non è un errore: si dice «nessuna riga» e non si crea il lotto', function () {
    $anteprima = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('fondi', [])])->assertOk();
    expect($anteprima->json('nessuna_riga'))->toBeTrue()
        ->and($anteprima->json('salvabile'))->toBeFalse()
        ->and($anteprima->json('motivi'))->toBe([])
        ->and($anteprima->json('tipo'))->toBe('operazione_fondo')
        ->and(implode(' ', $anteprima->json('avvisi')))->toContain('non ha righe di dati');

    $conferma = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('fondi', [])]);
    $conferma->assertOk()->assertJson(['salvato' => false, 'lotto' => null]);
    expect($conferma->json('messaggio'))->toContain('Nessuna riga da caricare')
        ->and(StoricoLotto::count())->toBe(0);
});

it('quando il condominio scritto nel file non è quello in cui si carica lo dice, senza fermare', function () {
    $anteprima = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', stoVersamenti(), ['condominio' => 'Via Altrove 7', 'cf' => '92000000002'])])->assertOk();

    expect($anteprima->json('condominio_del_file'))->toBe(['nome' => 'Via Altrove 7', 'codice_fiscale' => '92000000002', 'corrisponde' => false])
        ->and(implode(' ', $anteprima->json('avvisi')))->toContain('Nella testata del file c\'è il condominio «Via Altrove 7»')->toContain('«Le Magnolie»')
        ->and($anteprima->json('salvabile'))->toBeTrue();
});

it('senza un tipo e un esercizio la conferma li chiede; detti da chi carica, vincono su quelli del file', function () {
    $csv = fn () => stoFileCsv([['Data', 'Causale', 'Importo'], ['10/01/2022', 'Luce', '-100,00'], ['12/01/2022', 'Rata', '250,00']]);

    $muta = $this->post(stoUrl($this->condominio, 'lotti'), ['file' => $csv()]);
    $muta->assertStatus(422);
    expect($muta->json('errors.tipo.0'))->toContain('Di che tipo sono queste righe?')->toContain('movimento_gestione')
        ->and($muta->json('errors.esercizio.0'))->toContain('Di quale esercizio');

    $detta = $this->post(stoUrl($this->condominio, 'lotti'), [
        'file' => $csv(), 'tipo' => 'movimento_gestione', 'esercizio' => '2022', 'esercizio_dal' => '2022-01-01', 'esercizio_al' => '2022-12-31', 'sorgente' => 'Gestionale Vecchio',
        'mappa' => ['riga_intestazione' => 1, 'colonne' => ['data_competenza' => 'A', 'descrizione' => 'Causale', 'importo' => 'Importo']],
    ]);
    $detta->assertCreated();

    $lotto = StoricoLotto::sole();
    expect($lotto->only(['tipo', 'esercizio_etichetta', 'sorgente', 'esercizio_id', 'numero_righe', 'totale']))
        ->toBe(['tipo' => 'movimento_gestione', 'esercizio_etichetta' => '2022', 'sorgente' => 'Gestionale Vecchio', 'esercizio_id' => null, 'numero_righe' => 2, 'totale' => 15000])
        ->and(StoricoRiga::orderBy('riga_file')->pluck('verso')->all())->toBe(['uscita', 'entrata']);
});

it('le date fuori dall\'esercizio si elencano e non fermano', function () {
    $righe = stoVersamenti();
    $righe[0][1] = '2023-12-28';

    $anteprima = $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', $righe)])->assertOk();

    expect($anteprima->json('fuori_esercizio'))->toBe([['riga' => 7, 'data' => '2023-12-28']])
        ->and($anteprima->json('conteggi.fuori_esercizio'))->toBe(1)
        ->and($anteprima->json('salvabile'))->toBeTrue();
});

it('poche righe già tradotte si caricano senza file, con gli stessi controlli', function () {
    $righe = [
        ['numero' => '1', 'data_competenza' => '2021-03-10', 'descrizione' => 'Rata 1', 'importo' => 150.25, 'anagrafica' => 'Mario Rossi', 'unita' => 'Int. 1', 'pagina_del_pdf' => 3],
        ['numero' => '2', 'data_competenza' => '15/03/2021', 'descrizione' => 'Rata 1', 'importo' => '1.200,00', 'anagrafica' => 'Anna Bianchi'],
    ];
    $comune = ['tipo' => 'versamento_rata', 'esercizio' => '2021', 'sorgente' => 'Rendiconto in PDF'];

    $this->postJson(stoUrl($this->condominio, 'anteprima'), $comune + ['righe' => $righe])->assertOk()
        ->assertJson(['salvabile' => true, 'totali' => ['righe' => 2, 'totale' => 135025], 'file' => null, 'mappa' => null]);
    expect(StoricoLotto::count())->toBe(0);

    $this->postJson(stoUrl($this->condominio, 'lotti'), $comune + ['righe' => $righe, 'dichiarati' => ['righe' => 2, 'totale' => 1350.25]])->assertCreated();

    $lotto = StoricoLotto::sole();
    $salvate = StoricoRiga::orderBy('riga_file')->get();
    expect($lotto->nome_file)->toBeNull()
        ->and($lotto->mappa)->toBeNull()
        ->and($salvate[0]->importo)->toBe(15025)
        ->and($salvate[0]->anagrafica_id)->toBe($this->mondo['persone']['Mario Rossi']->id)
        ->and($salvate[0]->immobile_id)->toBe($this->mondo['unita']['Interno 1']->id)
        // Quello che la riga porta in più dei campi comuni resta fra i suoi originali.
        ->and($salvate[0]->originali['pagina_del_pdf'])->toBe(3)
        ->and($salvate[1]->data_competenza->format('Y-m-d'))->toBe('2021-03-15');

    // Una riga che non si legge ferma tutto anche qui; e oltre 200 righe serve un file.
    $this->postJson(stoUrl($this->condominio, 'lotti'), ['tipo' => 'versamento_rata', 'esercizio' => '2020', 'righe' => [['data_competenza' => '2020-01-01', 'importo' => 'tanto']]])
        ->assertStatus(422)->assertJsonPath('errors.righe.1', 'Riga 1: l\'importo non si legge («tanto»).');
    $this->postJson(stoUrl($this->condominio, 'lotti'), ['tipo' => 'versamento_rata', 'esercizio' => '2020', 'righe' => array_fill(0, 201, ['importo' => 1])])
        ->assertStatus(422)->assertJsonValidationErrors(['righe']);
    expect(StoricoLotto::count())->toBe(1);
});

it('la richiesta rifiuta un file che non è un foglio di calcolo, una mappa con campi inventati e un esercizio di un altro condominio', function () {
    $altro = stoCondominio('Altro Condominio');

    $this->postJson(stoUrl($this->condominio, 'anteprima'), [])->assertStatus(422)->assertJsonValidationErrors(['file', 'righe']);
    $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => \Illuminate\Http\UploadedFile::fake()->create('estratto.pdf', 10)], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors(['file']);
    $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', stoVersamenti()), 'mappa' => ['colonne' => ['importo' => 'Importo', 'nota' => 'Riconciliato']]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors(['mappa.colonne']);
    $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', stoVersamenti()), 'esercizio_id' => $altro['esercizio']->id], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors(['esercizio_id']);
});

it('la mappa può arrivare come testo JSON accanto al file', function () {
    $this->post(stoUrl($this->condominio, 'lotti'), [
        'file' => stoFileDanea('versamenti', stoVersamenti()),
        'mappa' => json_encode(['foglio' => 1, 'riga_intestazione' => 6, 'colonne' => ['numero' => 'A', 'data_competenza' => 'Dt.compet.', 'importo' => 'G', 'anagrafica' => 'Anagrafica'], 'salta' => ['righe' => [11]]]),
        'dichiarati' => json_encode(['righe' => 4]),
    ])->assertCreated();

    $lotto = StoricoLotto::sole();
    expect($lotto->numero_righe)->toBe(4)
        ->and($lotto->saltate)->toBe([['riga' => 11, 'motivo' => 'indicata nella mappa (salta.righe)', 'testo' => 'R5 · 01/07/2024 · 01/07/2024 · Interno 1 · ROSSI MARIO · Rimborso quote · -50 · Rate · Cassa contanti · Contanti · No']])
        ->and($lotto->mappa['colonne'])->toBe(['numero' => 'A', 'data_competenza' => 'Dt.compet.', 'importo' => 'G', 'anagrafica' => 'Anagrafica'])
        ->and(StoricoRiga::first()->unita)->toBeNull();
});

it('eliminare un lotto toglie le sue righe e basta', function () {
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertCreated();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione())])->assertCreated();
    [$versamenti, $gestione] = StoricoLotto::orderBy('id')->get()->all();
    $prima = ['anagrafiche' => DB::table('anagrafiche')->count(), 'immobili' => DB::table('immobili')->count(), 'fornitori' => DB::table('fornitori')->count(), 'esercizi' => DB::table('esercizi')->count()];

    $risposta = $this->delete(stoUrl($this->condominio, 'lotti/'.$versamenti->id));

    $risposta->assertOk()->assertJson(['eliminato' => true]);
    expect($risposta->json('messaggio'))->toContain('Versamenti rate Ordinario 2024')->toContain('5 righe')->toContain('Nient\'altro è stato toccato')
        ->and(StoricoLotto::pluck('id')->all())->toBe([$gestione->id])
        ->and(StoricoRiga::where('lotto_id', $versamenti->id)->count())->toBe(0)
        ->and(StoricoRiga::where('lotto_id', $gestione->id)->count())->toBe(4)
        ->and(['anagrafiche' => DB::table('anagrafiche')->count(), 'immobili' => DB::table('immobili')->count(), 'fornitori' => DB::table('fornitori')->count(), 'esercizi' => DB::table('esercizi')->count()])->toBe($prima);

    // E il file si ricarica.
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertCreated();
    expect(StoricoRiga::where('tipo', 'versamento_rata')->count())->toBe(5);
});

it('se la persona, l\'unità o il fornitore collegati spariscono, la riga resta con il suo testo', function () {
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertCreated();
    $riga = StoricoRiga::orderBy('riga_file')->first();
    expect($riga->anagrafica_id)->not->toBeNull();

    DB::table('anagrafica_condominio')->where('anagrafica_id', $riga->anagrafica_id)->delete();
    DB::table('anagrafiche')->where('id', $riga->anagrafica_id)->delete();

    expect($riga->fresh()->anagrafica_id)->toBeNull()
        ->and($riga->fresh()->anagrafica)->toBe('ROSSI MARIO');
});

it('lo storico non scrive niente nei conti: nessuna scrittura contabile, nessun saldo, nessuna rata', function () {
    $contabili = ['scritture_contabili', 'righe_scritture', 'saldi', 'rate', 'rate_quote', 'fatture_passive', 'pagamenti_fornitori'];
    $conta = fn () => collect($contabili)->filter(fn ($t) => \Illuminate\Support\Facades\Schema::hasTable($t))->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    $prima = $conta();

    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertCreated();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione())])->assertCreated();

    expect($conta())->toBe($prima)->and($prima)->not->toBe([]);
});
