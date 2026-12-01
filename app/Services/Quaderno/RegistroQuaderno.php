<?php

namespace App\Services\Quaderno;

use App\Models\AzioneAgente;
use App\Models\QuadernoVoce;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * I numeri che il gestionale aggiunge da solo sotto la nota di un assistente (Web Pro Italia, 01/12/2026): le scritture
 * che quell'assistente (la sua chiave) ha fatto dalla sua nota precedente fino a questa, dal registro delle azioni degli
 * agenti (`agenti_azioni`): quante riuscite, quante rifiutate e le frasi dei rifiuti.
 *
 * L'intervallo comincia dalla nota precedente della stessa chiave; per la prima nota di una chiave, dalle 24 ore prima.
 * Le chiamate al quaderno non si contano (scrivere la nota non è il lavoro), le prove (`X-Kondo-Prova`) e le POST che
 * non scrivono (anteprime, ordine dell'incasso, lettura di un XML) non sono scritture riuscite; i loro rifiuti sì.
 * Il registro non conserva mai i dati mandati: qui arrivano solo la funzione, l'esito e, per i rifiuti, la frase.
 */
class RegistroQuaderno
{
    /** Senza una nota precedente della stessa chiave, l'intervallo comincia tante ore prima della nota. */
    public const ORE_SENZA_NOTA_PRECEDENTE = 24;

    /** Quante righe del registro si leggono al più per nota: oltre, il riassunto lo dice. */
    public const RIGHE_MASSIME = 5000;

    /** Quanti rifiuti diversi si elencano al più per nota. */
    private const RIFIUTI_MASSIMI = 10;

    /** Le funzioni che sono una POST ma non scrivono niente (lo stesso elenco lo tiene il server MCP: `POST_DI_SOLA_LETTURA`). */
    private const POST_CHE_NON_SCRIVONO = '/(?:^|\.)(?:[a-z-]*anteprima|ordine|importa-xml)$|\.modelli\.prova$/';

    /**
     * I numeri del registro per le note degli assistenti (quelle delle persone non ne hanno).
     *
     * @param  iterable<QuadernoVoce>  $note
     * @return array<int, array>
     */
    public function perNote(iterable $note): array
    {
        $fuori = [];

        foreach ($note as $nota) {
            if ($nota->chiave_agente_id === null || $nota->created_at === null) {
                continue;
            }

            $precedente = QuadernoVoce::where('chiave_agente_id', $nota->chiave_agente_id)->where('id', '<', $nota->id)->max('created_at');
            $dal = $precedente ? Carbon::parse($precedente) : $nota->created_at->copy()->subHours(self::ORE_SENZA_NOTA_PRECEDENTE);

            $righe = AzioneAgente::where('chiave_id', $nota->chiave_agente_id)
                ->where('created_at', '>', $dal)->where('created_at', '<=', $nota->created_at)
                ->where(fn ($q) => $q->whereNull('rotta')->orWhere('rotta', 'not like', 'admin.quaderno.%'))
                ->latest('id')->limit(self::RIGHE_MASSIME)
                ->get(['id', 'metodo', 'rotta', 'percorso', 'stato', 'prova', 'motivo', 'campi']);

            $fuori[$nota->id] = ['dal' => $dal->toIso8601String(), 'dalla_nota_precedente' => $precedente !== null]
                + $this->riassunto($righe)
                + ($righe->count() >= self::RIGHE_MASSIME ? ['parziale' => true] : []);
        }

        return $fuori;
    }

    /** Quante scritture riuscite e rifiutate, per funzione, e le frasi dei rifiuti. */
    public function riassunto(Collection $righe): array
    {
        $funzioni = [];
        $rifiuti = [];

        foreach ($righe->sortBy('id') as $r) {
            $chiave = $r->rotta ?: $r->metodo.' '.$r->percorso;
            $f = $funzioni[$chiave] ??= ['rotta' => $r->rotta, 'nome' => self::nomeFunzione($r->rotta, $r->metodo, $r->percorso), 'riuscite' => 0, 'rifiutate' => 0];

            if ($r->stato >= 400) {
                $f['rifiutate']++;
                // La frase di Laravel finisce con «(and 1 more error)»: qui basta la prima.
                $frase = preg_replace('/\s*\(and \d+ more errors?\)$/', '', (string) $r->motivo) ?: 'Rifiutata ('.$r->stato.')';
                $rifiuti[$chiave.'|'.$frase] ??= ['rotta' => $r->rotta, 'nome' => $f['nome'], 'motivo' => $frase, 'campi' => $r->campi, 'volte' => 0];
                $rifiuti[$chiave.'|'.$frase]['volte']++;
            } elseif (! $r->prova && $r->metodo !== 'GET' && ! preg_match(self::POST_CHE_NON_SCRIVONO, (string) $r->rotta)) {
                $f['riuscite']++;
            }
            $funzioni[$chiave] = $f;
        }

        $funzioni = collect($funzioni)->filter(fn ($f) => $f['riuscite'] + $f['rifiutate'] > 0)->sortByDesc(fn ($f) => $f['riuscite'] * 1000 + $f['rifiutate'])->values();

        return [
            'scritture' => $funzioni->sum('riuscite'),
            'rifiutate' => $funzioni->sum('rifiutate'),
            'funzioni'  => $funzioni->all(),
            'rifiuti'   => collect($rifiuti)->sortByDesc('volte')->take(self::RIFIUTI_MASSIMI)->values()->all(),
        ];
    }

    /** Il nome di una funzione per una persona: «movimenti rate · crea» al posto di `admin.gestionale.movimenti-rate.store`. */
    public static function nomeFunzione(?string $rotta, string $metodo, string $percorso): string
    {
        if (! $rotta) {
            return $metodo.' '.$percorso;
        }

        $parti = explode('.', preg_replace('/^(admin\.gestionale\.|admin\.)/', '', $rotta) ?? $rotta);
        $azione = array_pop($parti);
        $verbo = ['store' => 'crea', 'update' => 'modifica', 'destroy' => 'elimina'][$azione] ?? str_replace('-', ' ', $azione);

        return trim(str_replace(['-', '.'], [' ', ' · '], implode('.', $parti)).' · '.$verbo, ' ·');
    }
}
