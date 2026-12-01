<?php

namespace App\Http\Controllers\Quaderno;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AutenticaAgente;
use App\Http\Requests\Quaderno\ScriviNotaRequest;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\QuadernoVoce;
use App\Models\User;
use App\Services\Quaderno\RegistroQuaderno;
use App\Support\Agenti\DiscoInProva;
use App\Traits\HandleFlashMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Il quaderno di lavoro dello studio (Web Pro Italia, 01/12/2026): le note lasciate alla fine di un lavoro, dagli
 * assistenti AI con la loro chiave (Claude, Maeve…) e dalle persone dalla pagina. Chi comincia un lavoro le legge e
 * riparte da lì.
 *
 * - `index`: le note dalla più recente, con i filtri per condominio e per chi; sotto la nota di un assistente i numeri
 *   del registro dalla sua nota precedente (`RegistroQuaderno`). Per un agente è la stessa lettura, in JSON.
 * - `store`: scrive una nota. A un agente risponde in JSON, alla pagina con un rimando e il messaggio.
 * - `update`: corregge una nota propria (dello stesso assistente, o della stessa persona dalla pagina).
 *
 * Permessi: quelli del pannello, come il resto del gestionale. Con una chiave di sola lettura un agente legge e basta.
 */
class QuadernoController extends Controller
{
    use HandleFlashMessages;

    public function __construct(private readonly RegistroQuaderno $registro) {}

    public function index(Request $request): Response
    {
        $filtri = array_filter($request->validate([
            'condominio' => ['sometimes', 'nullable', 'regex:/^(studio|\d+)$/'],
            'chi'        => ['sometimes', 'nullable', 'regex:/^(chiave|utente)-\d+$/'],
        ]), fn ($v) => $v !== null && $v !== '');

        $note = QuadernoVoce::query()
            ->with(['condominio:id,nome', 'chiaveAgente:id,nome', 'utente:id,name'])
            ->when($filtri['condominio'] ?? null, fn ($q, $c) => $c === 'studio'
                ? $q->whereNull('condominio_id')->whereNull('condominio_nome')
                : $q->where('condominio_id', (int) $c))
            ->when($filtri['chi'] ?? null, function ($q, $chi) {
                [$tipo, $id] = explode('-', $chi);
                $tipo === 'chiave' ? $q->where('chiave_agente_id', (int) $id) : $q->where('user_id', (int) $id)->whereNull('chiave_agente_id');
            })
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(20)->withQueryString();

        $registri = $this->registro->perNote($note->items());
        [$utente, $chiave] = [$request->user(), $this->chiave($request)];

        return Inertia::render('quaderno/QuadernoIndex', [
            'note' => [
                'data' => collect($note->items())->map(fn (QuadernoVoce $n) => self::descrivi($n, $registri[$n->id] ?? null, $utente, $chiave))->values(),
                'meta' => ['current_page' => $note->currentPage(), 'last_page' => $note->lastPage(), 'total' => $note->total()],
            ],
            'filtri' => (object) $filtri,
            'opzioni' => [
                'condomini' => Condominio::orderBy('nome')->get(['id', 'nome'])->map(fn ($c) => ['id' => (int) $c->id, 'nome' => $c->nome])->values(),
                'chi' => $this->opzioniChi(),
            ],
        ]);
    }

    public function store(ScriviNotaRequest $request): JsonResponse|RedirectResponse
    {
        $chiave = $this->chiave($request);
        $utente = $request->user();
        $dati = $request->validated();
        $condominio = filled($dati['condominio_id'] ?? null) ? Condominio::find((int) $dati['condominio_id']) : null;

        $nota = QuadernoVoce::create([
            'condominio_id'    => $condominio?->id,
            'condominio_nome'  => $condominio?->nome,
            'user_id'          => $utente->id,
            'chiave_agente_id' => $chiave?->id,
            'autore'           => Str::limit($chiave ? $chiave->nome : (string) $utente->name, 250, '…'),
            'fatto'            => self::testo($dati['fatto'] ?? null),
            'da_fare'          => self::testo($dati['da_fare'] ?? null),
            'da_sapere'        => self::testo($dati['da_sapere'] ?? null),
        ]);

        return $this->risposta($request, $nota, self::inProva() ? 'Prova: la nota verrebbe scritta nel quaderno. Era una prova: non è stato scritto niente.' : 'Nota scritta nel quaderno.', 201);
    }

