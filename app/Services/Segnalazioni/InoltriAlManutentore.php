<?php

namespace App\Services\Segnalazioni;

use App\Models\Fornitore;
use App\Models\Segnalazione;
use App\Models\SegnalazioneInoltro;
use App\Models\User;
use App\Notifications\Segnalazioni\RichiestaInterventoNotification;
use App\Observers\Agenti\SegnalazioneCollegataObserver;
use App\Services\Gestionale\Lettere\TestiLettere;
use App\Services\Gestionale\Ricevute\EmissioneRicevute;
use App\Services\Gestionale\Ricevute\ErroreDiPosta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Invia al manutentore» (Web Pro Italia, 03/12/2026): da una segnalazione l'amministratore sceglie un fornitore
 * dell'elenco e gliela gira. Con un'email mandata dal gestionale, oppure con la sola annotazione quando l'ha avvisato in
 * un altro modo (telefono, WhatsApp, a voce). Ogni invio resta nel registro (`segnalazione_inoltri`).
 *
 * LA REGOLA DI FONDO: UN REGISTRO SOLO, NEL GESTIONALE. Chi fa l'azione manda il messaggio al fornitore; l'altra parte
 * riceve solo l'annotazione e non manda niente. Qui l'azione nasce nel gestionale: l'email, se serve, parte da qui, e
 * l'app dei condòmini (se la segnalazione è collegata) riceve l'avviso «è cambiata», si rimette in pari e legge
 * l'annotazione. Gli invii fatti nell'app arrivano invece dalla sincronizzazione (`SegnalazioniEsterne`), già mandati
 * da lei: da qui non parte mai un secondo messaggio. Così la stessa richiesta non arriva due volte al fornitore.
 *
 * Che cosa succede a un invio fatto qui:
 *  - canale `email` con l'invio acceso: parte l'email al fornitore (`RichiestaInterventoNotification`), subito. Se la
 *    posta del gestionale è spenta non si finge: resta l'annotazione (`non_inviata`) e l'avviso lo dice. Se il server
 *    di posta rifiuta, la riga dice `errore` e chi lavora legge perché;
 *  - ogni altro canale, o l'email senza invio: sola annotazione («l'ho avvisato io»);
 *  - una segnalazione `aperta` passa a `in lavorazione`.
 */
class InoltriAlManutentore
{
    public const POSTA_SPENTA = 'La posta del gestionale è spenta: ho solo annotato l\'invio. L\'email non è partita: avvisa il manutentore in un altro modo, oppure accendi la posta nelle impostazioni e invia di nuovo.';

    public const SOLO_DALL_APP = 'Questo invio è stato fatto dall\'app dei condòmini: si toglie da lì, non dal gestionale.';

    /** Come si legge ogni canale in una frase («avvisato per telefono»). */
    private const COME = [
        'email'    => 'per email',
        'whatsapp' => 'su WhatsApp',
        'telefono' => 'per telefono',
        'pec'      => 'per PEC',
        'a_voce'   => 'a voce',
        'altro'    => 'in un altro modo',
    ];

    /**
     * I fornitori fra cui scegliere, per mestiere (la categoria) e poi per nome; quelli senza categoria in fondo. Solo
     * quelli attivi: a un fornitore sospeso o cessato non si gira una segnalazione.
     *
     * @return list<array{id: int, nome: string, categoria: ?string, ha_email: bool, ha_telefono: bool}>
     */
    public function fornitoriPerScelta(): array
    {
        return Fornitore::attivi()->with('categoria:id,name')
            ->get(['id', 'ragione_sociale', 'categoria_id', 'email', 'telefono', 'cellulare'])
            ->map(fn (Fornitore $f) => [
                'id'          => $f->id,
                'nome'        => (string) $f->ragione_sociale,
                'categoria'   => $f->categoria?->name,
                'ha_email'    => filled($f->email),
                'ha_telefono' => filled($f->telefono) || filled($f->cellulare),
            ])
            ->sort(fn (array $a, array $b) => [$a['categoria'] === null, mb_strtolower((string) $a['categoria']), mb_strtolower($a['nome'])]
                <=> [$b['categoria'] === null, mb_strtolower((string) $b['categoria']), mb_strtolower($b['nome'])])
            ->values()->all();
    }

    /**
     * Il registro degli invii di una segnalazione, come lo leggono la pagina e gli assistenti: dal più vecchio.
     *
     * @return list<array<string, mixed>>
     */
    public function registro(Segnalazione $segnalazione): array
    {
        return $segnalazione->inoltri()->with(['fornitore.categoria:id,name', 'autore:id,name'])->get()
            ->map(fn (SegnalazioneInoltro $i) => [
                'id'          => $i->id,
                'fornitore'   => $i->fornitoreInBreve(),
                'canale'      => $i->canale,
                'esito_invio' => $i->esito_invio,
                'messaggio'   => $i->messaggio,
                'quando'      => $i->created_at?->toIso8601String(),
                'da'          => $i->nomeAutore(),
                'origine'     => $i->origine,
            ])->all();
    }

