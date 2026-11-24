<?php

namespace App\Console\Commands;

use App\Helpers\MoneyHelper;
use App\Services\Gestionale\CompitiPagamentoFornitore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Chiude i compiti «Pagare» della casella rimasti aperti senza niente da pagare (Web Pro Italia, 24/11/2026): quelli
 * delle note di credito, dei documenti con un netto a zero o a credito, delle fatture stornate, già pagate o che non
 * esistono più. Le versioni di prima li creavano per ogni documento e li chiudevano solo col pagamento; da questa
 * versione non nascono più e si chiudono da soli (`CompitiPagamentoFornitore`), e questo comando sistema quelli vecchi.
 *
 * - Solo i compiti `pagamento_fornitore` aperti: gli altri tipi non si guardano.
 * - Mai cancellati: completati, con una nota che dice perché (e il motivo in `meta.chiuso_perche`).
 * - Restano aperti quelli di una fattura ancora da pagare, scaduta o no, anche pagata in parte.
 * - Rieseguibile: al secondo giro non trova niente. Gira anche da `kondomanager:aggiorna`, a ogni avvio dell'immagine.
 *
 * Con --prova dice che cosa chiuderebbe e non tocca niente.
 */
class RiallineaCompitiPagamentoCommand extends Command
{
    protected $signature = 'kondomanager:riallinea-compiti-pagamento
                            {--prova : Mostra che cosa verrebbe chiuso senza toccare niente}';

    protected $description = 'Chiude i compiti «Pagare» rimasti aperti per note di credito, fatture stornate, pagate, eliminate o con netto a zero';

    public function handle(CompitiPagamentoFornitore $compiti): int
    {
        if (! Schema::hasTable('eventi') || ! Schema::hasColumn('eventi', 'meta') || ! Schema::hasTable('fatture_passive')) {
            $this->line('Niente da fare: il database non ha ancora i compiti della casella.');

            return self::SUCCESS;
        }

        $esame = $compiti->esamina();
        $daChiudere = $esame['da_chiudere'];
        $n = count($daChiudere);

        $this->line(sprintf('Compiti «Pagare» aperti: %d; da chiudere: %d; restano aperti: %d.',
            $esame['aperti'], $n, $esame['aperti'] - $n));

        foreach (collect($daChiudere)->groupBy('motivo') as $motivo => $voci) {
            $this->line(sprintf('  Perché %s (%d):', CompitiPagamentoFornitore::frase((string) $motivo), $voci->count()));
            foreach ($voci as $voce) {
                $fattura = $voce['fattura'];
                $documento = $fattura
                    ? sprintf('documento n. %s, netto %s%s', $fattura->numero_documento, MoneyHelper::format((int) $fattura->netto_a_pagare),
                        $fattura->is_pregresso ? ', pregresso' : '')
                    : 'fattura n. ' . ($voce['compito']->meta['numero_documento'] ?? '?') . ', non più a database';
                $this->line(sprintf('    compito %d «%s» — %s', $voce['compito']->id, $voce['compito']->title, $documento));
            }
        }

        if ($esame['senza_fattura'] !== []) {
            $this->line('  Restano come sono, perché non dicono di quale fattura sono: compiti '
                . collect($esame['senza_fattura'])->pluck('id')->join(', ') . '.');
        }

        if ($this->option('prova')) {
            $this->comment('Prova: nessun compito è stato toccato.');

            return self::SUCCESS;
        }

        if ($n === 0) {
            $this->info('Niente da chiudere.');

            return self::SUCCESS;
        }

        $chiusi = $compiti->chiudiTutti($daChiudere);
        $this->info($chiusi === 1 ? 'Chiuso 1 compito, con la nota che dice perché.' : "Chiusi {$chiusi} compiti, con la nota che dice perché.");

        return self::SUCCESS;
    }
}
