<?php

namespace App\Services\Storico;

use App\Services\Import\HeaderDetector;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as DataExcel;
use Throwable;

/**
 * Come si leggono le celle di un file dello storico (Web Pro Italia, 23/11/2026): date, importi, testi.
 *
 * Le celle arrivano grezze da `SpreadsheetReader`: una data è un numero seriale di Excel (46036) oppure un testo
 * («14/01/2026»), un importo è un numero (-389.15) oppure un testo all'italiana («-1.202,84»). Qui ogni lettura ha due
 * esiti soli: il valore, oppure `null` = «non si legge». Non si indovina mai: una riga che non si legge ferma il
 * caricamento, e la persona la vede con il suo numero di riga.
 */
final class ValoriStorico
{
    /** Una cella senza niente dentro. */
    public static function vuoto(mixed $valore): bool
    {
        return $valore === null || (is_string($valore) && trim($valore) === '');
    }

    /** Una data: il seriale di Excel, oppure GG/MM/AAAA, GG-MM-AAAA, GG.MM.AAAA, AAAA-MM-GG (anche con l'ora dopo). */
    public static function data(mixed $valore): ?CarbonImmutable
    {
        if (self::vuoto($valore)) {
            return null;
        }

        if ($valore instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($valore)->startOfDay();
        }

        if (is_int($valore) || is_float($valore) || (is_string($valore) && is_numeric(trim($valore)))) {
            $seriale = (float) $valore;

            // Sotto 20000 (ottobre 1954) e sopra 80000 (anno 2119) non è una data di un condominio: è un anno scritto
            // da solo («2025»), un importo, un numero di protocollo finito nella colonna sbagliata.
            if ($seriale < 20000 || $seriale > 80000) {
                return null;
            }

            try {
                return CarbonImmutable::instance(DataExcel::excelToDateTimeObject($seriale))->startOfDay();
            } catch (Throwable) {
                return null;
            }
        }

        // «14/01/2026 00:00:00» e «2026-01-14T00:00:00»: l'ora non serve, si toglie.
        $testo = trim((string) preg_replace('/[T\s]+\d{1,2}[:.]\d{2}([:.]\d{2})?(\.\d+)?Z?$/', '', trim((string) $valore)));

        $formati = [
            '!d/m/Y' => ['d/m/Y', 'j/n/Y', 'd/n/Y', 'j/m/Y'],
            '!d-m-Y' => ['d-m-Y', 'j-n-Y', 'd-n-Y', 'j-m-Y'],
            '!d.m.Y' => ['d.m.Y', 'j.n.Y', 'd.n.Y', 'j.m.Y'],
            '!Y-m-d' => ['Y-m-d', 'Y-n-j'],
            '!Y/m/d' => ['Y/m/d', 'Y/n/j'],
            '!d/m/y' => ['d/m/y', 'j/n/y', 'd/n/y', 'j/m/y'],
        ];

        foreach ($formati as $formato => $riletture) {
            try {
                $data = CarbonImmutable::createFromFormat($formato, $testo);
            } catch (Throwable) {
                continue;
            }

            if ($data === false || $data === null) {
                continue;
            }

            // `createFromFormat` fa traboccare le date che non esistono («31/02/2026» diventa il 3 marzo): si rilegge e
            // si confronta, e se il testo non torna uguale la data non si legge.
            foreach ($riletture as $rilettura) {
                if ($data->format($rilettura) === $testo) {
                    return $data->year >= 1955 && $data->year <= 2119 ? $data : null;
                }
            }
        }

        return null;
    }

