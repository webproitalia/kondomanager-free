<?php

namespace App\Services\Gestionale;

use App\Enums\StatoPagamentoFattura;
use App\Helpers\DateHelper;
use App\Helpers\MoneyHelper;
use App\Models\Evento;
use App\Models\Gestionale\FatturaPassiva;
use Illuminate\Support\Facades\DB;

/**
 * Il compito «Pagare <fornitore> (<condominio>)» della casella delle attività (`meta.type = pagamento_fornitore`,
 * `meta.context.fattura_id`), e la regola sola che dice quando ha senso (Web Pro Italia, 24/11/2026).
 *
 * ## Il difetto
 *
 * Il compito nasce da `SyncScadenziarioWithFattura` per ogni documento registrato, e fino a qui si chiudeva soltanto col
 * pagamento (`SyncScadenziarioWithPagamento`). Due strade lo lasciavano aperto per sempre:
 *
 * - **la nota di credito**: anche quella passa da `registraFattura()` e riceveva il suo «Pagare», con scadenza oggi (lo
 *   storno la data così) e un importo negativo. Pagare una nota di credito non ha senso;
 * - **lo storno**: `StornoFatturaController` segna la fattura `stornata` e nessuno guardava il suo compito.
 *
 * Visto nel gestionale di uno studio: fra 117 compiti aperti, cinque erano di note di credito e tre di fatture stornate,
 * tutte pregresse caricate e stornate da un agente attraverso il ponte. Il ponte però usa le stesse rotte del pannello:
 * il difetto valeva per ogni fattura, normale o pregressa.
 *
 * ## La regola
 *
 * Un documento chiede un «Pagare» solo se è una fattura con un netto da pagare maggiore di zero, non stornata e non già
 * pagata (`motivoChiusura()` restituisce null). Se no il compito si chiude — completato, mai cancellato — con una nota
 * che dice perché, e il motivo resta in `meta.chiuso_perche`. La leggono quattro lettori:
 *
 * - `SyncScadenziarioWithFattura`, che non crea il compito quando la regola dice di no;
 * - `SyncScadenziarioWithPagamento`, che non riapre il compito di una nota di credito quando la compensazione in cui è
 *   entrata viene usata in parte o stornata;
 * - `CompitoPagamentoFatturaObserver`, che lo chiude quando la fattura cambia (storno, modifica del netto, pagamento) o
 *   sparisce, e lo riapre se torna da pagare dopo che l'aveva chiuso lui (l'eliminazione della nota di uno storno
 *   «resuscita» la fattura);
 * - `kondomanager:riallinea-compiti-pagamento`, che chiude una volta sola quelli rimasti aperti dalle versioni di prima.
 *
 * Gli altri compiti nati dalla fattura (convocazione, ratifica dello sforo, sopravvenienza, deficit) non si toccano.
 */
final class CompitiPagamentoFornitore
{
    public const TIPO = 'pagamento_fornitore';

    public const ELIMINATA = 'eliminata';

    public const NOTA_CREDITO = 'nota_credito';

    public const STORNATA = 'stornata';

    public const NETTO_NON_POSITIVO = 'netto_non_positivo';

    public const PAGATA = 'pagata';

    /**
     * Perché il documento non chiede (più) un «Pagare», o null se lo chiede. L'ordine conta solo per la frase: una nota di
     * credito si dice nota di credito prima che a credito.
     */
    public static function motivoChiusura(?FatturaPassiva $fattura): ?string
    {
        if ($fattura === null) {
            return self::ELIMINATA;
        }
        if ($fattura->tipo_documento === 'nota_credito') {
            return self::NOTA_CREDITO;
        }
        if ($fattura->stato_pagamento === StatoPagamentoFattura::STORNATA || ($fattura->dati_extra['is_stornata'] ?? false)) {
            return self::STORNATA;
        }
        if ((int) $fattura->netto_a_pagare <= 0) {
            return self::NETTO_NON_POSITIVO;
        }
        if ($fattura->stato_pagamento === StatoPagamentoFattura::PAGATA) {
            return self::PAGATA;
        }

        return null;
    }

