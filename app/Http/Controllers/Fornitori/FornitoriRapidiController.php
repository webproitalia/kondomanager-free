<?php

namespace App\Http\Controllers\Fornitori;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fornitore\AggiornaFornitoreRapidoRequest;
use App\Http\Requests\Fornitore\CreaFornitoreRapidoRequest;
use App\Models\CategoriaFornitore;
use App\Models\Fornitore;
use App\Rules\UniqueEmailAcrossTables;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * L'elenco «rapido» dei fornitori (Web Pro Italia, 03/12/2026): i manutentori a cui si girano le segnalazioni, con i
 * loro recapiti, letti e scritti con pochi campi.
 *
 * UN REGISTRO SOLO, NEL GESTIONALE: l'elenco dei fornitori è quello di KondoManager, e l'app dei condòmini lo legge e
 * lo aggiorna da qui invece di tenerne uno suo. Tre funzioni piccole:
 *
 *  - leggere l'elenco, con i recapiti e le categorie (i mestieri);
 *  - aggiungere un fornitore con pochi campi (nome, categoria, recapiti, note): il resto della scheda prende i valori
 *    di serie del modulo completo e si completa nel gestionale. Un nome che c'è già non crea un doppione;
 *  - correggere quegli stessi campi, e solo quelli mandati. I dati fiscali, l'IBAN, le ritenute, lo stato e ogni altra
 *    cosa della scheda da qui non si toccano mai.
 *
 * Niente cancellazione da qui. Rispondono in JSON e hanno due ingressi, con lo stesso codice:
 *  - `agenti/esterni/fornitori` (routes/agenti.php): per il sistema esterno collegato, con la sua chiave di agente;
 *  - `admin/fornitori-rapidi` (routes/admin.php, nomi `admin.fornitori.rapidi.*`): per gli assistenti, che trovano le
 *    funzioni nel catalogo degli agenti (il catalogo non elenca le rotte `agenti.*`).
 *
 * Valgono i permessi dei fornitori del pannello (`FornitorePolicy`): leggere «Visualizza anagrafiche», creare «Crea
 * anagrafiche», modificare «Modifica anagrafiche».
 */
class FornitoriRapidiController extends Controller
{
    /** I soli campi che da qui si scrivono: chiave della chiamata => colonna della scheda. */
    private const CAMPI = [
        'nome'         => 'ragione_sociale',
        'categoria_id' => 'categoria_id',
        'telefono'     => 'telefono',
        'cellulare'    => 'cellulare',
        'email'        => 'email',
        'note'         => 'note',
    ];

