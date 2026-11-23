<?php

namespace App\Services\Storico;

use App\Enums\TipoRigaStorico;
use App\Services\Import\HeaderDetector;

/**
 * Le mappe già pronte dell'archivio dello storico (Web Pro Italia, 23/11/2026): dalle intestazioni di un foglio
 * capiscono quale colonna è quale campo e, se il foglio è una delle schede dei Movimenti di Danea Domustudio, di che
 * tipo di righe si tratta. Così una persona senza un agente carica il file e basta.
 *
 * ## Com'è fatto un Excel dei Movimenti di Danea (misurato sui file veri, pulsante «Excel» di ogni scheda)
 *
 * Un foglio solo, «Movimenti». Riga 1 il titolo «Movimenti», uguale per tutte le schede: **il tipo si riconosce solo
 * dalle colonne**. Riga 3: il condominio con il codice fiscale e, più a destra, l'esercizio. Riga 4: l'indirizzo e il
 * periodo. Riga 6: le intestazioni. Dati dalla riga 7, date come celle data, importi come numeri, nessuna riga di totale.
 *
 * - Movimenti di gestione: Protoc. · Dt.compet. · Dt.pagam. · Dt.fattur. · Descrizione · Importo · Fornitore · Conto ·
 *   Documento · Risorsa · Rif.pag. · Imprevisto · Ripartizione · Scadenza · Note interne · Riconciliato
 * - Versamenti rate: Protoc. · Dt.compet. · Dt.pagam. · Unità · Anagrafica · Descrizione · Importo · Conto · Risorsa ·
 *   Documento · Rif.pag. · Riconciliato
 * - Giroconti: Protoc. · Data · Descrizione · Importo · Risorsa orig. · Risorsa dest. · Rif.pag. · Documento · Riconciliato
 * - Operazioni su fondi: Protoc. · Data · Importo · Fondo · Conto · Descrizione · Ripartizione
 * - Movimenti personali: ⚠️ non ancora visti su un file vero. Ci si aspetta la gestione con «Unità» e «Anagrafica».
 *
 * ## Dove si corregge
 *
 * - {@see CONCETTI}: per ogni campo comune i nomi con cui una colonna può chiamarsi (nell'Excel di Danea, a video in
 *   Danea, nella stampa «Elenco rate versate», in altri gestionali). Il confronto ignora maiuscole, accenti, punti e
 *   spazi. Quando arriva un file con un'intestazione diversa si aggiunge il nome nuovo alla sua riga, e basta.
 * - {@see SEGNI}: le colonne che fanno riconoscere la scheda senza avere un campo comune («Imprevisto», «Fondo»).
 * - {@see riconosci()}: le regole, una per scheda.
 *
 * Una mappa pronta è una proposta: chi carica la vede nell'anteprima e la può cambiare.
 */
final class ModelliStorico
{
    /** I campi che una mappa può riempire, con il nome che legge la persona. L'ordine è quello della pagina. */
    public const CAMPI = [
        'numero' => 'Numero o protocollo',
        'data_competenza' => 'Data di competenza',
        'data_pagamento' => 'Data di pagamento',
        'descrizione' => 'Descrizione',
        'importo' => 'Importo (con il segno)',
        'entrata' => 'Entrata (colonna a parte)',
        'uscita' => 'Uscita (colonna a parte)',
        'conto' => 'Conto o voce',
        'controparte' => 'Fornitore',
        'unita' => 'Unità',
        'anagrafica' => 'Persona',
        'risorsa' => 'Risorsa (cassa, banca o fondo)',
        'risorsa_destinazione' => 'Risorsa di arrivo (giroconti)',
        'documento' => 'Documento',
        'riferimento_pagamento' => 'Riferimento di pagamento',
    ];