    /** La frase del motivo, per la nota del compito e per l'uscita del comando. */
    public static function frase(string $motivo, ?FatturaPassiva $fattura = null): string
    {
        return match ($motivo) {
            self::ELIMINATA => 'la fattura non esiste più (è stata eliminata)',
            self::NOTA_CREDITO => 'è una nota di credito: non c\'è niente da pagare',
            self::STORNATA => 'la fattura è stata stornata' . self::conLaNota($fattura),
            self::NETTO_NON_POSITIVO => 'il netto da pagare del documento è zero o a credito'
                . ($fattura ? ' (' . MoneyHelper::format((int) $fattura->netto_a_pagare) . ')' : ''),
            self::PAGATA => 'la fattura risulta già pagata',
            default => $motivo,
        };
    }

    /**
     * Mette in pari i compiti di una fattura appena cambiata: chiude quelli aperti se la regola dice di no, riapre quelli
     * che aveva chiuso da sé se la fattura è di nuovo da pagare. Per una fattura stornata guarda anche la nota nata dallo
     * storno. Restituisce quanti compiti ha cambiato.
     */
    public function riallinea(FatturaPassiva $fattura): int
    {
        $motivo = self::motivoChiusura($fattura);
        $cambiati = 0;

        if ($motivo !== null) {
            $cambiati += $this->chiudiDellaFattura((int) $fattura->id, $motivo, self::frase($motivo, $fattura));

            if ($motivo === self::STORNATA && ($notaId = $fattura->dati_extra['stornata_da_id'] ?? null)) {
                $nota = FatturaPassiva::find((int) $notaId);
                if ($nota !== null && ($motivoNota = self::motivoChiusura($nota)) !== null) {
                    $cambiati += $this->chiudiDellaFattura((int) $nota->id, $motivoNota, self::frase($motivoNota, $nota));
                }
            }
        } else {
            $daRiaprire = $this->compiti((int) $fattura->id)
                ->where('is_completed', true)
                ->whereNotNull('meta->chiuso_perche')
                ->get();
            foreach ($daRiaprire as $compito) {
                $this->riapri($compito);
                $cambiati++;
            }
        }

        if ($cambiati > 0) {
            self::svuotaCacheCasella();
        }

        return $cambiati;
    }

    /** Chiude i compiti aperti di una fattura (anche di una che non c'è più). Restituisce quanti. */
    public function chiudiDellaFattura(int $fatturaId, string $motivo, string $perche): int
    {
        $aperti = $this->compiti($fatturaId)->where('is_completed', false)->get();
        foreach ($aperti as $compito) {
            $this->chiudi($compito, $motivo, $perche);
        }

        return $aperti->count();
    }

    /**
     * Completa il compito, come la casella con «Completa»: `is_completed` e `completed_at`, più lo stato nel `meta` che
     * il listener del pagamento tiene allineato. Il perché va nella nota del compito e in `meta.chiuso_perche`.
     */
    public function chiudi(Evento $compito, string $motivo, string $perche): void
    {
        $meta = $compito->meta ?? [];
        $meta['is_completed'] = true;
        $meta['requires_action'] = false;
        $meta['chiuso_perche'] = $motivo;

        $compito->meta = $meta;
        $compito->is_completed = true;
        $compito->completed_at = now();
        $compito->note = self::aggiungiNota($compito->note, 'Chiuso da solo il ' . self::oggi() . ': ' . $perche . '.');
        $compito->save();
    }

    private function riapri(Evento $compito): void
    {
        $meta = $compito->meta ?? [];
        $meta['is_completed'] = false;
        $meta['requires_action'] = true;
        unset($meta['chiuso_perche']);

        $compito->meta = $meta;
        $compito->is_completed = false;
        $compito->completed_at = null;
        $compito->note = self::aggiungiNota($compito->note, 'Riaperto da solo il ' . self::oggi() . ': la fattura è di nuovo da pagare.');
        $compito->save();
    }

