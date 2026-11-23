<?php

namespace App\Http\Controllers\Gestionale\Storico;

use App\Enums\TipoRigaStorico;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AutenticaAgente;
use App\Http\Requests\Gestionale\Storico\CaricaStoricoRequest;
use App\Http\Resources\Condominio\CondominioResource;
use App\Models\Anagrafica;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\Fornitore;
use App\Models\Immobile;
use App\Models\Storico\StoricoLotto;
use App\Models\Storico\StoricoRiga;
use App\Services\Storico\CaricamentoStorico;
use App\Services\Storico\EsportaStorico;
use App\Services\Storico\LettoreStorico;
use App\Services\Storico\ModelliStorico;
use App\Services\Storico\ValoriStorico;
use App\Support\Agenti\DiscoInProva;
use App\Traits\HasCondomini;
use App\Traits\HasEsercizio;
use App\Traits\OrdinaElenco;
use App\Traits\PaginaElenco;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * L'archivio dello storico del condominio (Web Pro Italia, 23/11/2026): i movimenti e i versamenti del gestionale di
 * prima, da consultare. Non sono registrazioni contabili e non entrano in nessun conto.
 *
 * - `index`: i lotti caricati e le righe, con i filtri nell'indirizzo e i totali di quello che si vede.
 * - `scarica`: le stesse righe, con gli stessi filtri, in un file Excel.
 * - `anteprima` e `store`: la porta sola da cui lo storico entra. Un file con la mappa delle sue colonne, oppure poche
 *   righe già tradotte; l'anteprima legge e controlla senza salvare, la conferma salva tutto o niente. Rispondono in
 *   JSON, uguale per la pagina e per un agente AI (vedi `App\Services\Storico\CaricamentoStorico`).
 * - `destroy`: toglie un lotto con le sue righe, e nient'altro.
 *
 * I permessi sono quelli dei movimenti: chi entra nel gestionale del condominio vede lo storico, e chi non ci entra no.
 * `{lotto}` è legato al condominio dalla rotta (`scopeBindings`), e il controller lo ricontrolla.
 */
class StoricoController extends Controller
{
    use HasCondomini, HasEsercizio, OrdinaElenco, PaginaElenco;

    /** I filtri di testo esatto: parametro della pagina => colonna. */
    private const FILTRI_TESTO = ['persona' => 'anagrafica', 'unita' => 'unita', 'fornitore' => 'controparte', 'risorsa' => 'risorsa'];

    /** I filtri sui collegamenti: parametro della pagina => colonna. Arrivano dalle schede di una persona, di un'unità, di un fornitore. */
    private const FILTRI_COLLEGAMENTO = ['anagrafica_id' => 'anagrafica_id', 'immobile_id' => 'immobile_id', 'fornitore_id' => 'fornitore_id'];

    /** Quanti valori al massimo si offrono in ogni tendina dei filtri. */
    private const OPZIONI_MASSIME = 400;

    public function __construct(private readonly CaricamentoStorico $caricamento) {}

    /** Le colonne ordinabili dell'elenco delle righe. */
    public static function colonneOrdinabili(): array
    {
        return [
            'data' => 'data_competenza',
            'importo' => 'importo',
            'numero' => 'numero',
            'descrizione' => 'descrizione',
        ];
    }

