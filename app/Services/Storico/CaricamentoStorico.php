<?php

namespace App\Services\Storico;

use App\Enums\TipoRigaStorico;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\Esercizio;
use App\Models\Storico\StoricoLotto;
use App\Models\Storico\StoricoRiga;
use App\Models\User;
use App\Services\Import\HeaderDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Il caricamento di un lotto nell'archivio dello storico (Web Pro Italia, 23/11/2026): anteprima, conferma, eliminazione.
 *
 * ## I controlli certi
 *
 * Un lotto si salva solo se:
 * - la mappa regge (il foglio c'è, l'intestazione c'è, le colonne indicate esistono, c'è la colonna dell'importo);
 * - si sa di che tipo sono le righe e di quale esercizio;
 * - **nessuna riga è illeggibile** (un importo o una data che non si capiscono, un importo che manca);
 * - i **totali dichiarati**, quando ci sono, sono uguali a quelli calcolati: lo stesso numero di righe, la stessa somma
 *   al centesimo;
 * - **non c'è già** un lotto dello stesso tipo, per lo stesso condominio e lo stesso esercizio (a meno che lo si
 *   sostituisca: `sostituisci_lotto`).
 *
 * Tutto o niente: il lotto e le sue righe si scrivono in una transazione sola. L'anteprima fa gli stessi conti e non
 * scrive. Un file con la sola intestazione non è un errore: si dice «nessuna riga» e non si crea nessun lotto.
 *
 * ## Quello che si dice e non ferma
 *
 * Le righe saltate (con il motivo), le righe senza data di competenza (Danea a video non le conta: chi carica deve
 * poter confrontare), le date fuori dall'esercizio, le colonne del file che la mappa non usa (restano fra gli
 * originali di ogni riga), il condominio scritto nel file quando non sembra quello in cui si carica.
 *
 * Lo storico non tocca nient'altro: né conti, né saldi, né rate. Eliminare un lotto toglie le sue righe e basta.
 */
final class CaricamentoStorico
{
    /** Quante voci al massimo si elencano in ogni elenco del resoconto (il numero intero sta nei conteggi). */
    private const ELENCO_MASSIMO = 200;

    /** Quante righe interpretate si mostrano in testa e in coda. */
    private const RIGHE_MOSTRATE = 5;

    public function __construct(private readonly LettoreStorico $lettore) {}

    /**
     * L'anteprima: legge e controlla, non salva niente.
     *
     * @param  array<string, mixed>  $dati  la richiesta già validata
     */
    public function anteprima(Condominio $condominio, array $dati, ?UploadedFile $file): array
    {
        return $this->prepara($condominio, $dati, $file)['resoconto'];
    }

