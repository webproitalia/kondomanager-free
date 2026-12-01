<?php

namespace App\Services\Quaderno;

use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\QuadernoVoce;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): aprire, aggiornare e chiudere una voce, e descriverla per la pagina
 * e per un agente.
 *
 * ## Una sola voce in corso per chi lavora
 *
 * Per una chiave di agente (tutte le conversazioni di un assistente che usano la stessa chiave), o per una persona senza
 * chiave. Aprirne una nuova mette in attesa quella di prima, oppure la chiude come finita se lo si chiede (`precedente`),
 * e la risposta lo dice: due conversazioni con la stessa chiave si accorgono così l'una dell'altra. È anche ciò che lega
 * il registro alle voci: ogni azione di una chiave finisce sulla voce che quella chiave ha in corso
 * (`AutenticaAgente::registra`).
 *
 * ## Che cosa si sostituisce e che cosa si aggiunge
 *
 * I testi (titolo, fatto, da fare, da sapere) e il condominio si sostituiscono con quelli mandati: chi aggiorna riscrive
 * il punto della situazione, non aggiunge righe a un diario. I riferimenti invece si aggiungono a quelli che ci sono
 * (stesso tipo e stesso id: vale l'ultimo), così chi cita una fattura non cancella l'assemblea citata prima.
 */
class Quaderno
{
    /** I campi di testo che si sostituiscono. */
    private const TESTI = ['titolo', 'fatto', 'da_fare', 'da_sapere'];

    /**
     * Apre una voce in corso. Quella che la stessa chiave (o la stessa persona) aveva in corso passa in attesa, o finisce.
     *
     * @return array{voce: QuadernoVoce, avvisi: list<string>}
     */
    public function apri(array $dati, User $utente, ?ChiaveAgente $chiave): array
    {
        return DB::transaction(function () use ($dati, $utente, $chiave) {
            $precedenti = QuadernoVoce::query()->di($utente, $chiave)->where('stato', QuadernoVoce::IN_CORSO)->lockForUpdate()->get();
            $autore = self::autore($utente, $chiave);
            $condominio = $this->condominio($dati['condominio_id'] ?? null);

            $voce = QuadernoVoce::create([
                'titolo'           => trim((string) $dati['titolo']),
                'stato'            => $dati['stato'] ?? QuadernoVoce::IN_CORSO,
                'condominio_id'    => $condominio?->id,
                'condominio_nome'  => $condominio?->nome,
                'user_id'          => $utente->id,
                'chiave_agente_id' => $chiave?->id,
                'autore'           => $autore,
                'fatto'            => self::testo($dati['fatto'] ?? null),
                'da_fare'          => self::testo($dati['da_fare'] ?? null),
                'da_sapere'        => self::testo($dati['da_sapere'] ?? null),
                'riferimenti'      => self::riferimenti([], $dati['riferimenti'] ?? []) ?: null,
                'inizio_at'        => now(),
                'fine_at'          => ($dati['stato'] ?? QuadernoVoce::IN_CORSO) === QuadernoVoce::IN_CORSO ? null : now(),
                'aggiornata_da'    => $autore,
            ]);

            $avvisi = [];

            // Una persona dalla pagina può scrivere una nota già «in attesa» o «finita»: quella in corso di prima resta com'è.
            if ($voce->stato === QuadernoVoce::IN_CORSO) {
                $finita = ($dati['precedente'] ?? QuadernoVoce::IN_ATTESA) === QuadernoVoce::FINITO;
                foreach ($precedenti as $prima) {
                    $avvisi[] = $this->metti($prima, $finita ? QuadernoVoce::FINITO : QuadernoVoce::IN_ATTESA, $voce, $autore, $chiave !== null);
                }
            }

            return ['voce' => $voce, 'avvisi' => $avvisi];
        });
    }

    /**
     * Aggiorna una voce: i testi e il condominio mandati si sostituiscono, i riferimenti si aggiungono, lo stato cambia
     * se lo si dice. Rimettere «in corso» si può solo con una voce propria.
     *
     * @return array{voce: QuadernoVoce, avvisi: list<string>}
     */
    public function aggiorna(QuadernoVoce $voce, array $dati, User $utente, ?ChiaveAgente $chiave): array
    {
        return DB::transaction(function () use ($voce, $dati, $utente, $chiave) {
            $voce = QuadernoVoce::whereKey($voce->id)->lockForUpdate()->firstOrFail();
            $autore = self::autore($utente, $chiave);
            $avvisi = [];
            $stato = $dati['stato'] ?? null;

            $this->scrivi($voce, $dati);

            if ($stato !== null && $stato !== $voce->stato) {
                if ($stato === QuadernoVoce::IN_CORSO) {
                    $avvisi = array_merge($avvisi, $this->riprendi($voce, $utente, $chiave, $autore));
                } else {
                    $this->smetti($voce, $stato);
                }
            } elseif ($stato === null && $voce->stato === QuadernoVoce::IN_ATTESA && $voce->messa_in_attesa_da && $voce->diChi($utente, $chiave)) {
                // La stessa chiave ha aperto un'altra voce dopo questa: forse un'altra conversazione. Lo si dice a chi aggiorna.
                $avvisi[] = $this->fraseSospesa($voce);
            }

            $voce->aggiornata_da = $autore;
            $voce->save();

            return ['voce' => $voce->fresh(), 'avvisi' => $avvisi];
        });
    }

    /**
     * Chiude una voce: finita (di serie) o ferma in attesa di qualcuno, con le ultime parole su che cosa resta.
     *
     * @return array{voce: QuadernoVoce, avvisi: list<string>}
     */
    public function chiudi(QuadernoVoce $voce, array $dati, User $utente, ?ChiaveAgente $chiave): array
    {
        return DB::transaction(function () use ($voce, $dati, $utente, $chiave) {
            $voce = QuadernoVoce::whereKey($voce->id)->lockForUpdate()->firstOrFail();
            $stato = $dati['stato'] ?? QuadernoVoce::FINITO;
            $avvisi = [];

            if ($voce->stato === QuadernoVoce::FINITO && $stato === QuadernoVoce::FINITO) {
                $avvisi[] = 'La voce n. '.$voce->id.' era già finita: sono stati aggiornati solo i testi mandati.';
            }

            $this->scrivi($voce, $dati);
            $this->smetti($voce, $stato);
            $voce->aggiornata_da = self::autore($utente, $chiave);
            $voce->save();

            if ($stato === QuadernoVoce::FINITO && blank($voce->da_fare)) {
                $avvisi[] = 'Non c\'è scritto che cosa resta da fare: se resta qualcosa, aggiungilo, perché chi viene dopo riparte da lì.';
            }

            return ['voce' => $voce->fresh(), 'avvisi' => $avvisi];
        });
    }

    // --- Per la pagina e per gli agenti -------------------------------------------------------------------------

    /** Una voce come la leggono la pagina e un agente. `registro` sono i numeri veri del registro delle azioni (se ha una chiave). */
    public static function descrivi(QuadernoVoce $v, ?array $registro = null): array
    {
        $condominio = $v->condominio_id !== null || $v->condominio_nome !== null
            ? ['id' => $v->condominio_id, 'nome' => $v->condominio?->nome ?? $v->condominio_nome, 'eliminato' => $v->condominio_id === null]
            : null;

        return [
            'id'          => (int) $v->id,
            'titolo'      => $v->titolo,
            'stato'       => $v->stato,
            'stato_nome'  => QuadernoVoce::STATI[$v->stato] ?? $v->stato,
            'condominio'  => $condominio,
            'chi'         => [
                'nome'    => $v->chiaveAgente?->nome ?? $v->utente?->name ?? $v->autore,
                'autore'  => $v->autore,
                'agente'  => $v->chiave_agente_id !== null,
                'chiave'  => $v->chiave_agente_id !== null ? ['id' => (int) $v->chiave_agente_id, 'nome' => $v->chiaveAgente?->nome] : null,
                'utente'  => $v->user_id !== null ? ['id' => (int) $v->user_id, 'nome' => $v->utente?->name] : null,
            ],
            'inizio'      => $v->inizio_at?->toIso8601String(),
            'fine'        => $v->fine_at?->toIso8601String(),
            'aggiornata'  => $v->updated_at?->toIso8601String(),
            'aggiornata_da' => $v->aggiornata_da,
            'fatto'       => $v->fatto,
            'da_fare'     => $v->da_fare,
            'da_sapere'   => $v->da_sapere,
            'riferimenti' => array_values($v->riferimenti ?? []),
            'messa_in_attesa_da' => $v->messa_in_attesa_da !== null
                ? ['id' => (int) $v->messa_in_attesa_da, 'titolo' => $v->sospesaDa?->titolo]
                : null,
            'registro'    => $registro,
        ];
    }

    /** Chi lavora, in chiaro: «Claude (con la chiave di Studio Prova)», o il nome della persona. */
    public static function autore(User $utente, ?ChiaveAgente $chiave): string
    {
        return Str::limit($chiave ? $chiave->nome.' (con la chiave di '.$utente->name.')' : (string) $utente->name, 250, '…');
    }

    /** Un'ora per una frase: «30/11 alle 10:12», nell'ora di chi legge. */
    public static function ora(?Carbon $quando): string
    {
        return $quando ? $quando->copy()->timezone((string) config('app.user_timezone', 'Europe/Rome'))->format('d/m \a\l\l\e H:i') : '—';
    }

    /**
     * I riferimenti di una voce: quelli di prima più quelli nuovi. Stesso tipo e stesso id (o, senza id, stessa nota): vale
     * l'ultimo. Al più 50.
     *
     * @return list<array{tipo: string, id: ?string, nota: ?string}>
     */
    public static function riferimenti(array $prima, array $nuovi): array
    {
        $tutti = [];

        foreach ([...$prima, ...$nuovi] as $r) {
            if (! is_array($r) || blank($r['tipo'] ?? null)) {
                continue;
            }
            $pulito = [
                'tipo' => Str::limit(trim((string) $r['tipo']), 40, ''),
                'id'   => filled($r['id'] ?? null) ? Str::limit(trim((string) $r['id']), 60, '') : null,
                'nota' => filled($r['nota'] ?? null) ? Str::limit(trim((string) $r['nota']), 200, '…') : null,
            ];
            $tutti[mb_strtolower($pulito['tipo']).'#'.($pulito['id'] ?? mb_strtolower((string) $pulito['nota']))] = $pulito;
        }

        return array_slice(array_values($tutti), -50);
    }

    // --- Di supporto ---------------------------------------------------------------------------------------------

    /** I testi e il condominio mandati, al loro posto; i riferimenti aggiunti. */
    private function scrivi(QuadernoVoce $voce, array $dati): void
    {
        foreach (self::TESTI as $campo) {
            if (array_key_exists($campo, $dati)) {
                $voce->{$campo} = $campo === 'titolo' ? trim((string) $dati[$campo]) : self::testo($dati[$campo]);
            }
        }

        if (array_key_exists('condominio_id', $dati)) {
            $condominio = $this->condominio($dati['condominio_id']);
            $voce->condominio_id = $condominio?->id;
            $voce->condominio_nome = $condominio?->nome;
        }

        if (! empty($dati['riferimenti'])) {
            $voce->riferimenti = self::riferimenti($voce->riferimenti ?? [], $dati['riferimenti']) ?: null;
        }
    }

    /** La voce torna in corso: solo se è di chi la riprende. L'altra che aveva in corso passa in attesa. */
    private function riprendi(QuadernoVoce $voce, User $utente, ?ChiaveAgente $chiave, string $autore): array
    {
        if (! $voce->diChi($utente, $chiave)) {
            throw ValidationException::withMessages(['stato' => 'Questa voce è di «'.($voce->autore ?? 'un altro').'»: non si rimette in corso da un\'altra chiave o da un\'altra persona. Per continuare quel lavoro aprine una tua, citala nei riferimenti (tipo «voce», id '.$voce->id.') e chiudi questa quando hai finito.']);
        }

        $avvisi = [];
        $altre = QuadernoVoce::query()->di($utente, $chiave)->where('stato', QuadernoVoce::IN_CORSO)->whereKeyNot($voce->id)->lockForUpdate()->get();
        foreach ($altre as $altra) {
            $avvisi[] = $this->metti($altra, QuadernoVoce::IN_ATTESA, $voce, $autore, $chiave !== null);
        }

        $voce->stato = QuadernoVoce::IN_CORSO;
        $voce->fine_at = null;
        $voce->messa_in_attesa_da = null;

        return $avvisi;
    }

    /** La voce smette di essere in corso: finita, o ferma in attesa di qualcuno. */
    private function smetti(QuadernoVoce $voce, string $stato): void
    {
        if ($voce->stato === QuadernoVoce::IN_CORSO || $voce->fine_at === null) {
            $voce->fine_at = now();
        }
        $voce->stato = $stato;
        $voce->messa_in_attesa_da = null;
    }

    /** Mette in attesa (o chiude) la voce che era in corso, perché ne è stata aperta o ripresa un'altra. Restituisce l'avviso. */
    private function metti(QuadernoVoce $prima, string $stato, QuadernoVoce $nuova, string $autore, bool $agente): string
    {
        $prima->forceFill([
            'stato'              => $stato,
            'fine_at'            => now(),
            'messa_in_attesa_da' => $stato === QuadernoVoce::IN_ATTESA ? $nuova->id : null,
            'aggiornata_da'      => $autore,
        ])->save();

        $chi = $agente ? 'con la stessa chiave' : 'tua';
        $quando = '(aperta il '.self::ora($prima->inizio_at).', ultimo aggiornamento il '.self::ora($prima->updated_at).')';

        return $stato === QuadernoVoce::FINITO
            ? "La voce n. {$prima->id} «{$prima->titolo}» {$quando}, {$chi}, era ancora in corso: è stata chiusa come finita, come chiesto."
            : "La voce n. {$prima->id} «{$prima->titolo}» {$quando}, {$chi}, era ancora in corso: ora è in attesa. Se era finita, chiudila scrivendo che cosa resta"
                .($agente ? '; se un\'altra conversazione con la stessa chiave ci sta ancora lavorando, leggila e coordinatevi: da adesso le azioni di questa chiave finiscono nella voce nuova.' : '.');
    }

    /** L'avviso per chi aggiorna una voce che la stessa chiave ha messo in attesa aprendone un'altra. */
    private function fraseSospesa(QuadernoVoce $voce): string
    {
        $altra = $voce->sospesaDa;

        return 'Questa voce è in attesa dal '.self::ora($voce->fine_at).': con la stessa chiave è stata aperta la n. '.$voce->messa_in_attesa_da
            .($altra ? ' «'.$altra->titolo.'» ('.(QuadernoVoce::STATI[$altra->stato] ?? $altra->stato).')' : '')
            .', forse da un\'altra conversazione, e da allora le azioni di questa chiave finiscono lì. Leggila: se è lo stesso lavoro continua su quella; se no, finisci il tuo e chiudi questa.';
    }

    private function condominio(mixed $id): ?Condominio
    {
        return filled($id) ? Condominio::find((int) $id) : null;
    }

    private static function testo(mixed $valore): ?string
    {
        $testo = trim((string) ($valore ?? ''));

        return $testo === '' ? null : $testo;
    }
}