    public function index(Request $request, Condominio $condominio): Response
    {
        $filtri = $this->filtri($request);
        $ordinamento = $request->validate(self::regoleOrdinamento(array_keys(self::colonneOrdinabili())) + ['per_page' => ['sometimes', 'integer']]);
        $perPagina = $this->righePerPagina($request);

        $righe = $this->righeFiltrate($condominio, $filtri)
            ->with('lotto:id,esercizio_etichetta')
            ->orderByDesc('data_competenza')->orderByDesc('id')
            ->tap(fn ($q) => $this->ordina($q, $ordinamento, self::colonneOrdinabili()))
            ->paginate($perPagina)
            ->withQueryString();

        $totali = $this->righeFiltrate($condominio, $filtri)
            ->selectRaw('COUNT(*) AS righe, COALESCE(SUM(importo), 0) AS totale, COALESCE(SUM(CASE WHEN verso = ? THEN importo ELSE 0 END), 0) AS entrate, COALESCE(SUM(CASE WHEN verso = ? THEN importo ELSE 0 END), 0) AS uscite', ['entrata', 'uscita'])
            ->first();

        $lotti = StoricoLotto::where('condominio_id', $condominio->id)
            ->with(['autore:id,name', 'chiaveAgente:id,nome'])
            ->orderByDesc('esercizio_dal')->orderBy('esercizio_etichetta')->orderBy('tipo')
            ->get();

        return Inertia::render('gestionale/storico/StoricoIndex', [
            'condominio' => $condominio,
            'condomini' => CondominioResource::collection($this->getCondomini())->resolve(),
            'esercizio' => $this->getEsercizioCorrente($condominio),
            'lotti' => $lotti->map(fn (StoricoLotto $l) => CaricamentoStorico::descrivi($l))->values(),
            'righe' => [
                'data' => $righe->getCollection()->map(fn (StoricoRiga $r) => self::riga($r))->values(),
                'meta' => ['current_page' => $righe->currentPage(), 'last_page' => $righe->lastPage(), 'per_page' => $righe->perPage(), 'total' => $righe->total()],
            ],
            'meta' => ['per_page' => $righe->perPage()],
            'totali' => [
                'righe' => (int) $totali->righe,
                'totale' => (int) $totali->totale,
                'entrate' => (int) $totali->entrate,
                'uscite' => (int) $totali->uscite,
            ],
            'filters' => $filtri,
            'sort' => $ordinamento['sort'] ?? null,
            'direction' => $ordinamento['direction'] ?? null,
            'collegato' => $this->collegato($condominio, $filtri),
            'opzioni' => [
                'tipi' => TipoRigaStorico::opzioni(),
                'esercizi' => $lotti->pluck('esercizio_etichetta')->unique()->values(),
                'persone' => $this->valoriDistinti($condominio, 'anagrafica'),
                'unita' => $this->valoriDistinti($condominio, 'unita'),
                'fornitori' => $this->valoriDistinti($condominio, 'controparte'),
                'risorse' => $this->valoriDistinti($condominio, 'risorsa'),
            ],
            // Quello che serve alla finestra del caricamento.
            'caricamento' => [
                'campi' => collect(ModelliStorico::CAMPI)->map(fn ($nome, $chiave) => ['chiave' => $chiave, 'nome' => $nome])->values(),
                'esercizi_kondo' => $condominio->esercizi()->orderByDesc('data_inizio')->get(['id', 'nome', 'data_inizio', 'data_fine'])
                    ->map(fn ($e) => ['id' => (int) $e->id, 'nome' => $e->nome])->values(),
                'massimo_righe_senza_file' => LettoreStorico::MASSIMO_RIGHE_SENZA_FILE,
            ],
            'esportazione_massima' => EsportaStorico::MASSIMO_RIGHE,
        ]);
    }