    /**
     * La conferma: salva il lotto con tutte le sue righe, oppure niente.
     *
     * Tre esiti: salvato (`salvato` vero, con il lotto); niente da salvare, perché non ci sono righe (`salvato` falso,
     * senza `rifiuto`: non è un errore); rifiutato da un controllo certo (`rifiuto` con la frase e gli errori campo per
     * campo: chi chiama risponde 422).
     *
     * @param  array<string, mixed>  $dati  la richiesta già validata
     * @return array{salvato: bool, messaggio: string, lotto: ?array, resoconto: array, rifiuto?: array{messaggio: string, errori: array<string, list<string>>}}
     */
    public function carica(Condominio $condominio, array $dati, ?UploadedFile $file, ?User $utente, ?ChiaveAgente $chiave): array
    {
        $p = $this->prepara($condominio, $dati, $file);
        $resoconto = $p['resoconto'];

        if ($resoconto['nessuna_riga']) {
            return ['salvato' => false, 'messaggio' => 'Nessuna riga da caricare: non è stato creato nessun lotto.', 'lotto' => null, 'resoconto' => $resoconto];
        }

        if ($resoconto['motivi'] !== []) {
            return $this->rifiuto($p['errori'], $resoconto);
        }

        /** @var TipoRigaStorico $tipo */
        $tipo = $p['tipo'];
        $collegamenti = new CollegamentiStorico($condominio);

        try {
            $lotto = DB::transaction(function () use ($condominio, $p, $tipo, $collegamenti, $file, $utente, $chiave, $resoconto) {
                $p['sostituisci']?->delete();

                $lotto = StoricoLotto::create([
                    'condominio_id' => $condominio->id,
                    'tipo' => $tipo->value,
                    'esercizio_etichetta' => $p['esercizio']['etichetta'],
                    'esercizio_chiave' => StoricoLotto::chiaveEsercizio($p['esercizio']['etichetta']),
                    'esercizio_dal' => $p['esercizio']['dal'],
                    'esercizio_al' => $p['esercizio']['al'],
                    'esercizio_id' => $p['esercizio']['esercizio_id'],
                    'sorgente' => $p['sorgente'],
                    'nome_file' => $file ? mb_substr($file->getClientOriginalName(), 0, 255) : null,
                    'numero_righe' => $resoconto['totali']['righe'],
                    'totale' => $resoconto['totali']['totale'],
                    'totale_entrate' => $resoconto['totali']['entrate'],
                    'totale_uscite' => $resoconto['totali']['uscite'],
                    'dichiarati' => $p['dichiarati'],
                    'mappa' => $file ? $p['lettura']->mappa->inArray() : null,
                    'saltate' => array_slice($p['lettura']->saltate, 0, self::ELENCO_MASSIMO) ?: null,
                    'created_by' => $utente?->id,
                    'chiave_agente_id' => $chiave?->id,
                ]);

                foreach (array_chunk($p['lettura']->righe, 500) as $blocco) {
                    StoricoRiga::insert(array_map(fn (array $riga) => [
                        'lotto_id' => $lotto->id,
                        'condominio_id' => $condominio->id,
                        'tipo' => $tipo->value,
                        'riga_file' => $riga['riga_file'],
                        'numero' => $riga['numero'],
                        'data_competenza' => $riga['data_competenza'],
                        'data_pagamento' => $riga['data_pagamento'],
                        'descrizione' => $riga['descrizione'],
                        'importo' => $riga['importo'],
                        'verso' => $tipo->verso($riga['importo']),
                        'conto' => $riga['conto'],
                        'controparte' => $riga['controparte'],
                        'unita' => $riga['unita'],
                        'anagrafica' => $riga['anagrafica'],
                        'risorsa' => $riga['risorsa'],
                        'risorsa_destinazione' => $riga['risorsa_destinazione'],
                        'documento' => $riga['documento'],
                        'riferimento_pagamento' => $riga['riferimento_pagamento'],
                        'anagrafica_id' => $collegamenti->persona($riga['anagrafica']),
                        'immobile_id' => $collegamenti->unita($riga['unita']),
                        'fornitore_id' => $collegamenti->fornitore($riga['controparte']),
                        'originali' => json_encode($riga['originali'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    ], $blocco));
                }

                return $lotto;
            });
        } catch (UniqueConstraintViolationException) {
            // Due caricamenti uguali nello stesso istante: il secondo trova l'indice unico. La frase è quella del doppione.
            $gia = $this->doppione($condominio, $tipo, $p['esercizio']['etichetta'], null);

            return $this->rifiuto(['doppione' => $gia ? $this->fraseDoppione($gia) : 'C\'è già un lotto di questo tipo per questo esercizio.'], $resoconto);
        }

        $messaggio = 'Lotto caricato nello storico: '.$lotto->nomeInFrase().', '.self::quanteRighe($lotto->numero_righe).', totale '.ValoriStorico::euroItaliano($lotto->totale).' €.'
            .($p['sostituisci'] ? ' Ha preso il posto del lotto n. '.$p['sostituisci']->id.'.' : '')
            .' Lo storico si consulta e basta: non entra nei conti.';

        return ['salvato' => true, 'messaggio' => $messaggio, 'lotto' => self::descrivi($lotto->load(['autore:id,name', 'chiaveAgente:id,nome'])), 'resoconto' => $resoconto];
    }

    /**
     * Il rifiuto di un caricamento. La frase breve dice quali controlli non sono passati senza ripetere i dati del file
     * (è quella che finisce nel registro delle azioni degli agenti); gli errori, campo per campo, dicono tutto.
     *
     * @param  array<string, string|list<string>>  $errori
     */
    private function rifiuto(array $errori, array $resoconto): array
    {
        $brevi = [];
        foreach (array_keys($errori) as $chiave) {
            $brevi[] = match (true) {
                $chiave === 'file' => 'il file non si legge',
                str_starts_with($chiave, 'mappa') => 'la mappa delle colonne non regge',
                $chiave === 'tipo' => 'manca il tipo delle righe',
                str_starts_with($chiave, 'esercizio') => 'manca o non torna l\'esercizio',
                $chiave === 'righe' => self::quanteRighe($resoconto['conteggi']['illeggibili']).' non si '.($resoconto['conteggi']['illeggibili'] === 1 ? 'legge' : 'leggono'),
                $chiave === 'dichiarati.righe' => 'il numero di righe dichiarato non è quello delle righe lette',
                $chiave === 'dichiarati.totale' => 'il totale dichiarato non è la somma delle righe lette',
                $chiave === 'doppione' => 'c\'è già il lotto n. '.($resoconto['doppione']['lotto']['id'] ?? '?').' dello stesso tipo e dello stesso esercizio (per sostituirlo: «sostituisci_lotto»)',
                $chiave === 'sostituisci_lotto' => 'il lotto da sostituire non va bene',
                default => $chiave,
            };
        }

        return [
            'salvato' => false,
            'messaggio' => 'Niente è stato salvato: '.implode('; ', array_values(array_unique($brevi))).'.',
            'lotto' => null,
            'resoconto' => $resoconto,
            'rifiuto' => [
                'messaggio' => 'Il lotto non è stato caricato nello storico: '.implode('; ', array_values(array_unique($brevi))).'. Niente è stato salvato.',
                'errori' => array_map(fn ($frase) => array_values((array) $frase), $errori),
            ],
        ];
    }

    /** Toglie un lotto con tutte le sue righe. Non tocca nient'altro. */
    public function elimina(StoricoLotto $lotto): int
    {
        return DB::transaction(function () use ($lotto) {
            $righe = $lotto->righe()->count();
            $lotto->delete();

            return $righe;
        });
    }

    /** Il lotto come lo leggono la pagina e un agente. Gli importi sono in centesimi, con accanto gli euro. */
    public static function descrivi(StoricoLotto $lotto): array
    {
        return [
            'id' => (int) $lotto->id,
            'tipo' => $lotto->tipo,
            'tipo_nome' => $lotto->nomeTipo(),
            'esercizio' => $lotto->esercizio_etichetta,
            'esercizio_dal' => $lotto->esercizio_dal?->format('Y-m-d'),
            'esercizio_al' => $lotto->esercizio_al?->format('Y-m-d'),
            'esercizio_id' => $lotto->esercizio_id,
            'sorgente' => $lotto->sorgente,
            'nome_file' => $lotto->nome_file,
            'righe' => (int) $lotto->numero_righe,
            'totale' => (int) $lotto->totale,
            'totale_euro' => ValoriStorico::euro((int) $lotto->totale),
            'entrate' => (int) $lotto->totale_entrate,
            'uscite' => (int) $lotto->totale_uscite,
            'dichiarati' => $lotto->dichiarati,
            'saltate' => count($lotto->saltate ?? []),
            'mappa' => $lotto->mappa,
            'caricato_il' => $lotto->created_at?->format('Y-m-d H:i'),
            'caricato_da' => $lotto->relationLoaded('autore') ? $lotto->autore?->name : null,
            'agente' => $lotto->relationLoaded('chiaveAgente') ? $lotto->chiaveAgente?->nome : null,
        ];
    }

    // --- La preparazione: lettura, valori dedotti, controlli, resoconto ----------------------------------------------

    /**
     * @return array{lettura: LetturaStorico, tipo: ?TipoRigaStorico, esercizio: array, sorgente: ?string, dichiarati: ?array,
     *               sostituisci: ?StoricoLotto, errori: array<string, string>, resoconto: array}
     */
    private function prepara(Condominio $condominio, array $dati, ?UploadedFile $file): array
    {
        $lettura = $file !== null
            ? $this->lettore->daCaricato($file, MappaStorico::da($dati['mappa'] ?? null))
            : $this->lettore->daRighe((array) ($dati['righe'] ?? []));

        /** @var array<string, string> $motivi  che cosa impedisce di salvare: chiave => frase */
        $motivi = $lettura->problemi;
        $avvisi = [];

        // Il tipo: detto da chi carica, altrimenti quello della scheda di Danea riconosciuta.
        $tipo = TipoRigaStorico::tryFrom((string) ($dati['tipo'] ?? '')) ?? TipoRigaStorico::tryFrom((string) ($lettura->modello['tipo'] ?? ''));
        if ($tipo === null && ! isset($motivi['file'])) {
            $motivi['tipo'] = 'Di che tipo sono queste righe? Indica «tipo»: '.implode(', ', array_map(fn (TipoRigaStorico $t) => $t->value.' ('.$t->etichetta().')', TipoRigaStorico::cases())).'.';
        }

        $esercizio = $this->esercizio($condominio, $dati, $lettura);
        if ($esercizio['etichetta'] === null && ! isset($motivi['file'])) {
            $motivi['esercizio'] = 'Di quale esercizio sono queste righe? Scrivi in «esercizio» il suo nome com\'era nel vecchio gestionale (per esempio «2024» o «2023/2024»).';
        }
        if ($esercizio['dal'] !== null && $esercizio['al'] !== null && $esercizio['dal'] > $esercizio['al']) {
            $motivi['esercizio_al'] = 'L\'esercizio finisce prima di cominciare: dal '.self::giorno($esercizio['dal']).' al '.self::giorno($esercizio['al']).'.';
        }

        $sorgente = filled($dati['sorgente'] ?? null) ? trim((string) $dati['sorgente']) : ($lettura->modello['sorgente'] ?? null);

        // I conti.
        $totale = 0;
        $entrate = 0;
        $uscite = 0;
        $senzaCompetenza = 0;
        $fuoriEsercizio = [];
        foreach ($lettura->righe as $riga) {
            $totale += $riga['importo'];
            // Entrate e uscite seguono il «verso» delle righe: un giroconto non è né l'una né l'altra (prima che il tipo si sappia, vale il segno).
            $verso = $tipo !== null ? $tipo->verso($riga['importo']) : ($riga['importo'] > 0 ? 'entrata' : ($riga['importo'] < 0 ? 'uscita' : null));
            $entrate += $verso === 'entrata' ? $riga['importo'] : 0;
            $uscite += $verso === 'uscita' ? $riga['importo'] : 0;
            if ($riga['data_competenza'] === null) {
                $senzaCompetenza++;
            } elseif ($esercizio['dal'] !== null && $esercizio['al'] !== null && ($riga['data_competenza'] < $esercizio['dal'] || $riga['data_competenza'] > $esercizio['al'])) {
                $fuoriEsercizio[] = ['riga' => $riga['riga_file'], 'data' => $riga['data_competenza']];
            }
        }
        $righe = count($lettura->righe);
        // Un file con la sola intestazione: non c'è niente da caricare, e non c'è niente di cui lamentarsi.
        $nessunaRiga = $righe === 0 && $lettura->illeggibili === [] && $lettura->problemi === [];
        if ($nessunaRiga) {
            $motivi = [];
        }

        // Le righe che non si leggono fermano tutto.
        if ($lettura->illeggibili !== []) {
            $numeri = array_values(array_unique(array_column($lettura->illeggibili, 'riga')));
            $motivi['righe'] = self::quanteRighe(count($numeri)).' non si '.(count($numeri) === 1 ? 'legge' : 'leggono').' (riga '.self::elencoCorto($numeri).'): il lotto non si carica finché ce n\'è anche una sola. '
                .'Correggile nel file, oppure indicale fra le righe da saltare.';
        }

        // I totali dichiarati, quando ci sono, devono tornare.
        [$dichiarati, $confronto] = $this->dichiarati($dati['dichiarati'] ?? null, $righe, $totale, $motivi);

        // Il doppione: lo stesso tipo, per lo stesso condominio ed esercizio.
        $sostituisci = null;
        if (! $nessunaRiga && filled($dati['sostituisci_lotto'] ?? null)) {
            $sostituisci = StoricoLotto::where('condominio_id', $condominio->id)->find((int) $dati['sostituisci_lotto']);
            if ($sostituisci === null) {
                $motivi['sostituisci_lotto'] = 'Il lotto n. '.(int) $dati['sostituisci_lotto'].' da sostituire non c\'è in questo condominio.';
            } elseif ($tipo !== null && $sostituisci->tipo !== $tipo->value) {
                $motivi['sostituisci_lotto'] = 'Il lotto n. '.$sostituisci->id.' è di un altro tipo ('.$sostituisci->nomeTipo().'): un lotto si sostituisce con uno dello stesso tipo. Se va tolto, eliminalo.';
            }
        }
        $gia = ! $nessunaRiga && $tipo !== null && $esercizio['etichetta'] !== null ? $this->doppione($condominio, $tipo, $esercizio['etichetta'], $sostituisci) : null;
        if ($gia !== null) {
            $motivi['doppione'] = $this->fraseDoppione($gia);
        }

        // Quello che si dice e non ferma.
        $condominioDelFile = $this->condominioDelFile($condominio, $lettura, $avvisi);
        if ($lettura->modello !== null && ! $lettura->modello['verificato']) {
            $avvisi[] = 'La disposizione di «'.$lettura->modello['nome'].'» non è ancora stata verificata su un file vero: controlla la mappa delle colonne prima di confermare.';
        }
        if ($file !== null && $lettura->mappaProposta && $lettura->modello === null && $lettura->problemi === []) {
            $avvisi[] = 'Non riconosco questo file fra quelli di Danea: la mappa delle colonne è indovinata dai nomi delle intestazioni. Controllala.';
        }
        if ($senzaCompetenza > 0) {
            $avvisi[] = self::quanteRighe($senzaCompetenza).' senza data di competenza: '.($senzaCompetenza === 1 ? 'si carica' : 'si caricano').' lo stesso. Il vecchio gestionale a video può non contarle: tienine conto se confronti il numero delle righe.';
        }
        if ($fuoriEsercizio !== []) {
            $avvisi[] = self::quanteRighe(count($fuoriEsercizio)).' con la data di competenza fuori dall\'esercizio ('.self::giorno($esercizio['dal']).' – '.self::giorno($esercizio['al']).'): riga '
                .self::elencoCorto(array_column($fuoriEsercizio, 'riga')).'.';
        }
        if ($lettura->saltate !== []) {
            $avvisi[] = self::quanteRighe(count($lettura->saltate)).' del file non '.(count($lettura->saltate) === 1 ? 'viene caricata' : 'vengono caricate').': guarda l\'elenco delle righe saltate, con il motivo di ognuna.';
        }
        $totaleDelFile = null;
        if (count($lettura->righeDiTotale) === 1) {
            $totaleDelFile = $lettura->righeDiTotale[0] + ['importo_euro' => ValoriStorico::euro($lettura->righeDiTotale[0]['importo']), 'coincide' => $lettura->righeDiTotale[0]['importo'] === $totale];
            if (! $totaleDelFile['coincide']) {
                $avvisi[] = 'La riga di totale del file (riga '.$totaleDelFile['riga'].') dice '.ValoriStorico::euroItaliano($totaleDelFile['importo']).' €, la somma delle righe lette è '.ValoriStorico::euroItaliano($totale).' €: controlla.';
            }
        }
        if ($nessunaRiga) {
            $avvisi[] = $file !== null
                ? 'Il file non ha righe di dati (solo l\'intestazione): non c\'è niente da caricare.'
                : 'Non ci sono righe da caricare.';
        }

        $collegamenti = $this->contaCollegamenti($condominio, $lettura);
        $mostra = fn (array $riga) => array_diff_key($riga, ['originali' => true]) + ['importo_euro' => ValoriStorico::euro($riga['importo']), 'verso' => $tipo?->verso($riga['importo'])];

        $resoconto = [
            'salvabile' => $motivi === [] && ! $nessunaRiga,
            'nessuna_riga' => $nessunaRiga,
            'motivi' => $motivi,
            'avvisi' => $avvisi,
            'tipo' => $tipo?->value,
            'tipo_nome' => $tipo?->etichetta(),
            'esercizio' => $esercizio,
            'sorgente' => $sorgente,
            'modello' => $lettura->modello,
            'condominio_del_file' => $condominioDelFile,
            'file' => $lettura->file,
            'mappa' => $file !== null ? $lettura->mappa->inArray() : null,
            'mappa_proposta' => $lettura->mappaProposta,
            'conteggi' => [
                'lette' => $righe,
                'saltate' => count($lettura->saltate),
                'vuote' => $lettura->vuote,
                'illeggibili' => count(array_unique(array_column($lettura->illeggibili, 'riga'))),
                'senza_data_competenza' => $senzaCompetenza,
                'fuori_esercizio' => count($fuoriEsercizio),
            ],
            'totali' => [
                'righe' => $righe,
                'totale' => $totale,
                'totale_euro' => ValoriStorico::euro($totale),
                'entrate' => $entrate,
                'entrate_euro' => ValoriStorico::euro($entrate),
                'uscite' => $uscite,
                'uscite_euro' => ValoriStorico::euro($uscite),
            ],
            'dichiarati' => $confronto,
            'totale_del_file' => $totaleDelFile,
            'saltate' => array_slice($lettura->saltate, 0, self::ELENCO_MASSIMO),
            'illeggibili' => array_slice($lettura->illeggibili, 0, self::ELENCO_MASSIMO),
            'fuori_esercizio' => array_slice($fuoriEsercizio, 0, self::ELENCO_MASSIMO),
            'colonne_non_mappate' => $lettura->colonneNonMappate,
            'prime' => array_map($mostra, array_slice($lettura->righe, 0, self::RIGHE_MOSTRATE)),
            'ultime' => $righe > self::RIGHE_MOSTRATE ? array_map($mostra, array_slice($lettura->righe, -min(self::RIGHE_MOSTRATE, $righe - self::RIGHE_MOSTRATE))) : [],
            'collegamenti' => $collegamenti,
            'doppione' => $gia !== null ? ['lotto' => self::descrivi($gia), 'frase' => $motivi['doppione']] : null,
        ];

        // Gli errori della conferma: le frasi dei motivi, e sotto «righe» una frase per ogni riga che non si legge.
        $errori = $motivi;
        if ($lettura->illeggibili !== []) {
            $errori['righe'] = array_merge([$motivi['righe']], array_map(
                fn (array $r) => 'Riga '.$r['riga'].': '.$r['motivo'].($r['valore'] !== '' ? ' («'.$r['valore'].'»)' : '').'.',
                array_slice($lettura->illeggibili, 0, 50),
            ));
        }

        return compact('lettura', 'tipo', 'esercizio', 'sorgente', 'dichiarati', 'sostituisci', 'errori', 'resoconto');
    }

    /**
     * L'esercizio del lotto: quello che dice chi carica; se non lo dice, quello scritto nella testata del file; se è
     * indicato un esercizio di Kondo, il suo nome e le sue date riempiono ciò che manca.
     *
     * Quando le date coincidono con quelle di un solo esercizio di Kondo del condominio, il lotto gli si collega da
     * solo: il collegamento è un'informazione in più, non cambia niente nei conti di quell'esercizio.
     *
     * @return array{etichetta: ?string, dal: ?string, al: ?string, esercizio_id: ?int, del_file: ?array}
     */
    private function esercizio(Condominio $condominio, array $dati, LetturaStorico $lettura): array
    {
        $diKondo = filled($dati['esercizio_id'] ?? null) ? Esercizio::where('condominio_id', $condominio->id)->find((int) $dati['esercizio_id']) : null;
        $delFile = $lettura->esercizioDelFile;
        $detto = filled($dati['esercizio'] ?? null) ? trim((string) $dati['esercizio']) : null;

        $etichetta = $detto ?? $delFile['etichetta'] ?? $diKondo?->nome;
        // Le date: quelle dette, poi quelle della testata del file (è il periodo delle sue righe, comunque si chiami
        // l'esercizio), poi quelle dell'esercizio di Kondo indicato.
        $dal = filled($dati['esercizio_dal'] ?? null) ? (string) $dati['esercizio_dal'] : ($delFile['dal'] ?? self::dataDi($diKondo?->data_inizio));
        $al = filled($dati['esercizio_al'] ?? null) ? (string) $dati['esercizio_al'] : ($delFile['al'] ?? self::dataDi($diKondo?->data_fine));

        $id = $diKondo?->id;
        if ($id === null && $dal !== null && $al !== null) {
            $stesse = Esercizio::where('condominio_id', $condominio->id)->whereDate('data_inizio', $dal)->whereDate('data_fine', $al)->limit(2)->pluck('id');
            $id = $stesse->count() === 1 ? (int) $stesse->first() : null;
        }

        return [
            'etichetta' => $etichetta !== null ? mb_substr($etichetta, 0, 100) : null,
            'dal' => $dal,
            'al' => $al,
            'esercizio_id' => $id,
            // Che cosa c'è scritto nella testata del file, per chi vuole confrontare.
            'del_file' => $delFile,
        ];
    }

    /**
     * I totali dichiarati da chi carica: `righe` (quante) e `totale` (la somma, in euro). Facoltativi tutti e due.
     *
     * @param  array<string, string>  $motivi
     * @return array{0: ?array, 1: ?array}  [quello che si salva sul lotto, il confronto per il resoconto]
     */
    private function dichiarati(mixed $dichiarati, int $righe, int $totale, array &$motivi): array
    {
        if (! is_array($dichiarati) || (ValoriStorico::vuoto($dichiarati['righe'] ?? null) && ValoriStorico::vuoto($dichiarati['totale'] ?? null))) {
            return [null, null];
        }

        $righeDette = ValoriStorico::vuoto($dichiarati['righe'] ?? null) ? null : (int) $dichiarati['righe'];
        $totaleDetto = null;
        if (! ValoriStorico::vuoto($dichiarati['totale'] ?? null)) {
            $totaleDetto = ValoriStorico::centesimi(is_string($dichiarati['totale']) && is_numeric($dichiarati['totale']) ? (float) $dichiarati['totale'] : $dichiarati['totale']);
            if ($totaleDetto === null) {
                $motivi['dichiarati.totale'] = 'Il totale dichiarato non si legge: scrivilo in euro, come 1234.56 oppure «1.234,56».';
            }
        }

        if ($righeDette !== null && $righeDette !== $righe) {
            $motivi['dichiarati.righe'] = 'Le righe dichiarate sono '.$righeDette.', quelle lette '.$righe.': non tornano. Controlla le righe saltate e quelle senza data, oppure correggi il numero dichiarato.';
        }
        if ($totaleDetto !== null && $totaleDetto !== $totale) {
            $motivi['dichiarati.totale'] = 'Il totale dichiarato è '.ValoriStorico::euroItaliano($totaleDetto).' €, la somma delle righe lette è '.ValoriStorico::euroItaliano($totale).' € (differenza '
                .ValoriStorico::euroItaliano($totale - $totaleDetto).' €): non tornano al centesimo.';
        }

        return [
            array_filter(['righe' => $righeDette, 'totale' => $totaleDetto], fn ($v) => $v !== null),
            [
                'righe' => $righeDette,
                'righe_ok' => $righeDette === null ? null : $righeDette === $righe,
                'totale' => $totaleDetto,
                'totale_euro' => $totaleDetto === null ? null : ValoriStorico::euro($totaleDetto),
                'totale_ok' => $totaleDetto === null ? null : $totaleDetto === $totale,
            ],
        ];
    }

    private function doppione(Condominio $condominio, TipoRigaStorico $tipo, string $etichetta, ?StoricoLotto $tranne): ?StoricoLotto
    {
        return StoricoLotto::where('condominio_id', $condominio->id)
            ->where('tipo', $tipo->value)
            ->where('esercizio_chiave', StoricoLotto::chiaveEsercizio($etichetta))
            ->when($tranne, fn ($q) => $q->where('id', '!=', $tranne->id))
            ->with(['autore:id,name', 'chiaveAgente:id,nome'])
            ->first();
    }

    /** La frase del rifiuto: quale lotto c'è già, e come sostituirlo. */
    private function fraseDoppione(StoricoLotto $gia): string
    {
        return 'C\'è già il lotto n. '.$gia->id.' «'.$gia->nomeTipo().' '.$gia->esercizio_etichetta.'» ('.self::quanteRighe((int) $gia->numero_righe)
            .', caricato il '.$gia->created_at?->format('d/m/Y').($gia->nome_file ? ' dal file «'.$gia->nome_file.'»' : '').'): '
            .'lo stesso tipo per lo stesso esercizio non si carica due volte. Per sostituirlo rimanda la stessa richiesta con «sostituisci_lotto»: '.$gia->id
            .' (toglie quello vecchio e mette questo, in un colpo solo); oppure eliminalo prima.';
    }

    /**
     * Il condominio scritto nella testata del file, e se sembra quello in cui si carica. Si confronta il codice
     * fiscale quando c'è da tutte e due le parti, altrimenti il nome. Un nome diverso è un avviso, non un rifiuto: lo
     * stesso condominio può essere scritto in due modi.
     *
     * @param  list<string>  $avvisi
     */
    private function condominioDelFile(Condominio $condominio, LetturaStorico $lettura, array &$avvisi): ?array
    {
        $delFile = $lettura->condominioDelFile;
        if ($delFile === null) {
            return null;
        }

        $cfFile = strtoupper(preg_replace('/\s+/', '', (string) ($delFile['codice_fiscale'] ?? '')));
        $cfQui = strtoupper(preg_replace('/\s+/', '', (string) $condominio->codice_fiscale));
        $nome = fn (string $n) => trim((string) preg_replace('/\bcondominio\b/', '', HeaderDetector::normalizza($n)));
        $nomeFile = $nome($delFile['nome']);
        $nomeQui = $nome((string) $condominio->nome);

        $corrisponde = $cfFile !== '' && $cfQui !== ''
            ? $cfFile === $cfQui
            : ($nomeFile !== '' && $nomeQui !== '' && (str_contains($nomeFile, $nomeQui) || str_contains($nomeQui, $nomeFile)));

        if (! $corrisponde) {
            $avvisi[] = 'Nella testata del file c\'è il condominio «'.$delFile['nome'].'»'.($cfFile !== '' ? ' (codice fiscale '.$cfFile.')' : '')
                .', ma stai caricando nel condominio «'.$condominio->nome.'»'.($cfQui !== '' ? ' (codice fiscale '.$cfQui.')' : '')
                .': controlla di essere nel condominio giusto. Se è lo stesso scritto in un altro modo, vai avanti.';
        }

        return $delFile + ['corrisponde' => $corrisponde];
    }

    /** Quante righe si collegherebbero a una persona, a un'unità, a un fornitore di Kondo. */
    private function contaCollegamenti(Condominio $condominio, LetturaStorico $lettura): array
    {
        $collegamenti = new CollegamentiStorico($condominio);
        $conta = ['persone' => 0, 'unita' => 0, 'fornitori' => 0];

        foreach ($lettura->righe as $riga) {
            $conta['persone'] += $collegamenti->persona($riga['anagrafica']) !== null ? 1 : 0;
            $conta['unita'] += $collegamenti->unita($riga['unita']) !== null ? 1 : 0;
            $conta['fornitori'] += $collegamenti->fornitore($riga['controparte']) !== null ? 1 : 0;
        }

        return $conta;
    }

    private static function quanteRighe(int $n): string
    {
        return $n === 1 ? '1 riga' : number_format($n, 0, ',', '.').' righe';
    }

    /** «14, 20, 31» e, se sono tante, «14, 20, 31 e altre 12». */
    private static function elencoCorto(array $numeri, int $massimo = 12): string
    {
        $numeri = array_values(array_unique($numeri));

        return implode(', ', array_slice($numeri, 0, $massimo)).(count($numeri) > $massimo ? ' e altre '.(count($numeri) - $massimo) : '');
    }

    private static function giorno(?string $data): string
    {
        return $data !== null ? date('d/m/Y', strtotime($data)) : '—';
    }

    private static function dataDi(mixed $data): ?string
    {
        if ($data === null || $data === '') {
            return null;
        }

        return $data instanceof \DateTimeInterface ? $data->format('Y-m-d') : date('Y-m-d', strtotime((string) $data));
    }
}