    public function update(ScriviNotaRequest $request, QuadernoVoce $voce): JsonResponse|RedirectResponse
    {
        abort_unless($voce->diChi($request->user(), $this->chiave($request)), 403, 'Si corregge solo una nota propria: questa l\'ha scritta '.($voce->autore ?? 'un altro').'.');

        $dati = $request->validated();
        foreach (['fatto', 'da_fare', 'da_sapere'] as $campo) {
            if (array_key_exists($campo, $dati)) {
                $voce->{$campo} = self::testo($dati[$campo]);
            }
        }
        if (array_key_exists('condominio_id', $dati)) {
            $condominio = filled($dati['condominio_id']) ? Condominio::find((int) $dati['condominio_id']) : null;
            $voce->condominio_id = $condominio?->id;
            $voce->condominio_nome = $condominio?->nome;
        }
        $voce->save();

        return $this->risposta($request, $voce, self::inProva() ? 'Prova: la nota verrebbe corretta. Era una prova: non è stato scritto niente.' : 'Nota corretta.');
    }

    /** Una nota come la leggono la pagina e un agente. `registro`: i numeri del registro, solo per la nota di un assistente. */
    public static function descrivi(QuadernoVoce $n, ?array $registro, ?User $utente = null, ?ChiaveAgente $chiave = null): array
    {
        return [
            'id'         => (int) $n->id,
            'quando'     => $n->created_at?->toIso8601String(),
            'corretta'   => $n->updated_at && $n->created_at && $n->updated_at->gt($n->created_at) ? $n->updated_at->toIso8601String() : null,
            'chi'        => ['nome' => $n->chiaveAgente?->nome ?? $n->utente?->name ?? $n->autore, 'assistente' => $n->chiave_agente_id !== null],
            'condominio' => $n->condominio_id !== null || $n->condominio_nome !== null
                ? ['id' => $n->condominio_id, 'nome' => $n->condominio?->nome ?? $n->condominio_nome, 'eliminato' => $n->condominio_id === null]
                : null,
            'fatto'      => $n->fatto,
            'da_fare'    => $n->da_fare,
            'da_sapere'  => $n->da_sapere,
            'propria'    => $n->diChi($utente, $chiave),
            'registro'   => $registro,
        ];
    }

    // --- Di supporto ---------------------------------------------------------------------------------------------

    /** A un agente la nota in JSON; alla pagina un rimando con il messaggio. */
    private function risposta(Request $request, QuadernoVoce $nota, string $messaggio, int $stato = 200): JsonResponse|RedirectResponse
    {
        $chiave = $this->chiave($request);

        if ($chiave !== null || ! $request->header('X-Inertia')) {
            $nota->load(['condominio:id,nome', 'chiaveAgente:id,nome', 'utente:id,name']);
            $descritta = self::descrivi($nota, $this->registro->perNote([$nota])[$nota->id] ?? null, $request->user(), $chiave);
            if (self::inProva()) {
                $descritta['id'] = null;
            }

            return response()->json(['salvato' => ! self::inProva(), 'prova' => self::inProva(), 'messaggio' => $messaggio, 'nota' => $descritta],
                self::inProva() ? 200 : $stato, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return back()->with($this->flashSuccess($messaggio));
    }

    private function chiave(Request $request): ?ChiaveAgente
    {
        $chiave = $request->attributes->get(AutenticaAgente::ATTRIBUTO);

        return $chiave instanceof ChiaveAgente ? $chiave : null;
    }

    /** Chi si può scegliere nel filtro: gli assistenti e le persone che hanno scritto almeno una nota. */
    private function opzioniChi(): array
    {
        $assistenti = ChiaveAgente::whereIn('id', QuadernoVoce::whereNotNull('chiave_agente_id')->distinct()->pluck('chiave_agente_id'))->orderBy('nome')->get(['id', 'nome'])
            ->map(fn (ChiaveAgente $c) => ['valore' => 'chiave-'.$c->id, 'nome' => $c->nome, 'assistente' => true]);
        $persone = User::whereIn('id', QuadernoVoce::whereNull('chiave_agente_id')->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['valore' => 'utente-'.$u->id, 'nome' => $u->name, 'assistente' => false]);

        return $assistenti->concat($persone)->values()->all();
    }

    private static function testo(mixed $valore): ?string
    {
        $testo = trim((string) ($valore ?? ''));

        return $testo === '' ? null : $testo;
    }

    /** La richiesta è la prova di un agente (`X-Kondo-Prova: 1`)? In prova i dischi sono sostituiti da `DiscoInProva`. */
    private static function inProva(): bool
    {
        return Storage::disk('local') instanceof DiscoInProva;
    }
}
