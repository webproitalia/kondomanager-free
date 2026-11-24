<?php

namespace App\Observers\Gestionale;

use App\Models\Gestionale\FatturaPassiva;
use App\Services\Gestionale\CompitiPagamentoFornitore;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Il compito «Pagare» segue la fattura qualunque sia la strada che la cambia (Web Pro Italia, 24/11/2026): lo storno dal
 * pannello o dal ponte degli agenti, la modifica che porta il netto a zero, il pagamento, l'eliminazione. La regola è
 * `CompitiPagamentoFornitore::motivoChiusura()`; qui si guarda solo quando applicarla.
 *
 * Gira dentro la transazione di chi salva: se quella si annulla, si annulla anche la chiusura del compito. Non deve mai
 * far fallire un salvataggio: un errore si registra e il compito resta com'era, cioè il difetto di prima e non uno nuovo
 * (lo raccoglie `kondomanager:riallinea-compiti-pagamento`).
 */
class CompitoPagamentoFatturaObserver
{
    /** I campi che decidono se il documento chiede ancora un «Pagare». */
    private const CAMPI = ['stato_pagamento', 'netto_a_pagare', 'tipo_documento', 'dati_extra'];

    public function updated(FatturaPassiva $fattura): void
    {
        if (! $fattura->wasChanged(self::CAMPI)) {
            return;
        }

        $this->senzaRompere($fattura, fn () => app(CompitiPagamentoFornitore::class)->riallinea($fattura));
    }

    public function deleted(FatturaPassiva $fattura): void
    {
        $this->senzaRompere($fattura, fn () => app(CompitiPagamentoFornitore::class)->chiudiDellaFattura(
            (int) $fattura->id,
            CompitiPagamentoFornitore::ELIMINATA,
            CompitiPagamentoFornitore::frase(CompitiPagamentoFornitore::ELIMINATA),
        ));
    }

    private function senzaRompere(FatturaPassiva $fattura, callable $cosa): void
    {
        try {
            $cosa();
        } catch (Throwable $e) {
            Log::warning("Compito «Pagare» della fattura {$fattura->id} non riallineato: " . $e->getMessage(), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }
}
