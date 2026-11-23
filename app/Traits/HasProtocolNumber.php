<?php

namespace App\Traits;

use Illuminate\Support\Facades\DB;
use App\Models\Gestionale\FatturaPassiva;

trait HasProtocolNumber
{
    protected static function bootHasProtocolNumber()
    {
        static::creating(function ($model) {
            if (empty($model->numero_protocollo)) {
                $model->numero_protocollo = static::generateProtocolNumber($model);
            }
        });
    }

    protected static function generateProtocolNumber($model): string
    {
        // FIX v1.9.1: tipo_movimento su ScritturaContabile ora ha cast Enum.
        // $model->tipo_movimento restituisce un BackedEnum, non una stringa.
        // Estraiamo il valore stringa esplicitamente per il match.
        $tipoMov = $model->tipo_movimento;
        if ($tipoMov instanceof \BackedEnum) {
            $tipoMov = $tipoMov->value;
        }
        $tipoMov = (string) ($tipoMov ?? '');

        $prefix = ($model instanceof FatturaPassiva) ? 'FTP' : match($tipoMov) {
            'incasso_rata'                => 'INC',
            'pagamento_fornitore'         => 'PAG',
            'storno_pagamento_fornitore'  => 'STO',
            'giroconto'                   => 'GIR',
            'storno_giroconto'            => 'STO',
            'rettifica'                   => 'RET',
            'fattura_acquisto'            => 'FTP',
            'regolazione_immediata'       => 'RIM',
            'storno_regolazione_immediata'=> 'STO',
            'pagamento_f24'               => 'F24',
            'storno_pagamento_f24'        => 'STO',
            // Aggiunto nella beta.45, quando l'apertura ha smesso di essere una scrittura
            // che nasceva solo dentro la creazione di una cassa. Cadeva nel `default`, cioè
            // in `SCR` — il prefisso che significa «non classificata» — mentre l'apertura è
            // un fatto classificatissimo.
            //
            // Non si è scelto `AP` per somiglianza con le quattro righe del backfill del
            // 24/07 (`AP-000011`…): quelle non sono protocolli del sistema ma stringhe
            // inventate da una migrazione, senza anno e fuori dallo schema
            // `PREFISSO-ANNO-NNNNN`. Con `AP` il generatore produrrebbe `AP-2026-00001`,
            // che accanto a `AP-000011` confonde due famiglie invece di unirle.
            'apertura'                    => 'APE',
            // 1.11.0-beta.31 (B2, S6): il rimborso del credito a chi esce. `RIM` era già della
            // regolazione immediata, quindi `RMB`: due famiglie diverse non condividono un prefisso.
            'rimborso_condomino'          => 'RMB',
            // 1.12.0-beta.5: l'incasso da terzi ha un movimento suo e un prefisso suo (in `SCR` sarebbe «non classificata»); il suo storno
            // è `STO`, come gli altri storni di scrittura.
            'incasso_diverso'             => 'ENT',
            'storno_incasso_diverso'      => 'STO',
            default                       => 'SCR',
        };

        return static::riservaNumero((int) $model->condominio_id, $prefix);
    }