    /** I fornitori attivi (non quelli sospesi o cessati), per nome, e tutte le categorie. */
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Fornitore::class);

        return response()->json([
            'fornitori' => Fornitore::attivi()->with('categoria:id,name')->get()
                ->sortBy(fn (Fornitore $f) => mb_strtolower((string) $f->ragione_sociale))
                ->map(fn (Fornitore $f) => $this->scheda($f))->values()->all(),
            'categorie' => CategoriaFornitore::orderBy('name')->get(['id', 'name'])
                ->map(fn (CategoriaFornitore $c) => ['id' => $c->id, 'nome' => $c->name])->all(),
        ]);
    }

    /**
     * Un fornitore nuovo con pochi campi. Se ce n'è già uno con lo stesso nome (senza badare a maiuscole e spazi doppi)
     * non se ne crea un altro: torna quello che c'è, com'è, con `gia_esistente: true`.
     */
    public function store(CreaFornitoreRapidoRequest $request): JsonResponse
    {
        Gate::authorize('create', Fornitore::class);

        $dati = $request->validated();

        if ($esistente = $this->conLoStessoNome($dati['nome'])) {
            return response()->json(['fornitore' => $this->scheda($esistente->load('categoria:id,name')), 'gia_esistente' => true]);
        }

        // Dopo il controllo del nome: rimandare lo stesso fornitore con la sua email non deve dare «email già in uso».
        validator($dati, ['email' => [new UniqueEmailAcrossTables]])->validate();

        /*
         * I campi obbligatori del modulo completo prendono i suoi valori di serie (FornitoriNew.vue): bonifico a 30 giorni.
         *
         * LA RITENUTA RESTA DA DECIDERE. Il modulo completo scrive `ritenuta_decisa_il` alla creazione, perché chi lo
         * compila ha risposto anche quando la risposta è «non soggetto» (FornitoreController::store). Da qui nessuno si
         * è pronunciato: la data resta vuota, il fornitore nasce «non soggetto» ma con la decisione ancora da prendere
         * (`Fornitore::posizioneRitenutaMaiDecisa()`), e alla prima fattura il gestionale fa la domanda. Lo stesso per
         * il regime forfetario e le provvigioni: nessuna dichiarazione, nessuna data.
         */
        $fornitore = Fornitore::create([
            'ragione_sociale'            => $dati['nome'],
            'categoria_id'               => $dati['categoria_id'] ?? null,
            'telefono'                   => $dati['telefono'] ?? null,
            'cellulare'                  => $dati['cellulare'] ?? null,
            'email'                      => $dati['email'] ?? null,
            'note'                       => $dati['note'] ?? null,
            'stato'                      => 'attivo',
            'modalita_pagamento_default' => 'bonifico',
            'giorni_scadenza'            => 30,
        ]);

        return response()->json(['fornitore' => $this->scheda($fornitore->fresh('categoria')), 'gia_esistente' => false], 201);
    }

    /** Corregge SOLO le chiavi presenti fra nome, categoria, telefono, cellulare, email e note. Il resto della scheda non si tocca. */
    public function update(AggiornaFornitoreRapidoRequest $request, Fornitore $fornitore): JsonResponse
    {
        Gate::authorize('update', $fornitore);

        $dati = $request->validated();

        if (array_key_exists('nome', $dati) && ($altro = $this->conLoStessoNome($dati['nome'], $fornitore->id))) {
            throw ValidationException::withMessages(['nome' => ['C\'è già un altro fornitore con questo nome: «'.$altro->ragione_sociale.'».']]);
        }

        $cambi = [];
        foreach (self::CAMPI as $chiave => $colonna) {
            if (array_key_exists($chiave, $dati)) {
                $cambi[$colonna] = $dati[$chiave];
            }
        }

        // Un elenco chiuso di colonne: qualunque altra chiave mandata non arriva fin qui. La decisione sulla ritenuta
        // (`ritenuta_decisa_il`) non si tocca: correggere un telefono non è pronunciarsi sulla ritenuta.
        $fornitore->forceFill($cambi)->save();

        return response()->json(['fornitore' => $this->scheda($fornitore->fresh('categoria'))]);
    }

    /** Il fornitore come si legge da qui: il nome, il mestiere, i recapiti, le note. Niente dati fiscali né bancari. */
    private function scheda(Fornitore $f): array
    {
        return [
            'id'         => $f->id,
            'nome'       => $f->ragione_sociale,
            'categoria'  => $f->categoria ? ['id' => $f->categoria->id, 'nome' => $f->categoria->name] : null,
            'telefono'   => $f->telefono ?: null,
            'cellulare'  => $f->cellulare ?: null,
            'email'      => $f->email ?: null,
            'pec'        => $f->pec ?: null,
            'note'       => $f->note ?: null,
            'stato'      => $f->stato,
            'aggiornato' => $f->updated_at?->toIso8601String(),
        ];
    }

    /** Un fornitore con lo stesso nome, senza badare a maiuscole e spazi: di qualunque stato, anche cessato. */
    private function conLoStessoNome(string $nome, ?int $tranne = null): ?Fornitore
    {
        $cercato = mb_strtolower(CreaFornitoreRapidoRequest::nomePulito($nome));
        $trovato = Fornitore::query()->when($tranne !== null, fn ($q) => $q->where('id', '!=', $tranne))
            ->get(['id', 'ragione_sociale'])
            ->first(fn (Fornitore $f) => mb_strtolower(CreaFornitoreRapidoRequest::nomePulito((string) $f->ragione_sociale)) === $cercato);

        return $trovato ? Fornitore::find($trovato->id) : null;
    }
}