    /** L'oggetto dell'email: «Richiesta di intervento · {condominio} · {oggetto}», su una riga. */
    public function oggetto(Segnalazione $segnalazione): string
    {
        $parti = array_filter([
            'Richiesta di intervento',
            trim((string) $segnalazione->condominio?->nome),
            trim((string) $segnalazione->subject),
        ], fn ($p) => $p !== '');

        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', implode(' · ', $parti))), 200, '…');
    }

    /**
     * Il testo proposto del messaggio al manutentore: da qui partono la finestra (che lo lascia modificare) e gli
     * assistenti. Dentro: il condominio con l'indirizzo, il problema (oggetto e descrizione, senza la coda con i contatti
     * che l'app dei condòmini mette dopo la riga «—») e, se si ricava, la persona da contattare sul posto.
     */
    public function proposta(Segnalazione $segnalazione): string
    {
        $condominio = $segnalazione->condominio;
        $dove = $condominio ? TestiLettere::condominioConNome((string) $condominio->nome, 'condominio') : 'condominio';
        $indirizzo = $condominio ? trim(preg_replace('/\s+/u', ' ', trim((string) $condominio->indirizzo).' '.trim((string) $condominio->comune)) ?? '') : '';

        $righe = ['Buongiorno, l\'amministratore del '.$dove.($indirizzo !== '' ? ' ('.$indirizzo.')' : '').' chiede un intervento.', ''];

        $righe[] = 'Problema: '.trim((string) $segnalazione->subject);
        $descrizione = self::descrizioneSenzaCoda((string) $segnalazione->description);
        if ($descrizione !== '') {
            $righe[] = $descrizione;
        }

        $persona = $this->personaSulPosto($segnalazione);
        if ($persona !== null) {
            $righe[] = '';
            $righe[] = 'Persona da contattare sul posto: '.$persona;
        }

        $righe[] = '';
        $righe[] = 'Per conferme o chiarimenti rispondere a questa email.';

        return implode("\n", $righe);
    }

    /**
     * Gira la segnalazione al fornitore e scrive la riga del registro. Restituisce la riga e la frase da mostrare a chi
     * lavora (`tipo`: success, warning se la posta è spenta, error se l'email non è partita).
     *
     * @return array{inoltro: SegnalazioneInoltro, tipo: string, frase: string}
     */
    public function inoltra(Segnalazione $segnalazione, Fornitore $fornitore, string $canale, ?string $messaggio, bool $inviaEmail, User $utente): array
    {
        $nome = (string) $fornitore->ragione_sociale;
        $testo = trim((string) $messaggio);
        $viaEmail = $canale === SegnalazioneInoltro::CANALE_EMAIL && $inviaEmail;
        $indirizzo = null;
        $esito = SegnalazioneInoltro::ESITO_NON_INVIATA;
        $tipo = 'success';
        $frase = 'Annotato: '.$nome.' è stato avvisato '.(self::COME[$canale] ?? 'in un altro modo').'. Dal gestionale non è partito nessun messaggio.';

        if ($viaEmail) {
            $indirizzo = trim((string) $fornitore->email);

            if ($indirizzo === '') {
                throw ValidationException::withMessages([
                    'canale' => [$nome.' non ha un\'email nella sua scheda: aggiungila nella scheda del fornitore, oppure avvisalo in un altro modo e scegli «L\'ho già avvisato io».'],
                ]);
            }

            // Il testo che parte: quello scritto nella finestra o, se manca, quello proposto. Resta nel registro.
            if ($testo === '') {
                $testo = $this->proposta($segnalazione);
            }

            if (EmissioneRicevute::senzaServerPosta()) {
                // Niente finte: senza un server di posta il messaggio non parte, e la riga lo dice.
                $tipo = 'warning';
                $frase = self::POSTA_SPENTA;
            } else {
                try {
                    Notification::route('mail', $indirizzo)->notifyNow(new RichiestaInterventoNotification(
                        $this->oggetto($segnalazione), $testo, (string) $segnalazione->condominio?->nome,
                    ));
                    $esito = SegnalazioneInoltro::ESITO_INVIATA;
                    $frase = 'Email mandata a '.$nome.' ('.$indirizzo.').';
                } catch (Throwable $e) {
                    // L'errore intero del server di posta può dire l'utente o l'indirizzo del server: va nel registro
                    // degli errori; chi lavora legge la frase semplice, come per le lettere e le ricevute.
                    Log::warning('Invia al manutentore: email non partita', ['segnalazione' => $segnalazione->id, 'fornitore' => $fornitore->id, 'errore' => $e->getMessage()]);
                    $esito = SegnalazioneInoltro::ESITO_ERRORE;
                    $tipo = 'error';
                    $frase = 'L\'email a '.$nome.' non è partita. '.ErroreDiPosta::frase(ErroreDiPosta::daEccezione($e))
                        .' L\'invio è nel registro come non riuscito: riprova, oppure avvisalo in un altro modo.';
                }
            }
        }

        $inoltro = DB::transaction(function () use ($segnalazione, $fornitore, $canale, $testo, $indirizzo, $esito, $utente) {
            $inoltro = SegnalazioneInoltro::create([
                'segnalazione_id'    => $segnalazione->id,
                'fornitore_id'       => $fornitore->id,
                'canale'             => $canale,
                'messaggio'          => $testo !== '' ? $testo : null,
                'email_destinatario' => $indirizzo,
                'esito_invio'        => $esito,
                'origine'            => SegnalazioneInoltro::ORIGINE_GESTIONALE,
                'creato_da'          => $utente->id,
            ]);

            // Girata al manutentore, la segnalazione è in mano a qualcuno: da «aperta» passa a «in lavorazione».
            if ($segnalazione->stato === 'aperta') {
                // Il cambio di stato fa già partire l'avviso verso il sistema esterno (SegnalazioneCollegataObserver).
                $segnalazione->update(['stato' => 'in lavorazione', 'updated_by' => $utente->id]);
            } else {
                $this->avvisaIlSistemaEsterno($segnalazione);
            }

            return $inoltro;
        });

        return ['inoltro' => $inoltro, 'tipo' => $tipo, 'frase' => $frase];
    }

