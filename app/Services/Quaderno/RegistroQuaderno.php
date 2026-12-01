<?php

namespace App\Services\Quaderno;

use App\Models\AzioneAgente;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Il «fatto» che il gestionale scrive da solo (Web Pro Italia, 01/12/2026): i numeri veri del registro delle azioni degli
 * agenti (`agenti_azioni`), per una voce del quaderno e per il lavoro fatto senza una voce.
 *
 * Ogni azione registrata di una chiave porta la voce che la chiave aveva in corso (`agenti_azioni.quaderno_voce_id`,
 * scritto da `AutenticaAgente::registra`). Qui si contano: per funzione, le scritture riuscite, quelle rifiutate e le
 * prove (`X-Kondo-Prova`); i rifiuti con la loro frase, quante volte e l'ultima; i condomìni toccati (letti dal percorso).
 * Le azioni sul quaderno stesso non si contano: scrivere la voce non è il lavoro.
 *
 * Il registro non conserva mai i dati mandati: qui arrivano solo funzione, esito e, per i rifiuti, la frase e i nomi dei
 * campi sbagliati.
 */
class RegistroQuaderno
{
    /** Quante righe del registro si leggono al più in una volta: oltre, il riassunto lo dice. */
    public const RIGHE_MASSIME = 5000;

    /**
     * Le funzioni che sono una POST ma non scrivono niente: guardano che cosa succederebbe (chi riceverebbe una lettera,
     * che cosa entrerebbe nello storico, che cosa dice una fattura XML). Non sono scritture: non si contano fra le riuscite;
     * i loro rifiuti sì. Lo stesso elenco lo tiene il server MCP (`POST_DI_SOLA_LETTURA`).
     */
    private const POST_CHE_NON_SCRIVONO = '/(?:^|\.)(?:[a-z-]*anteprima|ordine|importa-xml)$|\.modelli\.prova$/';

    /** Quanti rifiuti diversi si elencano al più per voce. */
    private const RIFIUTI_MASSIMI = 12;

    /**
     * Il riassunto del registro per ognuna delle voci (solo quelle che hanno righe).
     *
     * @param  list<int>  $voci
     * @return array<int, array>
     */
    public function perVoci(array $voci): array
    {
        if ($voci === [] || ! $this->registroCollegato()) {
            return [];
        }

        $righe = $this->senzaQuaderno(AzioneAgente::query()->whereIn('quaderno_voce_id', $voci))
            ->latest('id')->limit(self::RIGHE_MASSIME)
            ->get(['id', 'quaderno_voce_id', 'metodo', 'rotta', 'percorso', 'stato', 'prova', 'motivo', 'campi', 'created_at']);

        $nomi = $this->nomiCondomini($righe);
        $tagliato = $righe->count() >= self::RIGHE_MASSIME;

        return $righe->groupBy('quaderno_voce_id')
            ->map(fn (Collection $sue) => $this->riassunto($sue, $nomi) + ($tagliato ? ['parziale' => true] : []))
            ->all();
    }

    /**
     * Il lavoro degli agenti fatto senza una voce in corso, dal giorno `$dal`: per chiave e per giorno, con gli stessi
     * numeri di una voce. È quello che una conversazione ha fatto senza scriverlo nel quaderno.
     *
     * @return list<array>
     */
    public function senzaVoce(Carbon $dal, ?int $condominio = null, ?int $chiave = null): array
    {
        if (! $this->registroCollegato()) {
            return [];
        }

        $righe = $this->senzaQuaderno(AzioneAgente::query()->whereNull('quaderno_voce_id'))
            ->where('created_at', '>=', $dal)
            ->when($chiave, fn ($q, $id) => $q->where('chiave_id', $id))
            ->when($condominio, fn ($q, $id) => $q->where(fn ($sub) => $sub->where('percorso', '/admin/gestionale/'.$id)->orWhere('percorso', 'like', '/admin/gestionale/'.$id.'/%')))
            ->latest('id')->limit(self::RIGHE_MASSIME)
            ->get(['id', 'chiave_id', 'metodo', 'rotta', 'percorso', 'stato', 'prova', 'motivo', 'campi', 'created_at']);

        if ($righe->isEmpty()) {
            return [];
        }

        $chiavi = ChiaveAgente::with('user:id,name')->whereIn('id', $righe->pluck('chiave_id')->unique())->get()->keyBy('id');
        $nomi = $this->nomiCondomini($righe);
        $fuso = (string) config('app.user_timezone', 'Europe/Rome');
        $tagliato = $righe->count() >= self::RIGHE_MASSIME;

        return $righe
            ->groupBy(fn (AzioneAgente $r) => $r->chiave_id.'|'.$r->created_at?->copy()->timezone($fuso)->toDateString())
            ->map(function (Collection $sue, string $gruppo) use ($chiavi, $nomi, $tagliato) {
                [$id, $giorno] = explode('|', $gruppo, 2);
                $c = $chiavi->get((int) $id);

                return [
                    'chiave' => ['id' => (int) $id, 'nome' => $c?->nome, 'utente' => $c?->user?->name],
                    'giorno' => $giorno,
                ] + $this->riassunto($sue, $nomi) + ($tagliato ? ['parziale' => true] : []);
            })
            // Solo dove c'è lavoro: una giornata di sole letture rifiutate non è un lavoro da raccontare, ma un rifiuto sì.
            ->filter(fn (array $g) => $g['scritture'] + $g['rifiutate'] + $g['prove'] > 0)
            ->sortByDesc('ultima')
            ->values()
            ->all();
    }

