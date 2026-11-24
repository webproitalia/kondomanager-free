<?php

namespace App\Listeners\Gestionale;

use App\Enums\StatoPagamentoFattura;
use App\Events\Gestionale\PagamentoRegistrato;
use App\Events\Gestionale\PagamentoStornato;
use App\Models\Evento;
use App\Models\Gestionale\FatturaPassiva;
use App\Services\Gestionale\CompitiPagamentoFornitore;
use App\Services\Gestionale\InboxService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class SyncScadenziarioWithPagamento implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    /**
     * Sottoscrive la classe a più eventi.
     * Utilizzato dal sistema di event auto-discovery o event mapping manuale.
     */
    public function subscribe($events): void
    {
        $events->listen(
            PagamentoRegistrato::class,
            [SyncScadenziarioWithPagamento::class, 'handlePagamentoRegistrato']
        );

        $events->listen(
            PagamentoStornato::class,
            [SyncScadenziarioWithPagamento::class, 'handlePagamentoStornato']
        );
    }

    public function handlePagamentoRegistrato(PagamentoRegistrato $event): void
    {
        $pagamento = $event->pagamento;

        // Recuperiamo tutte le fatture toccate dal pagamento
        // La relazione fatture() attraversa la pivot fattura_scrittura
        $fatture = $pagamento->fatture()->get();

        foreach ($fatture as $fattura) {
            // Un documento che non chiede un «Pagare» (nota di credito, netto a zero o a credito, fattura stornata) non se
            // lo vede riaprire da un pagamento in parte: una nota di credito usata in parte restava «da pagare» (24/11/2026).
            if ($this->nonChiedeIlCompito($fattura)) {
                continue;
            }

            $isPagata = ($fattura->stato_pagamento === StatoPagamentoFattura::PAGATA);

            // Trova l'evento Inbox relativo a questa fattura
            $inboxEvent = Evento::where('meta->context->fattura_id', $fattura->id)
                ->where('meta->type', 'pagamento_fornitore')
                ->first();

            if ($inboxEvent) {
                $meta = $inboxEvent->meta ?? [];
                
                // Aggiorniamo lo stato di completamento in base allo stato della fattura
                $meta['is_completed'] = $isPagata;
                $meta['requires_action'] = !$isPagata;
                
                $inboxEvent->meta = $meta;
                $inboxEvent->is_completed = $isPagata;
                $inboxEvent->save();
            }
        }

        // Invalida la cache dell'Inbox Admin per far riflettere i nuovi conteggi
        InboxService::clearAdminCache();
    }

    public function handlePagamentoStornato(PagamentoStornato $event): void
    {
        $pagamento = $event->pagamento;

        // Quando storniamo, le fatture tornano 'aperta' o 'parziale'
        $fatture = $pagamento->fatture()->get();

        foreach ($fatture as $fattura) {
            // Lo storno di una compensazione riapre il compito della fattura, non quello della nota di credito che la
            // compensava: per una nota non c'è niente da pagare (24/11/2026).
            if ($this->nonChiedeIlCompito($fattura)) {
                continue;
            }

            $inboxEvent = Evento::where('meta->context->fattura_id', $fattura->id)
                ->where('meta->type', 'pagamento_fornitore')
                ->first();

            if ($inboxEvent) {
                $meta = $inboxEvent->meta ?? [];
                
                // Lo storno riapre la necessità di agire
                $meta['is_completed'] = false;
                $meta['requires_action'] = true;
                
                $inboxEvent->meta = $meta;
                $inboxEvent->is_completed = false;
                $inboxEvent->save();
            }
        }

        InboxService::clearAdminCache();
    }

    /**
     * Il documento non chiede un «Pagare» per una ragione che un pagamento non cambia: nota di credito, netto a zero o a
     * credito, fattura stornata o sparita. «Pagata» invece è proprio quello che questo listener segue, e resta a lui.
     */
    private function nonChiedeIlCompito(FatturaPassiva $fattura): bool
    {
        $motivo = CompitiPagamentoFornitore::motivoChiusura($fattura->fresh());

        return $motivo !== null && $motivo !== CompitiPagamentoFornitore::PAGATA;
    }
}