    /** Le righe che si vedono (con gli stessi filtri dell'elenco, senza la paginazione) in un file Excel. */
    public function scarica(Request $request, Condominio $condominio, EsportaStorico $esporta): BinaryFileResponse|\Illuminate\Http\Response
    {
        $filtri = $this->filtri($request);
        $righe = $this->righeFiltrate($condominio, $filtri);

        if ((clone $righe)->count() > EsportaStorico::MASSIMO_RIGHE) {
            return response('Sono più di '.number_format(EsportaStorico::MASSIMO_RIGHE, 0, ',', '.').' righe: il file sarebbe troppo grande. Restringi i filtri, per esempio un esercizio o un tipo alla volta.', 422)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $percorso = $esporta->scrivi($righe->with('lotto:id,esercizio_etichetta')->orderBy('data_competenza')->orderBy('id'));

        return response()->download($percorso, 'storico-'.Str::slug($condominio->nome).'-'.now()->format('Ymd').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** L'anteprima di un caricamento: legge il file (o le righe) con la mappa, controlla, e non salva niente. */
    public function anteprima(CaricaStoricoRequest $request, Condominio $condominio): JsonResponse
    {
        return self::json($this->caricamento->anteprima($condominio, $request->validated(), $request->file('file')));
    }

    /**
     * La conferma di un caricamento: salva il lotto con tutte le sue righe se i controlli certi passano, altrimenti
     * niente (422, con la frase che dice quale controllo e, campo per campo, le righe).
     */
    public function store(CaricaStoricoRequest $request, Condominio $condominio): JsonResponse
    {
        $chiave = $request->attributes->get(AutenticaAgente::ATTRIBUTO);
        $esito = $this->caricamento->carica($condominio, $request->validated(), $request->file('file'), $request->user(), $chiave instanceof ChiaveAgente ? $chiave : null);

        if (isset($esito['rifiuto'])) {
            return self::json(['message' => $esito['rifiuto']['messaggio'], 'errors' => $esito['rifiuto']['errori'], 'resoconto' => $esito['resoconto']], 422);
        }

        // La prova di un agente (`X-Kondo-Prova: 1`) esegue tutto e poi annulla: la risposta lo dice, al condizionale,
        // così chi la legge non crede di aver salvato.
        if ($esito['salvato'] && self::inProva()) {
            $esito['salvato'] = false;
            $esito['prova'] = true;
            $esito['lotto']['id'] = null;
            $esito['messaggio'] = 'Prova: il lotto verrebbe caricato ('.$esito['lotto']['tipo_nome'].' '.$esito['lotto']['esercizio'].', '
                .($esito['lotto']['righe'] === 1 ? '1 riga' : number_format($esito['lotto']['righe'], 0, ',', '.').' righe').', totale '.ValoriStorico::euroItaliano($esito['lotto']['totale'])
                .' €). Era una prova: non è stato salvato niente.';

            return self::json($esito);
        }

        return self::json($esito, $esito['salvato'] ? 201 : 200);
    }

    /** Toglie un lotto dello storico con tutte le sue righe. Non tocca nient'altro del condominio. */
    public function destroy(Condominio $condominio, StoricoLotto $lotto): JsonResponse
    {
        abort_unless((int) $lotto->condominio_id === (int) $condominio->id, 404);

        $nome = $lotto->nomeInFrase();
        $righe = $this->caricamento->elimina($lotto);
        $conLeRighe = $righe === 1 ? 'la sua riga' : 'le sue '.number_format($righe, 0, ',', '.').' righe';

        if (self::inProva()) {
            return self::json(['eliminato' => false, 'prova' => true, 'messaggio' => 'Prova: verrebbe eliminato dallo storico '.$nome.', con '.$conLeRighe.'. Era una prova: non è stato eliminato niente.']);
        }

        return self::json([
            'eliminato' => true,
            'messaggio' => 'Eliminato dallo storico: '.$nome.', con '.$conLeRighe.'. Nient\'altro è stato toccato; il file si può ricaricare.',
        ]);
    }

    /** La richiesta è la prova di un agente? Come in «Importa dati»: in prova i dischi sono sostituiti da `DiscoInProva`. */
    private static function inProva(): bool
    {
        return Storage::disk('local') instanceof DiscoInProva;
    }

    // --- Di supporto ---------------------------------------------------------------------------------------------

    /** I filtri dell'elenco, validati: restano nell'indirizzo e tornano alla pagina così come sono stati applicati. */
    private function filtri(Request $request): array
    {
        $validi = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tipo' => ['sometimes', 'nullable', Rule::in(TipoRigaStorico::valori())],
            'verso' => ['sometimes', 'nullable', Rule::in(['entrata', 'uscita'])],
            'esercizio' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lotto' => ['sometimes', 'nullable', 'integer'],
            'data_da' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'data_a' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'persona' => ['sometimes', 'nullable', 'string', 'max:255'],
            'unita' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fornitore' => ['sometimes', 'nullable', 'string', 'max:255'],
            'risorsa' => ['sometimes', 'nullable', 'string', 'max:255'],
            'anagrafica_id' => ['sometimes', 'nullable', 'integer'],
            'immobile_id' => ['sometimes', 'nullable', 'integer'],
            'fornitore_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        return array_filter(array_diff_key($validi, ['sort' => 1, 'direction' => 1]), fn ($v) => $v !== null && $v !== '');
    }

    /** Le righe dello storico del condominio che passano i filtri. */
    private function righeFiltrate(Condominio $condominio, array $filtri): Builder
    {
        return StoricoRiga::query()
            ->where('storico_righe.condominio_id', $condominio->id)
            ->when($filtri['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->when($filtri['verso'] ?? null, fn ($q, $v) => $q->where('verso', $v))
            ->when($filtri['lotto'] ?? null, fn ($q, $v) => $q->where('lotto_id', (int) $v))
            ->when($filtri['esercizio'] ?? null, fn ($q, $v) => $q->whereIn('lotto_id', StoricoLotto::where('condominio_id', $condominio->id)
                ->where('esercizio_chiave', StoricoLotto::chiaveEsercizio($v))->select('id')))
            // Il periodo guarda la data di competenza; una riga che non ce l'ha si cerca per la data di pagamento.
            ->when($filtri['data_da'] ?? null, fn ($q, $v) => $q->whereRaw('COALESCE(data_competenza, data_pagamento) >= ?', [$v]))
            ->when($filtri['data_a'] ?? null, fn ($q, $v) => $q->whereRaw('COALESCE(data_competenza, data_pagamento) <= ?', [$v]))
            ->when($filtri['search'] ?? null, function ($q, $v) {
                $simile = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v).'%';
                $q->where(fn ($sub) => $sub->where('descrizione', 'like', $simile)
                    ->orWhere('numero', 'like', $simile)
                    ->orWhere('anagrafica', 'like', $simile)
                    ->orWhere('unita', 'like', $simile)
                    ->orWhere('controparte', 'like', $simile)
                    ->orWhere('conto', 'like', $simile)
                    ->orWhere('documento', 'like', $simile)
                    ->orWhere('riferimento_pagamento', 'like', $simile));
            })
            ->tap(function ($q) use ($filtri) {
                foreach (self::FILTRI_TESTO as $parametro => $colonna) {
                    if (isset($filtri[$parametro])) {
                        // Nei giroconti la risorsa cercata può essere quella di partenza o quella di arrivo.
                        $colonna === 'risorsa'
                            ? $q->where(fn ($sub) => $sub->where('risorsa', $filtri[$parametro])->orWhere('risorsa_destinazione', $filtri[$parametro]))
                            : $q->where($colonna, $filtri[$parametro]);
                    }
                }
                foreach (self::FILTRI_COLLEGAMENTO as $parametro => $colonna) {
                    if (isset($filtri[$parametro])) {
                        $q->where($colonna, (int) $filtri[$parametro]);
                    }
                }
            });
    }

    /** I valori diversi di una colonna di testo nello storico del condominio, per le tendine dei filtri. */
    private function valoriDistinti(Condominio $condominio, string $colonna): array
    {
        $valori = StoricoRiga::where('condominio_id', $condominio->id)->whereNotNull($colonna)->distinct()->orderBy($colonna)->limit(self::OPZIONI_MASSIME)->pluck($colonna);

        if ($colonna === 'risorsa') {
            $valori = $valori->merge(StoricoRiga::where('condominio_id', $condominio->id)->whereNotNull('risorsa_destinazione')->distinct()->limit(self::OPZIONI_MASSIME)->pluck('risorsa_destinazione'))
                ->unique()->sort()->values();
        }

        return $valori->all();
    }

    /** Quando si arriva dalla scheda di una persona, di un'unità o di un fornitore: di chi sono le righe che si vedono. */
    private function collegato(Condominio $condominio, array $filtri): ?array
    {
        if (isset($filtri['anagrafica_id'])) {
            return ['che_cosa' => 'persona', 'parametro' => 'anagrafica_id', 'nome' => Anagrafica::whereKey((int) $filtri['anagrafica_id'])->value('nome') ?? 'Persona n. '.$filtri['anagrafica_id']];
        }
        if (isset($filtri['immobile_id'])) {
            $unita = Immobile::where('condominio_id', $condominio->id)->find((int) $filtri['immobile_id']);

            return ['che_cosa' => 'unità', 'parametro' => 'immobile_id', 'nome' => $unita?->nome ?: ($unita?->etichetta ?? 'Unità n. '.$filtri['immobile_id'])];
        }
        if (isset($filtri['fornitore_id'])) {
            return ['che_cosa' => 'fornitore', 'parametro' => 'fornitore_id', 'nome' => Fornitore::whereKey((int) $filtri['fornitore_id'])->value('ragione_sociale') ?? 'Fornitore n. '.$filtri['fornitore_id']];
        }

        return null;
    }

    /** Una riga come la leggono la pagina e un agente. `importo` è in centesimi; `originali` sono le colonne del file com'erano. */
    public static function riga(StoricoRiga $r): array
    {
        return [
            'id' => (int) $r->id,
            'lotto_id' => (int) $r->lotto_id,
            'esercizio' => $r->lotto?->esercizio_etichetta,
            'tipo' => $r->tipo,
            'tipo_nome' => TipoRigaStorico::tryFrom((string) $r->tipo)?->etichetta() ?? $r->tipo,
            'riga_file' => $r->riga_file,
            'numero' => $r->numero,
            'data_competenza' => $r->data_competenza?->format('Y-m-d'),
            'data_pagamento' => $r->data_pagamento?->format('Y-m-d'),
            'descrizione' => $r->descrizione,
            'importo' => (int) $r->importo,
            'importo_euro' => ValoriStorico::euro((int) $r->importo),
            'verso' => $r->verso,
            'conto' => $r->conto,
            'controparte' => $r->controparte,
            'unita' => $r->unita,
            'anagrafica' => $r->anagrafica,
            'risorsa' => $r->risorsa,
            'risorsa_destinazione' => $r->risorsa_destinazione,
            'documento' => $r->documento,
            'riferimento_pagamento' => $r->riferimento_pagamento,
            'anagrafica_id' => $r->anagrafica_id,
            'immobile_id' => $r->immobile_id,
            'fornitore_id' => $r->fornitore_id,
            'originali' => $r->originali,
        ];
    }

    private static function json(array $dati, int $stato = 200): JsonResponse
    {
        return response()->json($dati, $stato, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
