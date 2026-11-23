<?php

/*
 * Il lettore dell'archivio dello storico (Web Pro Italia, 23/11/2026): un file, una mappa delle colonne, le righe.
 * Le mappe già pronte di Danea si provano su file finti scritti con la disposizione degli Excel veri delle schede
 * Movimenti (vedi `StoricoHelpers.php`); la mappa a mano su un csv di un gestionale inventato.
 */

use App\Services\Import\HeaderDetector;
use App\Services\Import\SpreadsheetReader;
use App\Services\Storico\LettoreStorico;
use App\Services\Storico\MappaStorico;
use App\Services\Storico\ModelliStorico;
use App\Services\Storico\ValoriStorico;

require_once __DIR__.'/StoricoHelpers.php';

function stoLeggi(\Illuminate\Http\UploadedFile $file, array $mappa = []): \App\Services\Storico\LetturaStorico
{
    return (new LettoreStorico(new SpreadsheetReader, new HeaderDetector))->daCaricato($file, MappaStorico::da($mappa));
}

it('riconosce le cinque schede di Danea dalle sole colonne: il titolo è «Movimenti» per tutte', function (string $scheda, string $tipo, bool $verificato) {
    $lettura = stoLeggi(stoFileDanea($scheda, []));

    expect($lettura->problemi)->toBe([])
        ->and($lettura->modello['tipo'])->toBe($tipo)
        ->and($lettura->modello['sorgente'])->toBe('Danea Domustudio')
        ->and($lettura->modello['verificato'])->toBe($verificato)
        ->and($lettura->file['foglio'])->toBe('Movimenti')
        ->and($lettura->file['riga_intestazione'])->toBe(6)
        ->and($lettura->righe)->toBe([]);
})->with([
    'movimenti di gestione' => ['gestione', 'movimento_gestione', true],
    // La scheda dei movimenti personali non è ancora arrivata in un file vero: la mappa c'è, e lo dice.
    'movimenti personali' => ['personali', 'movimento_personale', false],
    'versamenti rate' => ['versamenti', 'versamento_rata', true],
    'giroconti' => ['giroconti', 'giroconto', true],
    'operazioni su fondi' => ['fondi', 'operazione_fondo', true],
]);

it('riconosce anche la stampa «Elenco rate versate», che ha l\'anagrafica e non l\'unità', function () {
    $lettura = stoLeggi(new \Illuminate\Http\UploadedFile(base_path('tests/Fixtures/import/danea/rate_versate.xls'), 'rate versate.xls', null, null, true));

    expect($lettura->modello['chiave'])->toBe('danea.stampa_rate_versate')
        ->and($lettura->modello['tipo'])->toBe('versamento_rata')
        ->and($lettura->mappa->colonne)->toMatchArray(['numero' => 'Prot.', 'data_competenza' => 'Data comp.', 'data_pagamento' => 'Data pag.', 'anagrafica' => 'Anagrafica', 'riferimento_pagamento' => 'Rif. pagamento'])
        ->and($lettura->righe)->toHaveCount(4)
        ->and(array_sum(array_column($lettura->righe, 'importo')))->toBe(18058)
        ->and($lettura->esercizioDelFile)->toBe(['etichetta' => '2026', 'dal' => '2026-01-01', 'al' => '2026-12-31']);
});

it('dei versamenti legge le date dalle celle data, gli importi, i testi, e tiene tutte le colonne com\'erano', function () {
    $lettura = stoLeggi(stoFileDanea('versamenti', stoVersamenti()));

    expect($lettura->mappaProposta)->toBeTrue()
        ->and($lettura->mappa->colonne)->toBe([
            'numero' => 'Protoc.', 'data_competenza' => 'Dt.compet.', 'data_pagamento' => 'Dt.pagam.', 'descrizione' => 'Descrizione', 'importo' => 'Importo',
            'conto' => 'Conto', 'unita' => 'Unità', 'anagrafica' => 'Anagrafica', 'risorsa' => 'Risorsa', 'documento' => 'Documento', 'riferimento_pagamento' => 'Rif.pag.',
        ])
        ->and($lettura->colonneNonMappate)->toBe(['Riconciliato'])
        ->and($lettura->righe)->toHaveCount(5)
        ->and($lettura->illeggibili)->toBe([])
        ->and($lettura->saltate)->toBe([]);

    $prima = $lettura->righe[0];
    expect($prima['riga_file'])->toBe(7)
        ->and($prima['numero'])->toBe('R1')
        ->and($prima['data_competenza'])->toBe('2024-01-15')
        ->and($prima['data_pagamento'])->toBe('2024-01-14')
        ->and($prima['importo'])->toBe(30000)
        ->and($prima['unita'])->toBe('Interno 1')
        ->and($prima['anagrafica'])->toBe('ROSSI MARIO')
        ->and($prima['risorsa'])->toBe('Banca Demo c/c')
        // Fra gli originali la data è scritta come la vede la persona, non come il numero seriale di Excel.
        ->and($prima['originali'])->toMatchArray(['Protoc.' => 'R1', 'Dt.compet.' => '15/01/2024', 'Importo' => 300, 'Riconciliato' => 'Sì'])
        ->and($lettura->righe[4]['importo'])->toBe(-5000);
});

