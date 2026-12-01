<?php

namespace App\Http\Controllers\Quaderno;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AutenticaAgente;
use App\Http\Requests\Quaderno\AggiornaVoceRequest;
use App\Http\Requests\Quaderno\ApriVoceRequest;
use App\Http\Requests\Quaderno\ChiudiVoceRequest;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\QuadernoVoce;
use App\Models\User;
use App\Services\Quaderno\Quaderno;
use App\Services\Quaderno\RegistroQuaderno;
use App\Support\Agenti\DiscoInProva;
use App\Traits\HandleFlashMessages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Il quaderno di lavoro dello studio (Web Pro Italia, 01/12/2026): chi ha lavorato per ultimo nel gestionale, che cosa ha
 * fatto e da dove ripartire. Lo scrivono gli assistenti AI con la loro chiave (Claude, Maeve…) e le persone dello studio
 * dalla pagina; lo leggono tutti.
 *
 * - `index`: la pagina (per un agente, i suoi dati): le voci più recenti con i filtri, e per ognuna i numeri veri del
 *   registro delle azioni; il lavoro degli agenti fatto senza una voce; a un agente anche le voci aperte e la sua.
 * - `show`: una voce, con tutto il suo registro.
 * - `store`, `update`, `chiudi`: aprire, aggiornare e chiudere una voce. A un agente rispondono in JSON (la voce e gli
 *   avvisi); alla pagina con un rimando e il messaggio.
 *
 * Permessi: quelli del pannello, come il resto del gestionale. Con una chiave di sola lettura un agente legge e basta
 * (lo ferma `AutenticaAgente`).
 */
class QuadernoController extends Controller
{
    use HandleFlashMessages;

    /** I giorni di lavoro senza voce che si mostrano, se non si sceglie un giorno di partenza. */
    public const GIORNI_SENZA_VOCE = 7;

    /** Quante voci aperte si danno al più a un agente. */
    private const APERTE_MASSIME = 50;

    public function __construct(private readonly Quaderno $quaderno, private readonly RegistroQuaderno $registro) {}

    public function index(Request $request): Response
    {
        $filtri = $this->filtri($request);
        $perPagina = in_array((int) $request->query('per_page'), [10, 20, 50, 100], true) ? (int) $request->query('per_page') : 20;

        $voci = $this->vociFiltrate($filtri)
            ->with(['condominio:id,nome', 'utente:id,name', 'chiaveAgente:id,nome', 'sospesaDa:id,titolo'])
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate($perPagina)
            ->withQueryString();

        $chiave = $this->chiave($request);
        // Le voci aperte (in corso e in attesa) servono a un agente che riparte: tutte, anche le più vecchie, nel limite.
        $aperte = $chiave
            ? $this->vociFiltrate(array_diff_key($filtri, ['stato' => 1]))->whereIn('stato', [QuadernoVoce::IN_CORSO, QuadernoVoce::IN_ATTESA])
                ->with(['condominio:id,nome', 'utente:id,name', 'chiaveAgente:id,nome', 'sospesaDa:id,titolo'])
                ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::APERTE_MASSIME)->get()
            : collect();
        $tua = $chiave
            ? QuadernoVoce::where('chiave_agente_id', $chiave->id)->where('stato', QuadernoVoce::IN_CORSO)
                ->with(['condominio:id,nome', 'utente:id,name', 'chiaveAgente:id,nome'])->latest('id')->first()
            : null;

        $registri = $this->registro->perVoci(collect($voci->items())->merge($aperte)->push($tua)->filter()->pluck('id')->unique()->values()->all());
        $descrivi = fn (QuadernoVoce $v) => Quaderno::descrivi($v, $registri[$v->id] ?? null);

        $dal = isset($filtri['dal']) ? Carbon::parse($filtri['dal'], (string) config('app.user_timezone', 'Europe/Rome'))->startOfDay()->utc() : now()->subDays(self::GIORNI_SENZA_VOCE)->startOfDay();
        [$chiaveFiltro, $utenteFiltro] = $this->chi($filtri['chi'] ?? null);
        // Il lavoro senza voce è solo degli agenti: con il filtro su una persona, o su «persone», non c'è.
        $senzaVoce = ($utenteFiltro !== null || ($filtri['chi'] ?? null) === 'persone' || ($filtri['stato'] ?? null) !== null)
            ? []
            : $this->registro->senzaVoce($dal, isset($filtri['condominio']) && $filtri['condominio'] !== 'studio' ? (int) $filtri['condominio'] : null, $chiaveFiltro);

        $conteggi = QuadernoVoce::query()->tap(fn ($q) => $this->applicaFiltri($q, array_diff_key($filtri, ['stato' => 1])))
            ->selectRaw('stato, COUNT(*) AS n')->groupBy('stato')->pluck('n', 'stato');

