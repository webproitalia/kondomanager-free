<?php

/**
 * Gli aiuti dei test dell'archivio dello storico (Web Pro Italia, 23/11/2026). Nessun test qui dentro. Prefisso `sto`:
 * Pest carica tutti i file nello stesso processo.
 *
 * I file di prova si scrivono qui, a ogni test, con la stessa disposizione degli Excel veri delle schede Movimenti di
 * Danea Domustudio (un foglio «Movimenti», il titolo in riga 1, condominio ed esercizio nelle righe 3 e 4, le
 * intestazioni in riga 6, i dati dalla 7, le date come celle data) e con soli dati finti.
 */

use App\Models\Anagrafica;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\Esercizio;
use App\Models\Fornitore;
use App\Models\Immobile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Shared\Date as DataExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** Le intestazioni vere delle schede Movimenti di Danea, e della stampa «Elenco rate versate». */
const STO_COLONNE = [
    'gestione' => ['Protoc.', 'Dt.compet.', 'Dt.pagam.', 'Dt.fattur.', 'Descrizione', 'Importo', 'Fornitore', 'Conto', 'Documento', 'Risorsa', 'Rif.pag.', 'Imprevisto', 'Ripartizione', 'Scadenza', 'Note interne', 'Riconciliato'],
    'personali' => ['Protoc.', 'Dt.compet.', 'Dt.pagam.', 'Dt.fattur.', 'Descrizione', 'Importo', 'Fornitore', 'Conto', 'Documento', 'Risorsa', 'Rif.pag.', 'Unità', 'Anagrafica', 'Scadenza', 'Riconciliato'],
    'versamenti' => ['Protoc.', 'Dt.compet.', 'Dt.pagam.', 'Unità', 'Anagrafica', 'Descrizione', 'Importo', 'Conto', 'Risorsa', 'Documento', 'Rif.pag.', 'Riconciliato'],
    'giroconti' => ['Protoc.', 'Data', 'Descrizione', 'Importo', 'Risorsa orig.', 'Risorsa dest.', 'Rif.pag.', 'Documento', 'Riconciliato'],
    'fondi' => ['Protoc.', 'Data', 'Importo', 'Fondo', 'Conto', 'Descrizione', 'Ripartizione', '', ''],
];

/** Un utente con il ruolo amministratore e tutti i permessi. */
function stoAmministratore(): User
{
    app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    $ruolo = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'amministratore', 'guard_name' => 'web']);
    foreach (\App\Enums\Permission::cases() as $permesso) {
        \Spatie\Permission\Models\Permission::findOrCreate($permesso->value, 'web');
    }
    $ruolo->syncPermissions(\App\Enums\Permission::cases());

    $utente = User::factory()->create(['name' => 'Studio Prova']);
    $utente->assignRole($ruolo);

    return $utente;
}

/**
 * Un condominio finto con quattro unità, quattro persone, un esercizio 2024 e due fornitori.
 *
 * @return array{condominio: Condominio, esercizio: Esercizio, persone: array<string, Anagrafica>, unita: array<string, Immobile>, fornitori: array<string, Fornitore>}
 */
function stoCondominio(string $nome = 'Le Magnolie'): array
{
    static $seq = 0;
    $seq++;

    $condominio = Condominio::factory()->create(['nome' => $nome, 'codice_fiscale' => '9100000000'.($seq % 10)]);
    $esercizio = Esercizio::factory()->create(['condominio_id' => $condominio->id, 'nome' => 'Esercizio 2024', 'data_inizio' => '2024-01-01', 'data_fine' => '2024-12-31']);

    $persone = [];
    foreach (['Mario Rossi', 'Anna Bianchi', 'Luca Verdi', 'Sara Neri'] as $i => $nomePersona) {
        $persone[$nomePersona] = Anagrafica::forceCreate([
            'nome' => $nomePersona, 'email' => "sto{$seq}-{$i}@prova.it", 'indirizzo' => 'Via Roma 1',
            'codice_fiscale' => 'STO'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT).str_pad((string) $i, 9, '0', STR_PAD_LEFT),
        ]);
        $persone[$nomePersona]->condomini()->syncWithoutDetaching([$condominio->id]);
    }

    $unita = [];
    foreach (['Interno 1', 'Interno 2', 'Interno 3', 'Attico'] as $i => $nomeUnita) {
        $unita[$nomeUnita] = Immobile::create(['condominio_id' => $condominio->id, 'nome' => $nomeUnita, 'interno' => (string) ($i + 1)]);
    }

    $fornitori = [];
    foreach (['Idraulica Aurora s.r.l.', 'Pulizie Alba s.n.c.'] as $ragione) {
        $fornitori[$ragione] = Fornitore::forceCreate(['ragione_sociale' => $ragione]);
    }

    return compact('condominio', 'esercizio', 'persone', 'unita', 'fornitori');
}

/**
 * Un Excel finto con la disposizione delle schede Movimenti di Danea.
 *
 * `$righe`: una riga è un elenco di valori nell'ordine delle colonne della scheda. Una data si scrive `'2024-03-15'`
 * e diventa una cella data (un numero seriale, come nei file veri); un importo è un numero.
 * `$opzioni`: `condominio` e `cf` (la testata), `esercizio` e `periodo`, `colonne` (per cambiare le intestazioni),
 * `estensione` (xls o xlsx), `senza_testata` (le intestazioni in riga 1), `nome` (il nome del file).
 */