it('legge dalla testata il condominio, l\'esercizio e il periodo', function () {
    $lettura = stoLeggi(stoFileDanea('gestione', stoGestione(), ['condominio' => 'Via dei Tigli 12', 'cf' => '91000000009', 'esercizio' => 'Ordinario 2023/2024', 'periodo' => '01/07/2023 - 30/06/2024']));

    expect($lettura->condominioDelFile)->toBe(['nome' => 'Via dei Tigli 12', 'codice_fiscale' => '91000000009'])
        ->and($lettura->esercizioDelFile)->toBe(['etichetta' => 'Ordinario 2023/2024', 'dal' => '2023-07-01', 'al' => '2024-06-30']);
});

it('⚠️ una riga senza date non è una riga che non si legge: nei movimenti di gestione ce ne sono (le ritenute)', function () {
    $lettura = stoLeggi(stoFileDanea('gestione', stoGestione()));

    expect($lettura->righe)->toHaveCount(4)
        ->and($lettura->illeggibili)->toBe([])
        ->and($lettura->saltate)->toBe([])
        ->and($lettura->righe[1]['data_competenza'])->toBeNull()
        ->and($lettura->righe[1]['data_pagamento'])->toBeNull()
        ->and($lettura->righe[1]['importo'])->toBe(-1297)
        // Il conto resta intero, con la tabella fra parentesi e il sottoconto.
        ->and($lettura->righe[0]['conto'])->toBe('Manutenzioni (tab. A1) / Riparazioni')
        ->and($lettura->colonneNonMappate)->toBe(['Dt.fattur.', 'Imprevisto', 'Ripartizione', 'Scadenza', 'Note interne', 'Riconciliato'])
        ->and($lettura->righe[2]['originali'])->toMatchArray(['Dt.fattur.' => '27/02/2024', 'Scadenza' => '31/03/2024', 'Imprevisto' => 'No']);
});

it('dei giroconti prende la risorsa di partenza e quella di arrivo, delle operazioni sui fondi il fondo come risorsa', function () {
    $giro = stoLeggi(stoFileDanea('giroconti', [['I1', '2024-04-10', 'Accantonamento', 1500.00, 'Banca Demo c/c', 'Fondo lavori', null, null, 'No']]));
    $fondi = stoLeggi(stoFileDanea('fondi', [['F1', '2024-05-10', 800.00, 'Fondo lavori', 'Accantonamenti', 'Quota annua', 'Tab. A']]));

    expect($giro->righe[0])->toMatchArray(['data_competenza' => '2024-04-10', 'risorsa' => 'Banca Demo c/c', 'risorsa_destinazione' => 'Fondo lavori', 'importo' => 150000])
        ->and($fondi->righe[0])->toMatchArray(['data_competenza' => '2024-05-10', 'risorsa' => 'Fondo lavori', 'conto' => 'Accantonamenti', 'importo' => 80000])
        ->and($fondi->colonneNonMappate)->toBe(['Ripartizione']);
});