        return Inertia::render('quaderno/QuadernoIndex', array_filter([
            'voci' => [
                'data' => collect($voci->items())->map($descrivi)->values(),
                'meta' => ['current_page' => $voci->currentPage(), 'last_page' => $voci->lastPage(), 'per_page' => $voci->perPage(), 'total' => $voci->total()],
            ],
            'conteggi' => collect(QuadernoVoce::STATI)->mapWithKeys(fn ($nome, $stato) => [$stato => (int) ($conteggi[$stato] ?? 0)]),
            'senza_voce' => ['dal' => $dal->toIso8601String(), 'gruppi' => $senzaVoce],
            'filtri' => (object) $filtri,
            'opzioni' => [
                'stati' => collect(QuadernoVoce::STATI)->map(fn ($nome, $valore) => ['valore' => $valore, 'nome' => $nome])->values(),
                'condomini' => Condominio::orderBy('nome')->get(['id', 'nome'])->map(fn ($c) => ['id' => (int) $c->id, 'nome' => $c->nome])->values(),
                'chi' => $this->opzioniChi(),
            ],
            // Per un agente: le voci aperte, e la sua voce in corso (con quale chiave lavora).
            'aperte' => $chiave ? $aperte->map($descrivi)->values() : null,
            'tu' => $chiave ? ['chiave' => ['id' => (int) $chiave->id, 'nome' => $chiave->nome], 'in_corso' => $tua ? $descrivi($tua) : null] : null,
        ], fn ($v) => $v !== null));
    }

    /** Una voce, con tutto il suo registro. */
    public function show(QuadernoVoce $voce): JsonResponse
    {
        $voce->load(['condominio:id,nome', 'utente:id,name', 'chiaveAgente:id,nome', 'sospesaDa:id,titolo']);

        return self::json(['voce' => Quaderno::descrivi($voce, $this->registro->perVoci([$voce->id])[$voce->id] ?? null)]);
    }

    public function store(ApriVoceRequest $request): JsonResponse|RedirectResponse
    {
        $esito = $this->quaderno->apri($request->datiVoce(), $request->user(), $this->chiave($request));
        $voce = $esito['voce'];

        $messaggio = self::inProva()
            ? 'Prova: verrebbe aperta la voce «'.$voce->titolo.'» ('.strtolower(QuadernoVoce::STATI[$voce->stato]).'). Era una prova: non è stato scritto niente.'
            : 'Aperta la voce n. '.$voce->id.' «'.$voce->titolo.'» ('.strtolower(QuadernoVoce::STATI[$voce->stato]).').';

        return $this->risposta($request, $voce, $messaggio, $esito['avvisi'], 201);
    }

    public function update(AggiornaVoceRequest $request, QuadernoVoce $voce): JsonResponse|RedirectResponse
    {
        $esito = $this->quaderno->aggiorna($voce, $request->datiVoce(), $request->user(), $this->chiave($request));
        $voce = $esito['voce'];

        $messaggio = (self::inProva() ? 'Prova: verrebbe aggiornata' : 'Aggiornata').' la voce n. '.$voce->id.' «'.$voce->titolo.'» ('.strtolower(QuadernoVoce::STATI[$voce->stato]).').'
            .(self::inProva() ? ' Era una prova: non è stato scritto niente.' : '');

        return $this->risposta($request, $voce, $messaggio, $esito['avvisi']);
    }

    public function chiudi(ChiudiVoceRequest $request, QuadernoVoce $voce): JsonResponse|RedirectResponse
    {
        $esito = $this->quaderno->chiudi($voce, $request->datiVoce(), $request->user(), $this->chiave($request));
        $voce = $esito['voce'];

        $come = $voce->stato === QuadernoVoce::FINITO ? 'chiusa come finita' : 'messa in attesa';
        $messaggio = (self::inProva() ? 'Prova: la voce n. '.$voce->id.' verrebbe '.$come : 'La voce n. '.$voce->id.' «'.$voce->titolo.'» è stata '.$come).'.'
            .(self::inProva() ? ' Era una prova: non è stato scritto niente.' : '');

        return $this->risposta($request, $voce, $messaggio, $esito['avvisi']);
    }

    // --- Di supporto ---------------------------------------------------------------------------------------------

    /**
     * A un agente la voce in JSON, con la frase e gli avvisi; alla pagina un rimando con il messaggio (gli avvisi, se ci
     * sono, nel messaggio stesso).
     */
    private function risposta(Request $request, QuadernoVoce $voce, string $messaggio, array $avvisi, int $stato = 200): JsonResponse|RedirectResponse
    {
        if ($this->chiave($request) !== null || ! $request->header('X-Inertia')) {
            $voce->load(['condominio:id,nome', 'utente:id,name', 'chiaveAgente:id,nome', 'sospesaDa:id,titolo']);

            $descritta = Quaderno::descrivi($voce, $this->registro->perVoci([$voce->id])[$voce->id] ?? null);
            // In prova una voce nuova non esiste: il suo numero non va usato.
            if (self::inProva() && $stato === 201) {
                $descritta['id'] = null;
            }

            return self::json([
                'salvato'   => ! self::inProva(),
                'prova'     => self::inProva(),
                'messaggio' => $messaggio,
                'avvisi'    => array_values($avvisi),
                'voce'      => $descritta,
            ], self::inProva() ? 200 : $stato);
        }

        $testo = trim($messaggio.' '.implode(' ', $avvisi));

        return back()->with($avvisi ? $this->flashWarning($testo) : $this->flashSuccess($testo));
    }

    /** La chiave dell'agente che chiama, se è un agente. */
    private function chiave(Request $request): ?ChiaveAgente
    {
        $chiave = $request->attributes->get(AutenticaAgente::ATTRIBUTO);

        return $chiave instanceof ChiaveAgente ? $chiave : null;
    }

    /** I filtri dell'elenco, validati: restano nell'indirizzo e tornano alla pagina così come sono stati applicati. */
    private function filtri(Request $request): array
    {
        $validi = $request->validate([
            'condominio' => ['sometimes', 'nullable', 'regex:/^(studio|\d+)$/'],
            'stato'      => ['sometimes', 'nullable', Rule::in([...array_keys(QuadernoVoce::STATI), 'aperte'])],
            'chi'        => ['sometimes', 'nullable', 'regex:/^(agenti|persone|chiave-\d+|utente-\d+)$/'],
            'search'     => ['sometimes', 'nullable', 'string', 'max:100'],
            'dal'        => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return array_filter($validi, fn ($v) => $v !== null && $v !== '');
    }

    private function vociFiltrate(array $filtri): Builder
    {
        return QuadernoVoce::query()->tap(fn ($q) => $this->applicaFiltri($q, $filtri));
    }

    private function applicaFiltri(Builder $q, array $filtri): void
    {
        $condominio = $filtri['condominio'] ?? null;
        if ($condominio === 'studio') {
            $q->whereNull('condominio_id')->whereNull('condominio_nome');
        } elseif ($condominio !== null) {
            $q->where('condominio_id', (int) $condominio);
        }

        $stato = $filtri['stato'] ?? null;
        if ($stato === 'aperte') {
            $q->whereIn('stato', [QuadernoVoce::IN_CORSO, QuadernoVoce::IN_ATTESA]);
        } elseif ($stato !== null) {
            $q->where('stato', $stato);
        }

        $chi = $filtri['chi'] ?? null;
        [$chiave, $utente] = $this->chi($chi);
        if ($chi === 'agenti') {
            $q->whereNotNull('chiave_agente_id');
        } elseif ($chi === 'persone') {
            $q->whereNull('chiave_agente_id');
        } elseif ($chiave !== null) {
            $q->where('chiave_agente_id', $chiave);
        } elseif ($utente !== null) {
            // Una persona: le voci scritte da lei dalla pagina, non quelle dei suoi agenti (che si scelgono per chiave).
            $q->where('user_id', $utente)->whereNull('chiave_agente_id');
        }

        if (isset($filtri['search'])) {
            $simile = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filtri['search']).'%';
            $q->where(fn ($sub) => $sub->where('titolo', 'like', $simile)->orWhere('fatto', 'like', $simile)
                ->orWhere('da_fare', 'like', $simile)->orWhere('da_sapere', 'like', $simile)->orWhere('condominio_nome', 'like', $simile));
        }

        if (isset($filtri['dal'])) {
            $q->where('updated_at', '>=', Carbon::parse($filtri['dal'], (string) config('app.user_timezone', 'Europe/Rome'))->startOfDay()->utc());
        }
    }

    /** `chiave-3` → [3, null]; `utente-7` → [null, 7]. */
    private function chi(?string $chi): array
    {
        if ($chi !== null && preg_match('/^(chiave|utente)-(\d+)$/', $chi, $m)) {
            return $m[1] === 'chiave' ? [(int) $m[2], null] : [null, (int) $m[2]];
        }

        return [null, null];
    }

    /** Chi si può scegliere nel filtro: le chiavi degli agenti e le persone che hanno scritto nel quaderno. */
    private function opzioniChi(): array
    {
        $chiavi = ChiaveAgente::with('user:id,name')->orderBy('nome')->get(['id', 'nome', 'user_id', 'revocata_at'])
            ->map(fn (ChiaveAgente $c) => ['valore' => 'chiave-'.$c->id, 'nome' => $c->nome, 'dettaglio' => trim(($c->user?->name ? 'chiave di '.$c->user->name : '').($c->revocata_at ? ' · revocata' : ''), ' ·'), 'agente' => true]);
        $persone = User::whereIn('id', QuadernoVoce::whereNull('chiave_agente_id')->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['valore' => 'utente-'.$u->id, 'nome' => $u->name, 'dettaglio' => null, 'agente' => false]);

        return $chiavi->concat($persone)->values()->all();
    }

    /** La richiesta è la prova di un agente (`X-Kondo-Prova: 1`)? In prova i dischi sono sostituiti da `DiscoInProva`. */
    private static function inProva(): bool
    {
        return Storage::disk('local') instanceof DiscoInProva;
    }

    private static function json(array $dati, int $stato = 200): JsonResponse
    {
        return response()->json($dati, $stato, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