    /**
     * Toglie dal registro un'annotazione sbagliata. Non «ritira» un'email già partita. Le righe arrivate dall'app dei
     * condòmini si tolgono dall'app: toglierle qui non servirebbe, perché alla sincronizzazione seguente l'app le
     * rimanderebbe.
     */
    public function togli(Segnalazione $segnalazione, SegnalazioneInoltro $inoltro): void
    {
        if (! $inoltro->delGestionale()) {
            throw ValidationException::withMessages(['inoltro' => [self::SOLO_DALL_APP]]);
        }

        DB::transaction(function () use ($segnalazione, $inoltro) {
            $inoltro->delete();
            $this->avvisaIlSistemaEsterno($segnalazione);
        });
    }

    /** Se la segnalazione è collegata a un sistema esterno, dopo il salvataggio parte l'avviso «è cambiata»: di là si rimettono in pari. */
    private function avvisaIlSistemaEsterno(Segnalazione $segnalazione): void
    {
        app(SegnalazioneCollegataObserver::class)->inoltriCambiati($segnalazione);
    }

    /** La descrizione scritta da chi ha segnalato, senza la coda («—», chi è, i contatti, il link) che aggiunge l'app dei condòmini. */
    public static function descrizioneSenzaCoda(string $descrizione): string
    {
        $righe = preg_split('/\R/u', $descrizione) ?: [];
        $fine = array_search('—', array_map('trim', $righe), true);

        return trim(implode("\n", $fine === false ? $righe : array_slice($righe, 0, $fine)));
    }

    /**
     * Chi ha segnalato, con il telefono, se si ricava: dalla coda che l'app dei condòmini scrive in fondo alla
     * descrizione («Da: … · int. …», «Telefono: …»), altrimenti dall'anagrafica del condòmino che ha aperto la
     * segnalazione dal portale. Le persone a cui la segnalazione è indirizzata non contano: non sono chi ha segnalato.
     */
    private function personaSulPosto(Segnalazione $segnalazione): ?string
    {
        $righe = array_map('trim', preg_split('/\R/u', (string) $segnalazione->description) ?: []);
        $fine = array_search('—', $righe, true);

        if ($fine !== false) {
            $nome = $interno = $telefono = null;

            foreach (array_slice($righe, $fine + 1) as $riga) {
                if ($nome === null && preg_match('/^Da:\s*(.+)$/u', $riga, $m) === 1) {
                    $parti = array_map('trim', explode(' · ', $m[1]));
                    $nome = $parti[0] !== '' ? $parti[0] : null;
                    $interno = collect($parti)->first(fn ($p) => str_starts_with($p, 'int. '));
                }
                if ($telefono === null && preg_match('/Telefono:\s*([^·]+)/u', $riga, $m) === 1) {
                    $telefono = trim($m[1]) ?: null;
                }
            }

            if ($nome !== null) {
                return $nome.($interno ? ' ('.$interno.')' : '').($telefono ? ', tel. '.$telefono : '');
            }
        }

        $anagrafica = $segnalazione->createdBy?->anagrafica;
        if ($anagrafica && filled($anagrafica->nome)) {
            $telefono = trim((string) ($anagrafica->cellulare ?: $anagrafica->telefono));

            return trim((string) $anagrafica->nome).($telefono !== '' ? ', tel. '.$telefono : '');
        }

        return null;
    }
}
