<?php

namespace App\Services\Storico;

use App\Enums\TipoRigaStorico;
use App\Models\Storico\StoricoRiga;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Shared\Date as DataExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Le righe dello storico in un file Excel (Web Pro Italia, 23/11/2026): quelle che la pagina sta mostrando, con gli
 * stessi filtri. Le date sono date di Excel e gli importi numeri, così il file si ordina e si somma.
 *
 * L'importo è quello del file di origine, con il suo segno; accanto ci sono «Entrata» e «Uscita», in positivo.
 */
final class EsportaStorico
{
    /**
     * Oltre queste righe il file non si scrive: il foglio si costruisce in memoria (circa 12 MB ogni mille righe), e
     * il limite di PHP è 256 MB. Chi ne ha di più restringe i filtri (un esercizio alla volta).
     */
    public const MASSIMO_RIGHE = 10000;

    private const INTESTAZIONI = [
        'Esercizio', 'Tipo', 'Numero', 'Data competenza', 'Data pagamento', 'Descrizione', 'Importo', 'Entrata', 'Uscita', 'Conto', 'Fornitore',
        'Unità', 'Persona', 'Risorsa', 'Risorsa di arrivo', 'Documento', 'Rif. pagamento',
    ];

    /** Scrive il file in una cartella temporanea e ne restituisce il percorso: chi chiama lo manda e lo cancella. */
    public function scrivi(Builder $righe): string
    {
        $libro = new Spreadsheet;
        $foglio = $libro->getActiveSheet();
        $foglio->setTitle('Storico');
        $foglio->fromArray(self::INTESTAZIONI, null, 'A1');
        $foglio->getStyle('A1:Q1')->getFont()->setBold(true);
        $foglio->freezePane('A2');

        $n = 1;
        $righe->chunk(1000, function ($blocco) use ($foglio, &$n) {
            $dati = [];
            foreach ($blocco as $r) {
                /** @var StoricoRiga $r */
                $dati[] = [
                    $r->lotto?->esercizio_etichetta,
                    TipoRigaStorico::tryFrom((string) $r->tipo)?->etichetta() ?? $r->tipo,
                    $r->numero,
                    $r->data_competenza ? DataExcel::PHPToExcel($r->data_competenza->startOfDay()) : null,
                    $r->data_pagamento ? DataExcel::PHPToExcel($r->data_pagamento->startOfDay()) : null,
                    $r->descrizione,
                    $r->importo / 100,
                    $r->verso === 'entrata' ? $r->importo / 100 : null,
                    $r->verso === 'uscita' ? abs($r->importo) / 100 : null,
                    $r->conto,
                    $r->controparte,
                    $r->unita,
                    $r->anagrafica,
                    $r->risorsa,
                    $r->risorsa_destinazione,
                    $r->documento,
                    $r->riferimento_pagamento,
                ];
            }
            // `true` in fondo: i vuoti restano vuoti e non diventano zeri.
            $foglio->fromArray($dati, null, 'A'.($n + 1), true);
            $n += count($dati);
        });

        if ($n > 1) {
            $foglio->getStyle("D2:E{$n}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $foglio->getStyle("G2:I{$n}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            // I numeri di protocollo e i documenti sono testi, anche quando sembrano numeri.
            $foglio->getStyle("C2:C{$n}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }
        foreach (['A' => 18, 'B' => 22, 'C' => 10, 'D' => 14, 'E' => 14, 'F' => 50, 'G' => 13, 'H' => 13, 'I' => 13, 'J' => 34, 'K' => 30, 'L' => 16, 'M' => 28, 'N' => 22, 'O' => 22, 'P' => 18, 'Q' => 18] as $colonna => $larghezza) {
            $foglio->getColumnDimension($colonna)->setWidth($larghezza);
        }

        $percorso = tempnam(sys_get_temp_dir(), 'storico_');
        (new Xlsx($libro))->save($percorso);
        $libro->disconnectWorksheets();

        return $percorso;
    }
}