    /**
     * Un importo in centesimi. Numeri di Excel, «1.234,56», «1234.56», «1,234.56», «€ 45,00», «(45,00)», «45,00-».
     *
     * Non si legge (`null`): un testo che non è un numero, e un numero scritto con più di due decimali o con una
     * virgola seguita da tre cifre («1,234»): potrebbe essere milleduecento o uno virgola due, e fra le due letture
     * passa un fattore mille.
     */
    public static function centesimi(mixed $valore): ?int
    {
        if (self::vuoto($valore) || is_bool($valore)) {
            return null;
        }

        if (is_int($valore) || is_float($valore)) {
            return is_finite((float) $valore) ? (int) round(((float) $valore) * 100) : null;
        }

        $testo = trim((string) preg_replace('/[€\s\x{00A0}\x{202F}]|EUR/iu', '', (string) $valore));
        $negativo = false;

        if (preg_match('/^\((.+)\)$/', $testo, $m) === 1) {
            $negativo = true;
            $testo = $m[1];
        }
        if (str_ends_with($testo, '-')) {
            $negativo = true;
            $testo = rtrim($testo, '-');
        }
        if (str_starts_with($testo, '-') || str_starts_with($testo, '−')) {
            $negativo = ! $negativo;
            $testo = ltrim($testo, '-−');
        } elseif (str_starts_with($testo, '+')) {
            $testo = substr($testo, 1);
        }

        if ($testo === '' || preg_match('/^[\d.,\']+$/', $testo) !== 1) {
            return null;
        }
        $testo = str_replace("'", '', $testo);

        $punto = strrpos($testo, '.');
        $virgola = strrpos($testo, ',');

        if ($punto !== false && $virgola !== false) {
            // Tutti e due: l'ultimo è il separatore dei decimali, l'altro quello delle migliaia.
            [$migliaia, $decimali] = $virgola > $punto ? ['.', ','] : [',', '.'];
            $testo = str_replace($decimali, '.', str_replace($migliaia, '', $testo));
        } elseif ($virgola !== false) {
            if (substr_count($testo, ',') > 1) {
                return null;
            }
            $testo = str_replace(',', '.', $testo);
        } elseif ($punto !== false && preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $testo) === 1) {
            // Solo punti, a gruppi di tre: sono le migliaia all'italiana («1.234» = milleduecentotrentaquattro).
            $testo = str_replace('.', '', $testo);
        }

        if (preg_match('/^\d+(\.\d{1,2})?$/', $testo) !== 1) {
            return null;
        }

        $centesimi = (int) round(((float) $testo) * 100);

        return $negativo ? -$centesimi : $centesimi;
    }

    /** Un testo ripulito e tagliato alla lunghezza della colonna; `null` se vuoto. I numeri interi senza «.0». */
    public static function testo(mixed $valore, int $lunghezza = 255): ?string
    {
        if (self::vuoto($valore)) {
            return null;
        }

        if (is_float($valore) && floor($valore) === $valore && abs($valore) < 1e15) {
            $valore = (int) $valore;
        }
        if (is_bool($valore)) {
            $valore = $valore ? 'Sì' : 'No';
        }

        $testo = trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', (string) $valore));

        return $testo === '' ? null : mb_substr($testo, 0, $lunghezza);
    }

    /**
     * Il valore di una cella da tenere fra gli originali: com'era, salvo due ritocchi che servono a chi legge. Un
     * numero intero resta intero (220 e non 220.0), e nelle colonne che sono una data (`$eData`: perché la mappa le
     * usa come date, o perché lo dice il nome dell'intestazione) il seriale di Excel diventa la data scritta
     * («14/01/2026»): il lettore dei fogli dà i valori grezzi, e 46036 non dice niente a nessuno.
     */
    public static function originale(mixed $valore, bool $eData = false): mixed
    {
        if (self::vuoto($valore)) {
            return null;
        }

        if (is_float($valore) || is_int($valore)) {
            if ($eData && ($data = self::data($valore)) !== null) {
                return $data->format('d/m/Y');
            }

            return is_float($valore) && floor($valore) === $valore && abs($valore) < 1e15 ? (int) $valore : $valore;
        }

        return is_string($valore) ? trim($valore) : $valore;
    }

    /** L'intestazione dice che la colonna è una data («Data fattura», «Dt.compet.», «Scadenza»)? */
    public static function sembraUnaData(string $intestazione): bool
    {
        return preg_match('/^(data|dt|scadenza|scad)( |$)/', HeaderDetector::normalizza($intestazione)) === 1;
    }

    /** Centesimi in euro con il punto: 12345 → «123.45». Per le risposte lette da un agente. */
    public static function euro(int $centesimi): string
    {
        return ($centesimi < 0 ? '-' : '').intdiv(abs($centesimi), 100).'.'.str_pad((string) (abs($centesimi) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Centesimi in euro all'italiana: 12345 → «123,45». Per le frasi lette da una persona. */
    public static function euroItaliano(int $centesimi): string
    {
        return number_format($centesimi / 100, 2, ',', '.');
    }

    /** La lettera di una colonna di Excel dal suo indice (0 → A, 26 → AA). */
    public static function lettera(int $indice): string
    {
        $lettera = '';
        for ($n = $indice + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $lettera = chr(65 + ($n - 1) % 26).$lettera;
        }

        return $lettera;
    }

    /** L'indice di una colonna dalla sua lettera (A → 0, AA → 26); `null` se non è una lettera di colonna. */
    public static function indiceDaLettera(string $lettera): ?int
    {
        if (preg_match('/^[A-Z]{1,3}$/', $lettera) !== 1) {
            return null;
        }

        $indice = 0;
        foreach (str_split($lettera) as $carattere) {
            $indice = $indice * 26 + (ord($carattere) - 64);
        }

        return $indice - 1;
    }
}