    /** I numeri di un gruppo di righe del registro. */
    public function riassunto(Collection $righe, array $nomiCondomini = []): array
    {
        $funzioni = [];
        $rifiuti = [];
        $condomini = [];

        foreach ($righe->sortBy('id') as $r) {
            $chiave = $r->rotta ?: $r->metodo.' '.$r->percorso;
            $f = $funzioni[$chiave] ??= ['rotta' => $r->rotta, 'nome' => self::nomeFunzione($r->rotta, $r->metodo, $r->percorso), 'metodo' => $r->metodo, 'riuscite' => 0, 'rifiutate' => 0, 'prove' => 0];

            if ($r->stato >= 400) {
                $f['rifiutate']++;
                $frase = $r->motivo ?: 'Rifiutata ('.$r->stato.')';
                $k = $chiave.'|'.$r->stato.'|'.$frase;
                $rifiuti[$k] ??= ['rotta' => $r->rotta, 'nome' => $f['nome'], 'stato' => (int) $r->stato, 'motivo' => $frase, 'campi' => $r->campi, 'volte' => 0, 'ultima' => null];
                $rifiuti[$k]['volte']++;
                $rifiuti[$k]['ultima'] = $r->created_at?->toIso8601String();
            } elseif ($r->prova) {
                $f['prove']++;
            } elseif ($r->metodo !== 'GET' && ! preg_match(self::POST_CHE_NON_SCRIVONO, (string) $r->rotta)) {
                $f['riuscite']++;
            }
            $funzioni[$chiave] = $f;

            if (preg_match('#^/admin/gestionale/(\d+)(?:/|$)#', (string) $r->percorso, $m)) {
                $condomini[(int) $m[1]] = true;
            }
        }

        $funzioni = collect($funzioni)->sortByDesc(fn ($f) => $f['riuscite'] * 1000 + $f['rifiutate'] * 10 + $f['prove'])->values();

        return [
            'scritture' => $funzioni->sum('riuscite'),
            'rifiutate' => $funzioni->sum('rifiutate'),
            'prove'     => $funzioni->sum('prove'),
            'funzioni'  => $funzioni->all(),
            'rifiuti'   => collect($rifiuti)->sortByDesc('ultima')->take(self::RIFIUTI_MASSIMI)->values()->all(),
            'rifiuti_diversi' => count($rifiuti),
            'condomini' => collect(array_keys($condomini))->map(fn ($id) => ['id' => $id, 'nome' => $nomiCondomini[$id] ?? null])->values()->all(),
            'prima'     => $righe->min('created_at')?->toIso8601String(),
            'ultima'    => $righe->max('created_at')?->toIso8601String(),
        ];
    }

    /**
     * Il nome di una funzione per una persona: «movimenti rate · crea» al posto di `admin.gestionale.movimenti-rate.store`.
     * Un agente legge anche `rotta`, che è il nome esatto.
     */
    public static function nomeFunzione(?string $rotta, string $metodo, string $percorso): string
    {
        if (! $rotta) {
            return $metodo.' '.$percorso;
        }

        $parti = explode('.', preg_replace('/^(admin\.gestionale\.|admin\.)/', '', $rotta) ?? $rotta);
        $azione = array_pop($parti);
        $verbo = ['store' => 'crea', 'update' => 'modifica', 'destroy' => 'elimina', 'index' => 'elenco', 'show' => 'scheda', 'create' => 'modulo nuovo', 'edit' => 'modulo di modifica'][$azione] ?? str_replace('-', ' ', $azione);

        return trim(str_replace(['-', '.'], [' ', ' · '], implode('.', $parti)).' · '.$verbo, ' ·');
    }

    /** Le azioni sul quaderno stesso non sono il lavoro: non si contano. */
    private function senzaQuaderno(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('rotta')->orWhere('rotta', 'not like', 'admin.quaderno.%'));
    }

    /** @return array<int, string> */
    private function nomiCondomini(Collection $righe): array
    {
        $ids = $righe->map(fn ($r) => preg_match('#^/admin/gestionale/(\d+)(?:/|$)#', (string) $r->percorso, $m) ? (int) $m[1] : null)->filter()->unique();

        return $ids->isEmpty() ? [] : Condominio::whereIn('id', $ids)->pluck('nome', 'id')->all();
    }

    /** Il registro sa già a quale voce va ogni azione? (Su un'installazione a metà aggiornamento no: niente numeri, nessun errore.) */
    private function registroCollegato(): bool
    {
        try {
            return $this->collegato ??= Schema::hasColumn('agenti_azioni', 'quaderno_voce_id');
        } catch (Throwable) {
            return false;
        }
    }

    private ?bool $collegato = null;
}