it('con una mappa a mano legge un file di un altro gestionale: colonne per nome o per lettera, entrate e uscite separate', function () {
    $file = stoFileCsv([
        ['Estratto movimenti 2023'],
        ['Num', 'Giorno', 'Causale', 'Entrate €', 'Uscite €', 'Chi', 'Cassa'],
        ['12', '05/03/2023', 'Quota ordinaria', '1.250,00', '', 'Rossi Mario', 'Banca'],
        ['13', '7/3/2023', 'Pulizie', '', '310,40', 'Pulizie Alba', 'Banca'],
        ['14', '2023-03-09', 'Storno', '', '-20,00', 'Pulizie Alba', 'Cassa'],
    ]);

    $lettura = stoLeggi($file, [
        'riga_intestazione' => 2,
        'colonne' => ['numero' => 'Num', 'data_competenza' => 'B', 'descrizione' => 'Causale', 'entrata' => 'Entrate €', 'uscita' => 'E', 'anagrafica' => 'Chi', 'risorsa' => 'Cassa'],
    ]);

    expect($lettura->problemi)->toBe([])
        ->and($lettura->mappaProposta)->toBeFalse()
        ->and(array_column($lettura->righe, 'importo'))->toBe([125000, -31040, -2000])
        ->and(array_column($lettura->righe, 'data_competenza'))->toBe(['2023-03-05', '2023-03-07', '2023-03-09'])
        ->and($lettura->righe[0]['numero'])->toBe('12')
        ->and($lettura->colonneNonMappate)->toBe([]);
});

it('un file senza intestazioni si legge con `riga_intestazione` 0 e le lettere delle colonne', function () {
    $file = stoFileCsv([['01/02/2022', 'Bolletta luce', '-120,50'], ['15/02/2022', 'Rata', '200']]);

    $lettura = stoLeggi($file, ['riga_intestazione' => 0, 'colonne' => ['data_competenza' => 'A', 'descrizione' => 'B', 'importo' => 'C']]);

    expect($lettura->problemi)->toBe([])
        ->and(array_column($lettura->righe, 'importo'))->toBe([-12050, 20000])
        ->and($lettura->righe[0]['riga_file'])->toBe(1)
        ->and($lettura->righe[0]['originali'])->toBe(['Colonna A' => '01/02/2022', 'Colonna B' => 'Bolletta luce', 'Colonna C' => '-120,50']);
});

it('una mappa che non regge dice che cosa non va, con le colonne che ci sono', function () {
    $file = stoFileDanea('versamenti', stoVersamenti());

    $colonna = stoLeggi($file, ['colonne' => ['importo' => 'Ammontare', 'data_competenza' => 'Dt.compet.']]);
    $foglio = stoLeggi($file, ['foglio' => 'Riepilogo']);
    $senzaImporto = stoLeggi($file, ['colonne' => ['data_competenza' => 'Dt.compet.', 'descrizione' => 'Descrizione']]);

    expect($colonna->problemi['mappa.colonne.importo'])->toContain('«Ammontare»')->toContain('non c\'è nel foglio')->toContain('G «Importo»')
        ->and($colonna->righe)->toBe([])
        ->and($foglio->problemi['mappa.foglio'])->toContain('«Riepilogo» non c\'è')->toContain('«Movimenti»')
        ->and($senzaImporto->problemi['mappa.colonne.importo'])->toContain('Manca la colonna dell\'importo');
});

it('salta da sole le righe di totale e i titoli, e lo dice; le righe indicate nella mappa si saltano con il loro motivo', function () {
    $file = stoFileCsv([
        ['Protocollo', 'Data', 'Descrizione', 'Importo'],
        ['', '', 'GESTIONE ORDINARIA', ''],
        ['1', '10/01/2024', 'Luce', '-100,00'],
        ['', '', '', ''],
        ['2', '11/01/2024', 'Acqua', '-50,00'],
        ['3', '12/01/2024', 'Movimento annullato', '-999,00'],
        ['4', '13/01/2024', 'Gas (STORNATO)', '-10,00'],
        ['', '', 'Totale', '-150,00'],
    ]);

    $lettura = stoLeggi($file, ['salta' => ['righe' => [6], 'se_contiene' => ['stornato']]]);

    expect(array_column($lettura->righe, 'numero'))->toBe(['1', '2'])
        ->and($lettura->vuote)->toBe(1)
        ->and(collect($lettura->saltate)->pluck('motivo', 'riga')->all())->toBe([
            2 => 'senza importo, senza numero e senza date (un titolo o una nota)',
            6 => 'indicata nella mappa (salta.righe)',
            7 => 'contiene «stornato» (salta.se_contiene)',
            8 => 'riga di totale',
        ])
        ->and($lettura->righeDiTotale)->toBe([['riga' => 8, 'importo' => -15000]]);
});

