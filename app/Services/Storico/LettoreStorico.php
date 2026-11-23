<?php

namespace App\Services\Storico;

use App\Models\Storico\StoricoRiga;
use App\Services\Import\Foglio;
use App\Services\Import\HeaderDetector;
use App\Services\Import\Parser\BannerParser;
use App\Services\Import\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

/**
 * Legge un file dello storico con una mappa delle colonne (Web Pro Italia, 23/11/2026).
 *
 * È la porta sola dell'archivio dello storico: un foglio di calcolo qualunque (xls, xlsx, csv), di qualunque
 * gestionale, più una mappa che dice quale colonna è quale campo. Chi capisce il file — un agente AI, o la persona
 * aiutata dalle mappe già pronte di {@see ModelliStorico} — scrive la mappa; qui non c'è una funzione per ogni tipo
 * di file. I fogli li apre `SpreadsheetReader`, lo stesso di «Importa dati»: le trappole degli xls di Danea (fogli
 * vuoti in coda, date come numeri seriali, decimali come testo) sono già risolte lì e in {@see ValoriStorico}.
 *
 * Il lettore non salva e non rifiuta: restituisce una {@see LetturaStorico} con le righe interpretate, quelle
 * saltate (con il motivo), quelle che non si leggono (con il numero di riga) e i `problemi` della mappa.
 *
 * ## Le righe che si saltano da sole, sempre dette nella risposta
 *
 * - le righe del tutto vuote (si contano e basta);
 * - le righe di totale: hanno un importo ma né numero né date, e nient'altro, oppure cominciano con «Totale»;
 * - i titoli e le note: righe senza importo, senza numero e senza date.
 *
 * Una riga con una data o un numero ma senza importo NON si salta da sola: non si legge, e ferma il caricamento
 * finché chi carica non decide (la corregge nel file, la indica in `salta.righe`, oppure accende `salta.senza_importo`).
 */
final class LettoreStorico
{
    /** Quante righe può avere un lotto letto da un file. Oltre, il file va diviso (un esercizio alla volta). */
    public const MASSIMO_RIGHE = 20000;

    /** Quante righe può avere un lotto mandato senza file (per chi traduce un PDF). */
    public const MASSIMO_RIGHE_SENZA_FILE = 200;