    /**
     * I compiti «Pagare» aperti di tutto il gestionale, e per ognuno il motivo per chiuderlo (null se resta aperto).
     *
     * @return array{aperti: int, da_chiudere: list<array{compito: Evento, fattura: ?FatturaPassiva, motivo: string, perche: string}>, senza_fattura: list<Evento>}
     */
    public function esamina(): array
    {
        $aperti = Evento::query()
            ->where('meta->type', self::TIPO)
            ->where('is_completed', false)
            ->orderBy('id')
            ->get();

        $ids = $aperti->map(fn (Evento $e) => self::fatturaIdDi($e))->filter()->unique()->values()->all();
        $fatture = FatturaPassiva::whereIn('id', $ids)->get()->keyBy('id');

        $daChiudere = [];
        $senzaFattura = [];
        foreach ($aperti as $compito) {
            $id = self::fatturaIdDi($compito);
            if ($id === null) {
                // Ogni «Pagare» scritto dal programma porta la sua fattura: uno senza non è nostro da decidere.
                $senzaFattura[] = $compito;

                continue;
            }
            $fattura = $fatture->get($id);
            $motivo = self::motivoChiusura($fattura);
            if ($motivo !== null) {
                $daChiudere[] = ['compito' => $compito, 'fattura' => $fattura, 'motivo' => $motivo, 'perche' => self::frase($motivo, $fattura)];
            }
        }

        return ['aperti' => $aperti->count(), 'da_chiudere' => $daChiudere, 'senza_fattura' => $senzaFattura];
    }

    /**
     * Chiude i compiti che `esamina()` ha trovato. Un compito chiuso nel frattempo da altri si lascia stare. Restituisce
     * quanti ne ha chiusi.
     *
     * @param  list<array{compito: Evento, motivo: string, perche: string}>  $daChiudere
     */
    public function chiudiTutti(array $daChiudere): int
    {
        $chiusi = DB::transaction(function () use ($daChiudere) {
            $chiusi = 0;
            foreach ($daChiudere as $voce) {
                $compito = Evento::whereKey($voce['compito']->id)->where('is_completed', false)->lockForUpdate()->first();
                if ($compito === null) {
                    continue;
                }
                $this->chiudi($compito, $voce['motivo'], $voce['perche']);
                $chiusi++;
            }

            return $chiusi;
        });

        if ($chiusi > 0) {
            self::svuotaCacheCasella();
        }

        return $chiusi;
    }

    /** I «Pagare» di una fattura, aperti o chiusi. */
    private function compiti(int $fatturaId)
    {
        return Evento::query()
            ->where('meta->type', self::TIPO)
            ->where('meta->context->fattura_id', $fatturaId);
    }

    public static function fatturaIdDi(Evento $compito): ?int
    {
        $id = $compito->meta['context']['fattura_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Il contatore della casella è in cache per dieci minuti (`HandleInertiaRequests`): si svuota a cose fatte, perché
     * dentro una transazione un'altra richiesta lo ricalcolerebbe sui dati di prima.
     */
    private static function svuotaCacheCasella(): void
    {
        DB::afterCommit(fn () => InboxService::clearAdminCache());
    }

    private static function conLaNota(?FatturaPassiva $fattura): string
    {
        $notaId = $fattura?->dati_extra['stornata_da_id'] ?? null;
        $nota = $notaId ? FatturaPassiva::find((int) $notaId) : null;
        $numero = $nota?->numero_protocollo ?: $nota?->numero_documento;

        return $numero ? " con la nota di credito n. {$numero}" : '';
    }

    private static function aggiungiNota(?string $nota, string $riga): string
    {
        $nota = trim((string) $nota);

        return $nota === '' ? $riga : $nota . "\n" . $riga;
    }

    private static function oggi(): string
    {
        return DateHelper::adessoUtente()->format('d/m/Y');
    }
}
