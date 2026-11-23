<?php

namespace App\Services\Storico;

/**
 * Quello che il lettore ha trovato in un file (o in un elenco di righe) dello storico (Web Pro Italia, 23/11/2026):
 * le righe interpretate, quelle saltate con il motivo, quelle che non si leggono, e com'è fatto il file.
 * Non decide niente: i controlli e il salvataggio stanno in {@see CaricamentoStorico}.
 */
final class LetturaStorico
{
    /** @var list<array<string, mixed>> le righe interpretate: i campi comuni, `riga_file` e `originali` */
    public array $righe = [];

    /** @var list<array{riga: int, motivo: string, testo: string}> */
    public array $saltate = [];

    /** Le righe del tutto vuote: si contano e basta. */
    public int $vuote = 0;

    /** @var list<array{riga: int, campo: string, valore: string, motivo: string}> */
    public array $illeggibili = [];

    /** @var list<string> le colonne del file che la mappa non usa: restano fra gli originali di ogni riga */
    public array $colonneNonMappate = [];

    /** @var array{nome: ?string, fogli: list<array{nome: string, righe: int}>, foglio: string, riga_intestazione: ?int, colonne: list<array>}|null */
    public ?array $file = null;

    public MappaStorico $mappa;

    /** Le colonne le ha proposte Kondo dalle intestazioni (chi ha caricato non le aveva indicate). */
    public bool $mappaProposta = false;

    /** @var array{chiave: string, nome: string, tipo: string, sorgente: string, somiglianza: float}|null */
    public ?array $modello = null;

    /** @var array{etichetta: string, dal: string, al: string}|null l'esercizio scritto nella testata del file, se c'è */
    public ?array $esercizioDelFile = null;

    /** @var array{nome: string, codice_fiscale: ?string}|null il condominio scritto nella testata del file, se c'è */
    public ?array $condominioDelFile = null;

    /**
     * Quello che nella mappa o nel file non permette di leggere le righe: chiave del campo => frase.
     * (il file non si apre, il foglio non c'è, l'intestazione non si trova, una colonna indicata non esiste…)
     *
     * @var array<string, string>
     */
    public array $problemi = [];

    /** @var list<array{riga: int, importo: int}> le righe di totale trovate nel file (saltate), con il loro importo */
    public array $righeDiTotale = [];

    public function __construct()
    {
        $this->mappa = new MappaStorico;
    }
}