    /**
     * Il numero vero, quello che si salva: preso dal contatore del condominio, uno alla volta (Web Pro Italia,
     * 23/11/2026).
     *
     * Leggere il più alto e aggiungere uno non basta: due registrazioni nello stesso istante leggono lo stesso numero, e
     * la seconda cade sulla chiave unica (condominio, protocollo) con un errore del server. Qui chi registra blocca la
     * riga del contatore (condominio, prefisso, anno), prende il numero dopo e la tiene fino alla fine della sua
     * transazione: chi arriva insieme aspetta e prende quello successivo. Se la registrazione viene annullata, torna
     * indietro anche il contatore, e il numero non si perde.
     *
     * Il contatore non è l'unica fonte: si guarda sempre anche il più alto fra scritture e fatture, così i numeri che
     * c'erano prima del contatore, o scritti a mano da una migrazione, non vengono ridati.
     */
    private static function riservaNumero(int $condominioId, string $prefix): string
    {
        $year = \App\Helpers\DateHelper::adessoUtente()->format('Y');

        // Durante un aggiornamento il codice nuovo può girare un momento prima della migrazione: si fa come prima.
        if (! static::contatoreDisponibile()) {
            return DB::transaction(fn () => static::nextNumberFor($condominioId, $prefix));
        }

        $chiave = ['condominio_id' => $condominioId, 'prefisso' => $prefix, 'anno' => (int) $year];

        return DB::transaction(function () use ($chiave, $condominioId, $prefix, $year) {
            // La riga nasce al primo numero chiesto. Si guarda prima senza blocco: creare «se non c'è» a ogni numero
            // prenderebbe sulla riga un blocco condiviso, che due registrazioni insieme non riescono poi a promuovere.
            if (! DB::table('protocolli_contatori')->where($chiave)->exists()) {
                DB::table('protocolli_contatori')->insertOrIgnore($chiave + ['ultimo' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }

            // Il blocco: la lettura con blocco vede sempre l'ultimo valore salvato, anche se la transazione era già aperta.
            $riga = DB::table('protocolli_contatori')->where($chiave)->lockForUpdate()->first();
            $numero = max((int) $riga->ultimo, static::ultimoNumeroScritto($condominioId, $prefix, $year)) + 1;

            DB::table('protocolli_contatori')->where('id', $riga->id)->update(['ultimo' => $numero, 'updated_at' => now()]);

            return sprintf('%s-%s-%05d', $prefix, $year, $numero);
        });
    }

    /** La tabella del contatore c'è? Si guarda una volta sola per richiesta. */
    private static function contatoreDisponibile(): bool
    {
        static $disponibile = null;

        return $disponibile ??= \Illuminate\Support\Facades\Schema::hasTable('protocolli_contatori');
    }

    /**
     * Anteprima non vincolante del prossimo numero, per mostrarlo in form PRIMA
     * del salvataggio (es. Regolazione immediata). Nessuna transazione/lock: è
     * solo indicativo e può scostarsi se nel frattempo viene registrato un altro
     * movimento con lo stesso prefisso — il numero vero resta quello assegnato
     * da generateProtocolNumber() al salvataggio effettivo.
     */
    public static function previewNextProtocolNumber(int $condominioId, string $prefix): string
    {
        return static::nextNumberFor($condominioId, $prefix);
    }

    private static function nextNumberFor(int $condominioId, string $prefix): string
    {
        // L'anno è quello del giorno dell'amministratore, non dell'ora UTC del server: fra le 00:00 e le 01:00 (o le 02:00) di Roma del 01/01
        // `now()` è ancora l'anno prima, e una scrittura del nuovo anno prendeva il numero di quello vecchio.
        $year = \App\Helpers\DateHelper::adessoUtente()->format('Y');

        return sprintf('%s-%s-%05d', $prefix, $year, static::ultimoNumeroScritto($condominioId, $prefix, $year) + 1);
    }

    /** Il numero più alto già scritto fra fatture e scritture del condominio, per quel prefisso e quell'anno (0 se non ce n'è). */
    private static function ultimoNumeroScritto(int $condominioId, string $prefix, string $year): int
    {
        $maxInFatture = DB::table('fatture_passive')
            ->where('condominio_id', $condominioId)
            ->where('numero_protocollo', 'like', "{$prefix}-{$year}-%")
            ->max('numero_protocollo');

        $maxInScritture = DB::table('scritture_contabili')
            ->where('condominio_id', $condominioId)
            ->where('numero_protocollo', 'like', "{$prefix}-{$year}-%")
            ->max('numero_protocollo');

        $lastProtocol = max($maxInFatture, $maxInScritture);

        $lastNumber = 0;
        if ($lastProtocol) {
            $parts = explode('-', $lastProtocol);
            $lastNumber = (int) end($parts);
        }

        return $lastNumber;
    }
}