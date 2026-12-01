<?php

/**
 * Gli aiuti dei test del quaderno di lavoro (Web Pro Italia, 01/12/2026). Nessun test qui dentro. Prefisso `qua`: Pest
 * carica tutti i file nello stesso processo.
 */

use App\Models\ChiaveAgente;
use App\Models\User;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Storico/StoricoHelpers.php';

/** Una chiave di agente con il suo nome (Claude, Maeve…), e il suo testo. */
function quaChiave(User $utente, string $nome = 'Claude', bool $solaLettura = false): string
{
    [, $testo] = ChiaveAgente::genera($nome, $utente, $solaLettura);

    return $testo;
}

/**
 * Tre funzioni finte del gestionale, per dare lavoro a un agente: una scrittura che riesce, una che il gestionale rifiuta
 * con la sua frase e i campi sbagliati, e una scrittura dentro un condominio (il percorso dice quale).
 */
function quaFunzioniDiProva(): void
{
    if (Route::has('prova.quaderno.scrivi')) {
        return;
    }

    Route::middleware('web')->post('/prova-quaderno/scrivi', fn () => response()->json(['ok' => true]))->name('prova.quaderno.scrivi');
    Route::middleware('web')->post('/prova-quaderno/rifiuta', fn () => response()->json([
        'message' => 'La cassa non ha abbastanza saldo per questo pagamento.',
        'errors'  => ['cassa_id' => ['Saldo insufficiente.']],
    ], 422))->name('prova.quaderno.rifiuta');
    Route::middleware('web')->post('/admin/gestionale/{condominio}/prova-quaderno', fn () => response()->json(['ok' => true]))->name('prova.quaderno.condominio');
    Route::getRoutes()->refreshNameLookups();
}