    /**
     * Campo => i nomi di colonna che lo indicano, dal più preciso al più generico (vince il primo trovato).
     * Scritti già «normalizzati» (minuscolo, senza accenti né punti): vedi `HeaderDetector::normalizza()`.
     * In ogni riga vengono prima i nomi dell'Excel di Danea, poi quelli che Danea mostra a video, poi gli altri.
     */
    private const CONCETTI = [
        'numero' => ['protoc', 'prot', 'numero protocollo', 'n protocollo', 'nr protocollo', 'num protocollo', 'protocollo', 'numero', 'num', 'nr', 'n'],
        'data_competenza' => ['dt compet', 'data comp', 'data competenza', 'data di competenza', 'competenza', 'data operazione', 'data registrazione', 'data movimento', 'data'],
        'data_pagamento' => ['dt pagam', 'data pag', 'data pagamento', 'data di pagamento', 'data valuta', 'data versamento', 'data incasso'],
        'descrizione' => ['descrizione', 'descr', 'causale', 'descrizione movimento', 'oggetto'],
        'importo' => ['importo', 'importo eur', 'importo euro', 'ammontare'],
        'entrata' => ['entrate', 'entrata', 'accrediti', 'accredito', 'incassi'],
        'uscita' => ['uscite', 'uscita', 'addebiti', 'addebito', 'spese'],
        'conto' => ['conto', 'conti', 'conto voce', 'voce di spesa', 'voce', 'conti voci'],
        'controparte' => ['fornitore', 'fornitori', 'controparte', 'beneficiario', 'ragione sociale'],
        // «unit»: negli Excel veri gli accenti a volte arrivano già rovinati («Unit?»), e il punto interrogativo si toglie nel confronto.
        'unita' => ['unita', 'unit', 'unita immobiliare', 'unita immobiliari', 'immobile'],
        'anagrafica' => ['anagrafica', 'anagrafiche', 'condomino', 'nominativo', 'persona', 'intestatario', 'versante'],
        'risorsa_destinazione' => ['risorsa dest', 'risorsa destinazione', 'risorsa di destinazione', 'risorsa arrivo'],
        'risorsa' => ['risorsa orig', 'risorsa origine', 'risorsa di origine', 'risorsa', 'fondo', 'cassa banca', 'cassa', 'banca', 'conto corrente'],
        'documento' => ['documento', 'numero documento', 'n documento', 'doc'],
        'riferimento_pagamento' => ['rif pag', 'rif pagamento', 'riferimento pagamento', 'riferimento di pagamento', 'riferimento', 'rif'],
    ];

    /** Le colonne che fanno riconoscere una scheda di Danea: segno => i nomi con cui può comparire. */
    private const SEGNI = [
        'fornitore' => ['fornitore'],
        'imprevisto' => ['imprevisto', 'movimento imprevisto'],
        'unita' => ['unita', 'unit'],
        'anagrafica' => ['anagrafica'],
        'risorsa_orig' => ['risorsa orig', 'risorsa origine'],
        'risorsa_dest' => ['risorsa dest', 'risorsa destinazione'],
        'fondo' => ['fondo'],
        'data_pagamento' => ['dt pagam', 'data pag', 'data pagamento'],
    ];

    /** Le altre colonne di Danea: non hanno un campo comune, restano fra gli originali; servono a trovare l'intestazione. */
    private const ALTRE = ['dt fattur', 'data fattura', 'imprevisto', 'movimento imprevisto', 'ripartizione', 'scadenza', 'data scadenza', 'note interne', 'riconciliato', 'movimento riconciliato'];

    public const SORGENTE_DANEA = 'Danea Domustudio';

    /** I modelli di Danea: il nome, il tipo di righe, e se la disposizione è stata verificata su un file vero. */
    private const MODELLI = [
        'danea.movimenti_gestione' => ['nome' => 'Danea Domustudio: Movimenti di gestione', 'tipo' => TipoRigaStorico::MOVIMENTO_GESTIONE, 'verificato' => true],
        'danea.movimenti_personali' => ['nome' => 'Danea Domustudio: Movimenti personali', 'tipo' => TipoRigaStorico::MOVIMENTO_PERSONALE, 'verificato' => false],
        'danea.versamenti_rate' => ['nome' => 'Danea Domustudio: Versamenti rate', 'tipo' => TipoRigaStorico::VERSAMENTO_RATA, 'verificato' => true],
        'danea.giroconti' => ['nome' => 'Danea Domustudio: Giroconti', 'tipo' => TipoRigaStorico::GIROCONTO, 'verificato' => true],
        'danea.operazioni_fondi' => ['nome' => 'Danea Domustudio: Operazioni su fondi', 'tipo' => TipoRigaStorico::OPERAZIONE_FONDO, 'verificato' => true],
        'danea.stampa_rate_versate' => ['nome' => 'Danea Domustudio: stampa «Elenco rate versate»', 'tipo' => TipoRigaStorico::VERSAMENTO_RATA, 'verificato' => true],
    ];