it('⚠️ un importo o una data che non si capiscono non si indovinano: la riga non si legge, con il suo numero', function () {
    $file = stoFileCsv([
        ['Protocollo', 'Data', 'Descrizione', 'Importo'],
        ['1', '31/02/2024', 'Data che non esiste', '10,00'],
        ['2', '10/03/2024', 'Importo scritto a parole', 'dieci'],
        ['3', '11/03/2024', 'Importo ambiguo', '1,234'],
        ['4', '12/03/2024', 'Senza importo', ''],
        ['5', '13/03/2024', 'Buona', '1.234,56'],
    ]);

    $lettura = stoLeggi($file);
    $conSalto = stoLeggi($file, ['salta' => ['senza_importo' => true]]);

    expect(array_column($lettura->righe, 'numero'))->toBe(['5'])
        ->and($lettura->righe[0]['importo'])->toBe(123456)
        ->and(collect($lettura->illeggibili)->map(fn ($r) => $r['riga'].' '.$r['campo'].' '.$r['motivo'])->all())->toBe([
            '2 data_competenza la data non si legge',
            '3 importo l\'importo non si legge',
            '4 importo l\'importo non si legge',
            '5 importo manca l\'importo',
        ])
        // Le righe senza importo si possono saltare dicendolo: non lo decide il lettore.
        ->and(collect($conSalto->illeggibili)->pluck('riga')->all())->toBe([2, 3, 4])
        ->and(collect($conSalto->saltate)->pluck('motivo', 'riga')->all())->toBe([5 => 'senza importo (salta.senza_importo)']);
});

it('legge gli importi come li scrive una persona e rifiuta quelli ambigui', function (mixed $scritto, ?int $centesimi) {
    expect(ValoriStorico::centesimi($scritto))->toBe($centesimi);
})->with([
    [-389.15, -38915], [220, 22000], [0.1 + 0.2, 30], ['1.234,56', 123456], ['-1.202,84', -120284], ['1234.56', 123456], ['1,234.56', 123456],
    ['€ 45,00', 4500], ['(45,00)', -4500], ['45,00-', -4500], ['1.234', 123400], ['12', 1200], ['0,5', 50],
    ['12.345', 1234500], ['1.5', 150],
    ['1,234', null], ['12,345', null], ['abc', null], ['', null], ['1.2.3', null], ['0.125', null],
]);

it('legge le date dal numero seriale di Excel e dai formati scritti a mano, e non fa traboccare quelle che non esistono', function (mixed $scritta, ?string $data) {
    expect(ValoriStorico::data($scritta)?->toDateString())->toBe($data);
})->with([
    [46036, '2026-01-14'], [46036.5, '2026-01-14'], ['14/01/2026', '2026-01-14'], ['1/2/2026', '2026-02-01'], ['14-01-2026', '2026-01-14'],
    ['14.01.2026', '2026-01-14'], ['2026-01-14', '2026-01-14'], ['14/01/26', '2026-01-14'], ['14/01/2026 00:00:00', '2026-01-14'],
    ['31/02/2026', null], [2025, null], ['ieri', null], ['', null],
]);

it('le mappe pronte tollerano i nomi a video di Danea e gli accenti rovinati', function () {
    $video = ModelliStorico::proponi(['Numero protocollo', 'Data competenza', 'Data pagamento', 'Unit?', 'Anagrafica', 'Descrizione', 'Importo', 'Conto', 'Risorsa', 'Documento', 'Riferimento pagamento', 'Movimento riconciliato']);

    expect($video)->toMatchArray(['numero' => 'Numero protocollo', 'data_competenza' => 'Data competenza', 'data_pagamento' => 'Data pagamento', 'unita' => 'Unit?', 'riferimento_pagamento' => 'Riferimento pagamento'])
        ->and(ModelliStorico::riconosci(['Numero protocollo', 'Data competenza', 'Unit?', 'Anagrafica', 'Importo'])['chiave'])->toBe('danea.versamenti_rate')
        // Un elenco qualunque con un importo non è di Danea: il tipo lo dice chi carica.
        ->and(ModelliStorico::riconosci(['Data', 'Causale', 'Importo']))->toBeNull();
});
