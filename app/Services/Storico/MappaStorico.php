<?php

namespace App\Services\Storico;

/**
 * La mappa delle colonne di un file dello storico (Web Pro Italia, 23/11/2026): dice a Kondo dove guardare.
 *
 * - `foglio`: il nome del foglio, o la sua posizione fra i fogli con dei dati (1 = il primo). Vuoto: lo sceglie Kondo.
 * - `riga_intestazione`: la riga con i nomi delle colonne, contata come in Excel (1 = la prima). Vuoto: la cerca
 *   Kondo. 0: il file non ha intestazioni, e le colonne si indicano con la lettera.
 * - `colonne`: campo => colonna. La colonna si indica con il suo nome nell'intestazione («Data competenza») o con la
 *   lettera di Excel («C»). Vuoto: le propone Kondo dalle intestazioni.
 * - `prima_riga`, `ultima_riga`: dove cominciano e finiscono i dati (di solito non servono).
 * - `salta`: le righe da non caricare: `righe` (i numeri di riga), `se_contiene` (testi: una riga che ne contiene
 *   uno si salta), `senza_importo` (le righe senza importo si saltano invece di fermare il caricamento).
 *
 * È un oggetto che non cambia: il lettore ne restituisce una copia completata con quello che ha trovato, ed è quella
 * che resta scritta sul lotto.
 */
final class MappaStorico
{
    /**
     * @param  array<string, string>  $colonne
     * @param  list<int>  $saltaRighe
     * @param  list<string>  $saltaSeContiene
     */
    public function __construct(
        public readonly ?string $foglio = null,
        public readonly ?int $rigaIntestazione = null,
        public readonly array $colonne = [],
        public readonly ?int $primaRiga = null,
        public readonly ?int $ultimaRiga = null,
        public readonly array $saltaRighe = [],
        public readonly array $saltaSeContiene = [],
        public readonly bool $saltaSenzaImporto = false,
    ) {}

    /** Dalla richiesta (già validata). I campi sconosciuti e le colonne vuote si ignorano. */
    public static function da(?array $m): self
    {
        $m ??= [];
        $salta = is_array($m['salta'] ?? null) ? $m['salta'] : [];

        $colonne = [];
        foreach (is_array($m['colonne'] ?? null) ? $m['colonne'] : [] as $campo => $riferimento) {
            if (isset(ModelliStorico::CAMPI[$campo]) && is_scalar($riferimento) && trim((string) $riferimento) !== '') {
                $colonne[$campo] = trim((string) $riferimento);
            }
        }

        $intero = fn ($v) => $v === null || $v === '' ? null : (int) $v;

        return new self(
            foglio: isset($m['foglio']) && trim((string) $m['foglio']) !== '' ? trim((string) $m['foglio']) : null,
            rigaIntestazione: $intero($m['riga_intestazione'] ?? null),
            colonne: $colonne,
            primaRiga: $intero($m['prima_riga'] ?? null),
            ultimaRiga: $intero($m['ultima_riga'] ?? null),
            saltaRighe: array_values(array_unique(array_map('intval', array_filter((array) ($salta['righe'] ?? []), fn ($v) => is_numeric($v))))),
            saltaSeContiene: array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) ($salta['se_contiene'] ?? [])), fn ($v) => $v !== '')),
            saltaSenzaImporto: filter_var($salta['senza_importo'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /** Una copia con il foglio, la riga dell'intestazione e le colonne che il lettore ha trovato. */
    public function completata(?string $foglio, ?int $rigaIntestazione, array $colonne, ?int $primaRiga): self
    {
        return new self($foglio, $rigaIntestazione, $colonne, $primaRiga, $this->ultimaRiga, $this->saltaRighe, $this->saltaSeContiene, $this->saltaSenzaImporto);
    }

    /** La forma che viaggia: nelle risposte, e sul lotto salvato. Si può rimandare così com'è. */
    public function inArray(): array
    {
        return array_filter([
            'foglio' => $this->foglio,
            'riga_intestazione' => $this->rigaIntestazione,
            'prima_riga' => $this->primaRiga,
            'ultima_riga' => $this->ultimaRiga,
            'colonne' => $this->colonne,
            'salta' => array_filter([
                'righe' => $this->saltaRighe,
                'se_contiene' => $this->saltaSeContiene,
                'senza_importo' => $this->saltaSenzaImporto ?: null,
            ], fn ($v) => $v !== null && $v !== []),
        ], fn ($v) => $v !== null && $v !== []);
    }
}