    /** Tutti i nomi di colonna conosciuti: servono a trovare la riga delle intestazioni. */
    public static function etichetteNote(): array
    {
        return array_values(array_unique(array_merge(self::ALTRE, ...array_values(self::CONCETTI))));
    }

    /**
     * La mappa proposta per una riga di intestazioni: campo => nome della colonna (com'è scritto nel file).
     *
     * @param  list<string>  $intestazioni  i nomi delle colonne, nell'ordine del foglio (vuoto = colonna senza nome)
     * @return array<string, string>
     */
    public static function proponi(array $intestazioni): array
    {
        $proposta = [];
        $usate = [];

        foreach (self::CONCETTI as $campo => $nomi) {
            foreach ($nomi as $nome) {
                foreach ($intestazioni as $indice => $intestazione) {
                    if (! isset($usate[$indice]) && self::uguali((string) $intestazione, $nome)) {
                        $proposta[$campo] = trim((string) $intestazione);
                        $usate[$indice] = true;

                        continue 3;
                    }
                }
            }
        }

        // Importo con il segno oppure entrata e uscita: se c'è la colonna dell'importo le altre due non servono.
        if (isset($proposta['importo'])) {
            unset($proposta['entrata'], $proposta['uscita']);
        }

        // Nell'ordine dei campi della pagina.
        $ordinata = [];
        foreach (array_keys(self::CAMPI) as $campo) {
            if (isset($proposta[$campo])) {
                $ordinata[$campo] = $proposta[$campo];
            }
        }

        return $ordinata;
    }

    /**
     * Di quale scheda di Danea è il foglio, dalle sue colonne. `null` se non è di nessuna: il tipo lo dice chi carica.
     *
     * Le regole (il titolo in riga 1 è «Movimenti» per tutte le schede, quindi contano solo le colonne):
     * «Risorsa orig.» e «Risorsa dest.» → giroconti; «Fondo» → operazioni su fondi; «Unità», «Anagrafica» e
     * «Fornitore» → movimenti personali; «Unità» e «Anagrafica» senza «Fornitore» → versamenti rate; «Fornitore» e
     * «Imprevisto» → movimenti di gestione; «Anagrafica» e la data di pagamento, senza «Unità» né «Fornitore» → la
     * stampa «Elenco rate versate».
     *
     * @param  list<string>  $intestazioni
     * @return array{chiave: string, nome: string, tipo: string, sorgente: string, verificato: bool}|null
     */
    public static function riconosci(array $intestazioni): ?array
    {
        $ha = [];
        foreach (self::SEGNI as $segno => $nomi) {
            $ha[$segno] = false;
            foreach ($intestazioni as $intestazione) {
                foreach ($nomi as $nome) {
                    if (self::uguali((string) $intestazione, $nome)) {
                        $ha[$segno] = true;

                        continue 3;
                    }
                }
            }
        }

        // Senza la colonna dell'importo non è un elenco di movimenti.
        if (! isset(self::proponi($intestazioni)['importo'])) {
            return null;
        }

        $chiave = match (true) {
            $ha['risorsa_orig'] && $ha['risorsa_dest'] => 'danea.giroconti',
            $ha['fondo'] => 'danea.operazioni_fondi',
            $ha['unita'] && $ha['anagrafica'] && $ha['fornitore'] => 'danea.movimenti_personali',
            $ha['unita'] && $ha['anagrafica'] => 'danea.versamenti_rate',
            $ha['fornitore'] && $ha['imprevisto'] => 'danea.movimenti_gestione',
            $ha['anagrafica'] && $ha['data_pagamento'] && ! $ha['fornitore'] => 'danea.stampa_rate_versate',
            default => null,
        };

        if ($chiave === null) {
            return null;
        }

        return [
            'chiave' => $chiave,
            'nome' => self::MODELLI[$chiave]['nome'],
            'tipo' => self::MODELLI[$chiave]['tipo']->value,
            'sorgente' => self::SORGENTE_DANEA,
            'verificato' => self::MODELLI[$chiave]['verificato'],
        ];
    }

    /** Due nomi di colonna sono lo stesso nome? Senza maiuscole, accenti, punti; e anche senza gli spazi («Rif.pag.» = «rif pag»). */
    public static function uguali(string $a, string $b): bool
    {
        $a = HeaderDetector::normalizza($a);
        $b = HeaderDetector::normalizza($b);

        return $a !== '' && ($a === $b || str_replace(' ', '', $a) === str_replace(' ', '', $b));
    }
}
