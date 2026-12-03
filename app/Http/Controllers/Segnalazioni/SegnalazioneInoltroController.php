<?php

namespace App\Http\Controllers\Segnalazioni;

use App\Http\Controllers\Controller;
use App\Http\Requests\Segnalazione\InoltraSegnalazioneRequest;
use App\Models\Fornitore;
use App\Models\Segnalazione;
use App\Models\SegnalazioneInoltro;
use App\Services\Gestionale\Ricevute\EmissioneRicevute;
use App\Services\Segnalazioni\InoltriAlManutentore;
use App\Traits\HandleFlashMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Invia al manutentore» dalla scheda di una segnalazione (Web Pro Italia, 03/12/2026). Vedi `InoltriAlManutentore`.
 *
 * Un registro solo, nel gestionale: chi fa l'azione manda il messaggio al fornitore, l'altra parte (l'app dei
 * condòmini) riceve solo l'annotazione e non manda niente.
 *
 * Tre azioni, tutte con il permesso con cui si modifica la segnalazione (`SegnalazionePolicy::update`): girarla a un
 * fornitore, togliere un'annotazione sbagliata, leggere il testo proposto con i contatti del fornitore. Sono rotte del
 * pannello: gli assistenti con una chiave le chiamano come le altre, e le scritture finiscono nel registro
 * `agenti_azioni`. Dopo una scrittura si torna alla scheda della segnalazione, dove il registro degli invii si legge.
 */
class SegnalazioneInoltroController extends Controller
{
    use HandleFlashMessages;

    public function __construct(private InoltriAlManutentore $inoltri) {}

    /**
     * Il testo proposto del messaggio e, con `?fornitore_id=`, i contatti di quel fornitore: da qui partono la finestra e
     * gli assistenti. Non scrive niente.
     */
    public function proposta(Request $request, Segnalazione $segnalazione): JsonResponse
    {
        Gate::authorize('update', $segnalazione);

        $dati = $request->validate([
            'fornitore_id' => ['nullable', 'integer', Rule::exists('fornitori', 'id')],
        ], ['fornitore_id.exists' => 'Questo fornitore non c\'è nell\'elenco dei fornitori.']);

        $segnalazione->loadMissing(['condominio', 'createdBy.anagrafica']);
        $fornitore = ! empty($dati['fornitore_id']) ? Fornitore::with('categoria:id,name')->find((int) $dati['fornitore_id']) : null;
        // I recapiti di un fornitore li legge chi può aprire la sua scheda («Visualizza anagrafiche», FornitorePolicy). Chi
        // non può gira lo stesso la segnalazione: l'email parte all'indirizzo della scheda, senza mostrarglielo.
        $vedeIRecapiti = $fornitore !== null && Gate::allows('view', $fornitore);

        return response()->json([
            'oggetto'      => $this->inoltri->oggetto($segnalazione),
            'messaggio'    => $this->inoltri->proposta($segnalazione),
            // Con la posta spenta l'email non parte: la finestra lo dice prima, non dopo.
            'posta_accesa' => ! EmissioneRicevute::senzaServerPosta(),
            'fornitore'    => $fornitore ? [
                'id'          => $fornitore->id,
                'nome'        => $fornitore->ragione_sociale,
                'categoria'   => $fornitore->categoria?->name,
                'ha_email'    => filled($fornitore->email),
                'ha_telefono' => filled($fornitore->telefono) || filled($fornitore->cellulare),
                'email'       => $vedeIRecapiti ? ($fornitore->email ?: null) : null,
                'telefono'    => $vedeIRecapiti ? ($fornitore->telefono ?: null) : null,
                'cellulare'   => $vedeIRecapiti ? ($fornitore->cellulare ?: null) : null,
            ] : null,
        ]);
    }

    /** Gira la segnalazione a un fornitore: l'email dal gestionale, oppure la sola annotazione. */
    public function store(InoltraSegnalazioneRequest $request, Segnalazione $segnalazione): RedirectResponse
    {
        Gate::authorize('update', $segnalazione);

        $dati = $request->validated();
        $segnalazione->loadMissing(['condominio', 'createdBy.anagrafica']);

        $esito = $this->inoltri->inoltra(
            $segnalazione,
            Fornitore::findOrFail((int) $dati['fornitore_id']),
            (string) $dati['canale'],
            $dati['messaggio'] ?? null,
            $request->inviaEmail(),
            $request->user(),
        );

        return to_route('admin.segnalazioni.show', $segnalazione->id)->with($this->flashMessage($esito['tipo'], $esito['frase']));
    }

    /** Toglie un'annotazione sbagliata dal registro. Un'email già partita non si «ritira». */
    public function destroy(Segnalazione $segnalazione, SegnalazioneInoltro $inoltro): RedirectResponse
    {
        Gate::authorize('update', $segnalazione);

        // L'invio dell'indirizzo deve essere di questa segnalazione: i due modelli si risolvono ognuno per conto suo.
        abort_unless((int) $inoltro->segnalazione_id === (int) $segnalazione->id, 404);

        if (! $inoltro->delGestionale()) {
            return to_route('admin.segnalazioni.show', $segnalazione->id)->with($this->flashError(InoltriAlManutentore::SOLO_DALL_APP));
        }

        $this->inoltri->togli($segnalazione, $inoltro);

        return to_route('admin.segnalazioni.show', $segnalazione->id)->with($this->flashSuccess('Annotazione tolta dal registro degli invii.'));
    }
}