    /** Quante righe grezze dell'inizio del foglio si restituiscono, per far vedere com'è fatto. */
    private const RIGHE_GREZZE = 12;

    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly HeaderDetector $detector,
    ) {}

    /**
     * Il lettore dei fogli sceglie il formato dall'estensione, e il file caricato sta in una cartella temporanea con un
     * nome senza estensione: se ne fa una copia con l'estensione giusta, che si cancella appena letta. Niente passa dai
     * dischi dell'applicazione: del file resta solo quello che finisce nelle righe.
     */
    public function daCaricato(UploadedFile $file, MappaStorico $mappa): LetturaStorico
    {
        $estensione = strtolower($file->getClientOriginalExtension());
        if (! in_array($estensione, SpreadsheetReader::ESTENSIONI_AMMESSE, true)) {
            $lettura = new LetturaStorico;
            $lettura->problemi['file'] = 'Formato «'.$estensione.'» non gestito. Sono accettati: '.implode(', ', SpreadsheetReader::ESTENSIONI_AMMESSE).'.';

            return $lettura;
        }

        $base = tempnam(sys_get_temp_dir(), 'storico_');
        $copia = $base.'.'.$estensione;

        try {
            $estensione === 'csv' ? self::copiaCsv($file->getRealPath(), $copia) : copy($file->getRealPath(), $copia);

            return $this->daFile($copia, $file->getClientOriginalName(), $mappa);
        } finally {
            @unlink($copia);
            @unlink($base);
        }
    }

    /**
     * La copia di un csv, con in testa la riga `sep=` che dice al lettore qual è il separatore.
     *
     * Lasciato a se stesso il lettore lo indovina, e sbaglia proprio sui csv italiani: il punto e virgola separa le
     * colonne e la virgola sta dentro gli importi, e basta una riga di titolo sopra la tabella perché scelga la virgola.
     * Qui il separatore è quello che compare in più righe fra le prime trenta. La riga `sep=` non è una riga del
     * foglio: i numeri di riga restano quelli del file.
     */
    private static function copiaCsv(string $origine, string $copia): void
    {
        $contenuto = (string) file_get_contents($origine);
        $bom = str_starts_with($contenuto, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $corpo = substr($contenuto, strlen($bom));

        // Un file che dichiara già il separatore, o in UTF-16 (zeri fra i caratteri), si lascia com'è.
        if (str_starts_with(strtolower($corpo), 'sep=') || str_contains(substr($corpo, 0, 200), "\0")) {
            file_put_contents($copia, $contenuto);

            return;
        }

        $righe = array_slice(preg_split('/\r\n|\r|\n/', substr($corpo, 0, 20000)) ?: [], 0, 30);
        $migliore = [',', 0, 0];
        foreach ([';', ',', "\t", '|'] as $separatore) {
            $inQuante = count(array_filter($righe, fn ($r) => str_contains($r, $separatore)));
            $quanti = array_sum(array_map(fn ($r) => substr_count($r, $separatore), $righe));
            if ($inQuante > $migliore[1] || ($inQuante === $migliore[1] && $quanti > $migliore[2])) {
                $migliore = [$separatore, $inQuante, $quanti];
            }
        }

        file_put_contents($copia, $bom.'sep='.$migliore[0]."\n".$corpo);
    }

    /** Legge un file che sta già sul disco con la sua estensione. */
    public function daFile(string $percorso, ?string $nomeFile, MappaStorico $mappa): LetturaStorico
    {
        $lettura = new LetturaStorico;
        $lettura->mappa = $mappa;

        try {
            $fogli = $this->reader->leggi($percorso);
        } catch (RuntimeException $e) {
            $lettura->problemi['file'] = $e->getMessage();

            return $lettura;
        }

        $lettura->file = [
            'nome' => $nomeFile,
            'fogli' => array_map(fn (Foglio $f) => ['nome' => $f->nome, 'righe' => $f->numeroRighe()], $fogli),
            'foglio' => null,
            'riga_intestazione' => null,
            'colonne' => [],
            'prime_righe' => [],
        ];

        $foglio = $this->scegliFoglio($fogli, $mappa, $lettura);
        if ($foglio === null) {
            return $lettura;
        }
        $lettura->file['foglio'] = $foglio->nome;
        $lettura->file['prime_righe'] = $this->primeRighe($foglio);

        $indiceIntestazione = $this->rigaIntestazione($foglio, $mappa, $lettura);
        if ($indiceIntestazione === false) {
            return $lettura;
        }
        $lettura->file['riga_intestazione'] = $indiceIntestazione === null ? 0 : Foglio::rigaUtente($indiceIntestazione);

        $larghezza = max(array_map('count', $foglio->righe) ?: [0]);
        $intestazioni = [];
        for ($c = 0; $c < $larghezza; $c++) {
            $intestazioni[$c] = $indiceIntestazione === null ? '' : (ValoriStorico::testo($foglio->riga($indiceIntestazione)[$c] ?? null) ?? '');
        }

        // La testata degli Excel di Danea: «Condominio … - C. Fisc. …», «Esercizio ordinario "…"», «Periodo: 01/01/2026 - 31/12/2026».
        // Si propone a chi carica; una testata che non c'è o non si capisce non ferma niente.
        if ($indiceIntestazione !== null && $indiceIntestazione > 0) {
            try {
                $testata = (new BannerParser)->estrai($foglio);
                if ($testata['esercizio'] !== null) {
                    $lettura->esercizioDelFile = [
                        'etichetta' => $testata['esercizio']->etichetta,
                        'dal' => $testata['esercizio']->dataInizio->toDateString(),
                        'al' => $testata['esercizio']->dataFine->toDateString(),
                    ];
                }
                if ($testata['condominio'] !== null) {
                    $lettura->condominioDelFile = ['nome' => $testata['condominio']->nome, 'codice_fiscale' => $testata['condominio']->codiceFiscale];
                }
            } catch (Throwable) {
                // L'esercizio lo dice chi carica.
            }
        }

        if ($indiceIntestazione !== null) {
            $lettura->modello = ModelliStorico::riconosci(array_values($intestazioni));
        }

        // Le colonne: quelle indicate, oppure quelle proposte dalle intestazioni.
        $riferimenti = $mappa->colonne;
        if ($riferimenti === [] && $indiceIntestazione !== null) {
            $riferimenti = ModelliStorico::proponi(array_values($intestazioni));
            $lettura->mappaProposta = true;
        }

        $colonne = [];
        foreach ($riferimenti as $campo => $riferimento) {
            $indice = $this->risolviColonna($riferimento, $intestazioni);
            if ($indice === null) {
                $lettura->problemi["mappa.colonne.{$campo}"] = 'La colonna «'.$riferimento.'» indicata per «'.ModelliStorico::CAMPI[$campo].'» non c\'è nel foglio «'.$foglio->nome.'». '
                    .$this->elencoColonne($intestazioni);

                continue;
            }
            $colonne[$campo] = $indice;
        }

        $primaRiga = $mappa->primaRiga ?? ($indiceIntestazione === null ? 1 : Foglio::rigaUtente($indiceIntestazione) + 1);
        $lettura->mappa = $mappa->completata($foglio->nome, $indiceIntestazione === null ? 0 : Foglio::rigaUtente($indiceIntestazione), $riferimenti, $mappa->primaRiga);

        $haImporto = isset($colonne['importo']);
        $haEntrataUscita = isset($colonne['entrata']) || isset($colonne['uscita']);
        if (! $haImporto && ! $haEntrataUscita && ! isset($lettura->problemi['mappa.colonne.importo'])) {
            $lettura->problemi['mappa.colonne.importo'] = 'Manca la colonna dell\'importo: indica «importo» (con il segno), oppure «entrata» e «uscita». '.$this->elencoColonne($intestazioni);
        }
        if ($haImporto && $haEntrataUscita) {
            $lettura->problemi['mappa.colonne.importo'] = 'Indica la colonna dell\'importo oppure quelle di entrata e uscita, non tutte insieme.';
        }

        $lettura->file['colonne'] = $this->descriviColonne($foglio, $intestazioni, $colonne, $primaRiga - 1);
        $mappate = array_flip($colonne);
        foreach ($intestazioni as $c => $nome) {
            if ($nome !== '' && ! isset($mappate[$c])) {
                $lettura->colonneNonMappate[] = $nome;
            }
        }

        if ($lettura->problemi !== []) {
            return $lettura;
        }

        $this->leggiRighe($foglio, $intestazioni, $colonne, $primaRiga - 1, $lettura);

        return $lettura;
    }

    /**
     * Poche righe mandate senza un file (per chi traduce un PDF o una schermata): ogni riga è un oggetto con i campi
     * comuni. Stessa lettura di date e importi; quello che la riga porta in più resta fra i suoi originali.
     *
     * @param  list<mixed>  $righe
     */
    public function daRighe(array $righe): LetturaStorico
    {
        $lettura = new LetturaStorico;

        foreach (array_values($righe) as $i => $riga) {
            $numero = $i + 1;

            if (! is_array($riga)) {
                $lettura->illeggibili[] = ['riga' => $numero, 'campo' => 'riga', 'valore' => $this->corto($riga), 'motivo' => 'la riga non è un oggetto con i campi'];

                continue;
            }
            if (array_filter($riga, fn ($v) => ! ValoriStorico::vuoto($v)) === []) {
                $lettura->vuote++;

                continue;
            }

            $valori = [];
            foreach (array_keys(ModelliStorico::CAMPI) as $campo) {
                $valori[$campo] = $riga[$campo] ?? null;
            }
            $originali = [];
            foreach ($riga as $chiave => $valore) {
                if (! ValoriStorico::vuoto($valore)) {
                    $originali[(string) $chiave] = is_scalar($valore) ? $valore : json_encode($valore, JSON_UNESCAPED_UNICODE);
                }
            }

            $this->interpreta($numero, $valori, $originali, $this->corto(implode(' · ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $originali))), $lettura, new MappaStorico, false);
        }

        return $lettura;
    }

    // --- Il foglio, l'intestazione, le colonne ---------------------------------------------------------------------

    /** @param  list<Foglio>  $fogli */
    private function scegliFoglio(array $fogli, MappaStorico $mappa, LetturaStorico $lettura): ?Foglio
    {
        if ($mappa->foglio !== null) {
            if (ctype_digit($mappa->foglio) && isset($fogli[(int) $mappa->foglio - 1])) {
                return $fogli[(int) $mappa->foglio - 1];
            }
            foreach ($fogli as $foglio) {
                if (mb_strtolower(trim($foglio->nome)) === mb_strtolower($mappa->foglio)) {
                    return $foglio;
                }
            }
            $lettura->problemi['mappa.foglio'] = 'Il foglio «'.$mappa->foglio.'» non c\'è. I fogli con dei dati sono: '.implode(', ', array_map(fn (Foglio $f) => '«'.$f->nome.'»', $fogli)).'.';

            return null;
        }

        // Senza indicazione: il foglio in cui si riconoscono più intestazioni, altrimenti il primo.
        $migliore = $fogli[0];
        $punti = 0;
        foreach ($fogli as $foglio) {
            $trovata = $this->detector->trova($foglio, ModelliStorico::etichetteNote(), 2);
            if ($trovata !== null && count($trovata['trovate']) > $punti) {
                $migliore = $foglio;
                $punti = count($trovata['trovate']);
            }
        }

        return $migliore;
    }

    /**
     * L'indice (da zero) della riga delle intestazioni; `null` se il file non ne ha (`riga_intestazione` = 0);
     * `false` se non si trova, con il problema già scritto.
     */
    private function rigaIntestazione(Foglio $foglio, MappaStorico $mappa, LetturaStorico $lettura): int|null|false
    {
        if ($mappa->rigaIntestazione === 0) {
            return null;
        }

        if ($mappa->rigaIntestazione !== null) {
            if ($mappa->rigaIntestazione < 1 || $mappa->rigaIntestazione > $foglio->numeroRighe()) {
                $lettura->problemi['mappa.riga_intestazione'] = 'La riga '.$mappa->rigaIntestazione.' non c\'è: il foglio «'.$foglio->nome.'» ha '.$foglio->numeroRighe().' righe.';

                return false;
            }

            return $mappa->rigaIntestazione - 1;
        }

        $trovata = $this->detector->trova($foglio, ModelliStorico::etichetteNote(), 3) ?? $this->detector->trova($foglio, ModelliStorico::etichetteNote(), 2);
        if ($trovata === null) {
            $lettura->problemi['mappa.riga_intestazione'] = 'Non trovo la riga con i nomi delle colonne nelle prime '.HeaderDetector::RIGHE_DA_ISPEZIONARE.' righe del foglio «'.$foglio->nome
                .'». Indica tu la riga dell\'intestazione, contata come in Excel; se il file non ha intestazioni scrivi 0 e indica le colonne con la lettera (A, B, C…).';

            return false;
        }

        return $trovata['riga'];
    }

    /**
     * Da «Data competenza» o da «C» all'indice della colonna. Prima il nome nell'intestazione, poi la lettera.
     *
     * @param  array<int, string>  $intestazioni
     */
    private function risolviColonna(string $riferimento, array $intestazioni): ?int
    {
        foreach ($intestazioni as $indice => $nome) {
            if ($nome !== '' && ModelliStorico::uguali($nome, $riferimento)) {
                return $indice;
            }
        }

        $indice = ValoriStorico::indiceDaLettera(trim($riferimento));

        return $indice !== null && $indice < max(count($intestazioni), 1) ? $indice : null;
    }

    /** @param  array<int, string>  $intestazioni */
    private function elencoColonne(array $intestazioni): string
    {
        $nomi = [];
        foreach ($intestazioni as $c => $nome) {
            $nomi[] = ValoriStorico::lettera($c).($nome !== '' ? ' «'.$nome.'»' : '');
        }

        return 'Le colonne del foglio sono: '.implode(', ', $nomi).'.';
    }

    /**
     * Le colonne del foglio come le vede chi corregge la mappa: lettera, nome, a quale campo va, un esempio del contenuto.
     *
     * @param  array<int, string>  $intestazioni
     * @param  array<string, int>  $colonne
     * @return list<array{lettera: string, nome: string, campo: ?string, esempio: ?string}>
     */
    private function descriviColonne(Foglio $foglio, array $intestazioni, array $colonne, int $primaRigaIndice): array
    {
        $campoDi = [];
        foreach ($colonne as $campo => $indice) {
            $campoDi[$indice] ??= $campo;
        }

        $fuori = [];
        foreach ($intestazioni as $c => $nome) {
            $esempio = null;
            for ($r = $primaRigaIndice; $r < min($foglio->numeroRighe(), $primaRigaIndice + 30) && $esempio === null; $r++) {
                $cella = $foglio->riga($r)[$c] ?? null;
                if (! ValoriStorico::vuoto($cella)) {
                    $eData = ValoriStorico::sembraUnaData($nome) || in_array($campoDi[$c] ?? null, StoricoRiga::CAMPI_DATA, true);
                    $esempio = $this->corto(ValoriStorico::originale($cella, $eData), 60);
                }
            }
            if ($nome === '' && $esempio === null) {
                continue;
            }
            $fuori[] = ['lettera' => ValoriStorico::lettera($c), 'nome' => $nome, 'campo' => $campoDi[$c] ?? null, 'esempio' => $esempio];
        }

        return $fuori;
    }

    /** L'inizio del foglio così com'è, per chi deve dire dov'è l'intestazione: [{riga, celle}]. */
    private function primeRighe(Foglio $foglio): array
    {
        $fuori = [];
        for ($r = 0; $r < min($foglio->numeroRighe(), self::RIGHE_GREZZE); $r++) {
            $celle = array_map(fn ($v) => ValoriStorico::vuoto($v) ? null : $this->corto($v, 40), $foglio->riga($r));
            while ($celle !== [] && end($celle) === null) {
                array_pop($celle);
            }
            $fuori[] = ['riga' => Foglio::rigaUtente($r), 'celle' => array_values($celle)];
        }

        return $fuori;
    }

    // --- Le righe --------------------------------------------------------------------------------------------------

    /**
     * @param  array<int, string>  $intestazioni
     * @param  array<string, int>  $colonne
     */
    private function leggiRighe(Foglio $foglio, array $intestazioni, array $colonne, int $primaRigaIndice, LetturaStorico $lettura): void
    {
        $mappa = $lettura->mappa;
        $ultima = min($foglio->numeroRighe(), $mappa->ultimaRiga ?? PHP_INT_MAX);
        $saltaRighe = array_flip($mappa->saltaRighe);
        $colonneData = [];
        foreach (StoricoRiga::CAMPI_DATA as $campo) {
            if (isset($colonne[$campo])) {
                $colonneData[$colonne[$campo]] = true;
            }
        }

        // I nomi delle colonne per gli originali: quelle senza nome diventano «Colonna C», le ripetute «Nome (2)».
        $chiavi = [];
        foreach ($intestazioni as $c => $nome) {
            $chiave = $nome !== '' ? $nome : 'Colonna '.ValoriStorico::lettera($c);
            for ($n = 2, $base = $chiave; in_array($chiave, $chiavi, true); $n++) {
                $chiave = $base.' ('.$n.')';
            }
            $chiavi[$c] = $chiave;
        }

        for ($r = max(0, $primaRigaIndice); $r < $ultima; $r++) {
            $celle = $foglio->riga($r);
            $numero = Foglio::rigaUtente($r);

            $originali = [];
            foreach ($celle as $c => $cella) {
                if (! ValoriStorico::vuoto($cella)) {
                    $originali[$chiavi[$c] ?? 'Colonna '.ValoriStorico::lettera($c)] = ValoriStorico::originale($cella, isset($colonneData[$c]) || ValoriStorico::sembraUnaData($intestazioni[$c] ?? ''));
                }
            }
            if ($originali === []) {
                $lettura->vuote++;

                continue;
            }
            $testo = $this->corto(implode(' · ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $originali)), 160);

            if (isset($saltaRighe[$numero])) {
                $lettura->saltate[] = ['riga' => $numero, 'motivo' => 'indicata nella mappa (salta.righe)', 'testo' => $testo];

                continue;
            }
            foreach ($mappa->saltaSeContiene as $ago) {
                foreach ($celle as $cella) {
                    if (is_string($cella) && mb_stripos($cella, $ago) !== false) {
                        $lettura->saltate[] = ['riga' => $numero, 'motivo' => 'contiene «'.$ago.'» (salta.se_contiene)', 'testo' => $testo];

                        continue 3;
                    }
                }
            }

            $valori = [];
            foreach ($colonne as $campo => $indice) {
                $valori[$campo] = $celle[$indice] ?? null;
            }

            $this->interpreta($numero, $valori, $originali, $testo, $lettura, $mappa, true);

            if (count($lettura->righe) > self::MASSIMO_RIGHE) {
                $lettura->righe = [];
                $lettura->problemi['file'] = 'Il foglio ha più di '.number_format(self::MASSIMO_RIGHE, 0, ',', '.').' righe: carica un esercizio alla volta, o dividi il file.';

                return;
            }
        }
    }

    /**
     * Una riga: i valori grezzi dei campi diventano la riga interpretata, oppure una riga saltata, oppure una (o più)
     * voci fra le righe che non si leggono.
     *
     * @param  array<string, mixed>  $valori  campo => valore grezzo
     * @param  array<string, mixed>  $originali
     */
    private function interpreta(int $numero, array $valori, array $originali, string $testo, LetturaStorico $lettura, MappaStorico $mappa, bool $daFile): void
    {
        $pieno = fn (string $campo) => ! ValoriStorico::vuoto($valori[$campo] ?? null);
        $haImporto = $pieno('importo') || $pieno('entrata') || $pieno('uscita');
        $haData = $pieno('data_competenza') || $pieno('data_pagamento');
        $testiPieni = array_filter(StoricoRiga::CAMPI_TESTO, fn ($campo) => $campo !== 'numero' && $pieno($campo));

        if ($daFile && ! $pieno('numero') && ! $haData) {
            if ($haImporto && ($testiPieni === [] || $this->cominciaConTotale($valori, $originali))) {
                $importo = $this->importo($valori);
                $lettura->saltate[] = ['riga' => $numero, 'motivo' => 'riga di totale', 'testo' => $testo];
                if ($importo !== null) {
                    $lettura->righeDiTotale[] = ['riga' => $numero, 'importo' => $importo];
                }

                return;
            }
            if (! $haImporto) {
                $lettura->saltate[] = ['riga' => $numero, 'motivo' => 'senza importo, senza numero e senza date (un titolo o una nota)', 'testo' => $testo];

                return;
            }
        }

        if (! $haImporto) {
            if ($mappa->saltaSenzaImporto) {
                $lettura->saltate[] = ['riga' => $numero, 'motivo' => 'senza importo (salta.senza_importo)', 'testo' => $testo];
            } else {
                $lettura->illeggibili[] = ['riga' => $numero, 'campo' => 'importo', 'valore' => '', 'motivo' => 'manca l\'importo'];
            }

            return;
        }

        $buona = true;

        foreach (['importo', 'entrata', 'uscita'] as $campo) {
            if ($pieno($campo) && ValoriStorico::centesimi($valori[$campo]) === null) {
                $lettura->illeggibili[] = ['riga' => $numero, 'campo' => $campo, 'valore' => $this->corto($valori[$campo], 60), 'motivo' => 'l\'importo non si legge'];
                $buona = false;
            }
        }

        $date = [];
        foreach (StoricoRiga::CAMPI_DATA as $campo) {
            $date[$campo] = null;
            if ($pieno($campo)) {
                $data = ValoriStorico::data($valori[$campo]);
                if ($data === null) {
                    $lettura->illeggibili[] = ['riga' => $numero, 'campo' => $campo, 'valore' => $this->corto($valori[$campo], 60), 'motivo' => 'la data non si legge'];
                    $buona = false;
                } else {
                    $date[$campo] = $data->toDateString();
                }
            }
        }

        if (! $buona) {
            return;
        }

        $riga = ['riga_file' => $numero, 'importo' => (int) $this->importo($valori)] + $date;
        foreach (StoricoRiga::CAMPI_TESTO as $campo) {
            $riga[$campo] = ValoriStorico::testo($valori[$campo] ?? null, match ($campo) {
                'numero' => 100,
                'descrizione' => 5000,
                default => 255,
            });
        }
        $riga['originali'] = $originali;

        $lettura->righe[] = $riga;
    }

    /**
     * L'importo della riga in centesimi: quello con il segno, oppure entrata meno uscita. La colonna delle uscite
     * conta sempre come uscita, anche se nel file è scritta con il meno.
     */
    private function importo(array $valori): ?int
    {
        if (! ValoriStorico::vuoto($valori['importo'] ?? null)) {
            return ValoriStorico::centesimi($valori['importo']);
        }

        $entrata = ValoriStorico::vuoto($valori['entrata'] ?? null) ? 0 : ValoriStorico::centesimi($valori['entrata']);
        $uscita = ValoriStorico::vuoto($valori['uscita'] ?? null) ? 0 : ValoriStorico::centesimi($valori['uscita']);

        return $entrata === null || $uscita === null ? null : $entrata - abs($uscita);
    }

    /** Il primo testo della riga comincia con «Totale», «Totali», «Saldo», «Riporto»? */
    private function cominciaConTotale(array $valori, array $originali): bool
    {
        foreach ($originali as $valore) {
            if (is_string($valore) && trim($valore) !== '') {
                return preg_match('/^(totale|totali|tot\.|saldo|riporto|a riportare)(\b|$)/iu', trim($valore)) === 1;
            }
        }

        return false;
    }

    private function corto(mixed $valore, int $lunghezza = 120): string
    {
        $testo = is_scalar($valore) ? (string) $valore : (string) json_encode($valore, JSON_UNESCAPED_UNICODE);
        if (is_float($valore) && floor($valore) === $valore && abs($valore) < 1e15) {
            $testo = (string) (int) $valore;
        }
        $testo = trim((string) preg_replace('/\s+/u', ' ', $testo));

        return mb_strlen($testo) > $lunghezza ? mb_substr($testo, 0, $lunghezza - 1).'…' : $testo;
    }
}