function stoFileDanea(string $scheda, array $righe, array $opzioni = []): UploadedFile
{
    $colonne = $opzioni['colonne'] ?? STO_COLONNE[$scheda];
    $libro = new Spreadsheet;
    $foglio = $libro->getActiveSheet();
    $foglio->setTitle('Movimenti');

    $prima = 1;
    if (! ($opzioni['senza_testata'] ?? false)) {
        $foglio->setCellValue('A1', 'Movimenti');
        $foglio->setCellValue('A3', 'Condominio '.($opzioni['condominio'] ?? 'Le Magnolie').' - C. Fisc. '.($opzioni['cf'] ?? '91000000001'));
        $foglio->setCellValue('I3', 'Esercizio ordinario  "'.($opzioni['esercizio'] ?? 'Ordinario 2024').'"');
        $foglio->setCellValue('A4', 'Via dei Tigli 12 - 03100 Frosinone (FR)');
        $foglio->setCellValue('I4', 'Periodo: '.($opzioni['periodo'] ?? '01/01/2024 - 31/12/2024'));
        $prima = 6;
    }

    $foglio->fromArray($colonne, null, 'A'.$prima);
    foreach (array_values($righe) as $i => $riga) {
        foreach (array_values($riga) as $c => $valore) {
            if (is_string($valore) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valore) === 1) {
                $valore = DataExcel::PHPToExcel(new DateTimeImmutable($valore.' 00:00:00', new DateTimeZone('UTC')));
            }
            if ($valore !== null) {
                $foglio->setCellValue([$c + 1, $prima + 1 + $i], $valore);
            }
        }
    }

    $estensione = $opzioni['estensione'] ?? 'xls';
    $percorso = tempnam(sys_get_temp_dir(), 'sto_').'.'.$estensione;
    $estensione === 'xls'
        ? (new \PhpOffice\PhpSpreadsheet\Writer\Xls($libro))->save($percorso)
        : (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save($percorso);
    $libro->disconnectWorksheets();

    return new UploadedFile($percorso, $opzioni['nome'] ?? 'Movimenti.'.$estensione, null, null, true);
}

/** Un file csv finto, scritto come lo salverebbe un altro gestionale (punto e virgola, importi all'italiana). */
function stoFileCsv(array $righe, string $nome = 'movimenti.csv'): UploadedFile
{
    $percorso = tempnam(sys_get_temp_dir(), 'sto_').'.csv';
    file_put_contents($percorso, implode("\n", array_map(fn (array $r) => implode(';', $r), $righe))."\n");

    return new UploadedFile($percorso, $nome, 'text/csv', null, true);
}

/** Cinque versamenti finti del 2024: totale 1.250,50 €, con un rimborso. */
function stoVersamenti(): array
{
    return [
        ['R1', '2024-01-15', '2024-01-14', 'Interno 1', 'ROSSI MARIO', 'Rata nr. 1', 300.00, 'Rate', 'Banca Demo c/c', null, 'Bonifico', 'Sì'],
        ['R2', '2024-02-10', '2024-02-09', 'Interno 2', 'BIANCHI ANNA', 'Rata nr. 1', 420.50, 'Rate', 'Banca Demo c/c', null, 'Bonifico', 'Sì'],
        ['R3', '2024-03-05', '2024-03-05', 'Interno 3', 'Verdi Luca', 'Rata nr. 1 + Rata nr. 2', 380.00, 'Rate', 'Cassa contanti', null, 'Contanti', 'No'],
        ['R4', '2024-06-20', '2024-06-21', 'Attico', 'NERI SARA / NERI PAOLO', 'Acconto quote', 200.00, 'Rate', 'Banca Demo c/c', null, 'Bonifico', 'No'],
        ['R5', '2024-07-01', '2024-07-01', 'Interno 1', 'ROSSI MARIO', 'Rimborso quote', -50.00, 'Rate', 'Cassa contanti', null, 'Contanti', 'No'],
    ];
}

/** Quattro movimenti di gestione finti: spese negative, una riga senza date (la ritenuta) e una con il fornitore con la parentesi. */
function stoGestione(): array
{
    return [
        ['G1', '2024-01-20', '2024-01-25', '2024-01-18', 'Riparazione pompa', -389.15, 'Idraulica Aurora s.r.l.', 'Manutenzioni (tab. A1) / Riparazioni', 'fatt. 7/24', 'Banca Demo c/c', 'Bonifico', 'Sì', null, null, null, 'No'],
        ['G2', null, null, null, 'Ritenuta su fatt. 7/24', -12.97, 'Erario', 'Manutenzioni (tab. A1) / Riparazioni', null, 'Banca Demo c/c', null, null, null, null, null, 'No'],
        ['G3', '2024-02-28', '2024-03-02', '2024-02-27', 'Pulizia scale febbraio', -210.00, 'Pulizie Alba s.n.c. (pulizie)', 'Pulizie (tab. A1) / Scale', 'fatt. 31', 'Banca Demo c/c', 'Bonifico', 'No', null, '2024-03-31', null, 'No'],
        ['G4', '2024-05-02', '2024-05-02', null, 'Spese bancarie', -4.50, 'Banca Demo', 'Spese generali (tab. A1) / Banca', null, 'Banca Demo c/c', null, 'No', null, null, null, 'Sì'],
    ];
}

/** Una chiave di agente per l'utente, e il suo testo. */
function stoChiave(User $utente, bool $solaLettura = false): string
{
    [, $testo] = ChiaveAgente::genera('Assistente di prova', $utente, $solaLettura);

    return $testo;
}

/** L'indirizzo di una funzione dello storico del condominio. */
function stoUrl(Condominio $condominio, string $coda = ''): string
{
    return "/admin/gestionale/{$condominio->id}/storico".($coda !== '' ? '/'.$coda : '');
}
