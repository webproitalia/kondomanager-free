<?php

namespace App\Notifications\Segnalazioni;

use App\Notifications\Concerns\TestoScrittoDaAltri;
use App\Notifications\LocalizedNotification;
use App\Services\Gestionale\Lettere\TestiLettere;
use App\Services\PDF\CartaDiStampa;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * La richiesta di intervento che il gestionale manda per email al manutentore (Web Pro Italia, 03/12/2026), quando
 * l'amministratore gli gira una segnalazione con «Invia al manutentore».
 *
 * Parte subito, non dalla coda: chi preme «Invia» deve sapere in quel momento se è partita, e il registro degli invii
 * lo scrive (`segnalazione_inoltri.esito_invio`). Che la posta sia accesa lo guarda chi la manda
 * (`InoltriAlManutentore`), prima di chiamarla.
 *
 * - **Il testo** è quello scritto nella finestra (o il testo proposto): una riga del testo, un capoverso dell'email.
 *   Dentro c'è la descrizione scritta da chi ha segnalato: arriva come testo, senza collegamenti né immagini.
 * - **Rispondere**: se nelle impostazioni di stampa c'è l'email di chi amministra, la risposta va lì.
 * - **Chi scrive**: in testa e in fondo all'email c'è lo studio (nome, indirizzo, telefono, email delle impostazioni
 *   di stampa), non il nome del programma, e l'intestazione non porta al gestionale: il manutentore deve capire a
 *   colpo d'occhio da chi arriva la richiesta, e nel gestionale non entra. Senza un nome dello studio vale il nome
 *   del mittente della posta.
 */
class RichiestaInterventoNotification extends LocalizedNotification
{
    use TestoScrittoDaAltri;

    public function __construct(public string $oggetto, public string $testo, public string $condominio)
    {
        parent::__construct();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $messaggio = (new MailMessage)->subject($this->oggetto)->greeting('Richiesta di intervento')
            ->markdown('mail.richiesta-intervento', self::chiScrive());

        foreach (self::righe($this->testo) as $riga) {
            $messaggio->line($riga);
        }

        $chiScrive = CartaDiStampa::studio();
        if ($chiScrive['email'] !== null && filter_var($chiScrive['email'], FILTER_VALIDATE_EMAIL) !== false) {
            $messaggio->replyTo($chiScrive['email'], $chiScrive['nome']);
        }

        return $messaggio->salutation('Cordiali saluti, '.self::testoComeTesto(
            ($chiScrive['nome'] !== null ? $chiScrive['nome'].', amministratore' : 'l\'amministratore')
            .' del '.TestiLettere::condominioConNome($this->condominio, 'condominio')
        ));
    }

    /**
     * Lo studio come lo legge il manutentore: il nome in testa all'email, e in fondo nome, indirizzo, telefono, email.
     *
     * @return array{intestazione: string, piede: string}
     */
    public static function chiScrive(): array
    {
        $studio = CartaDiStampa::studio();
        $mittente = trim((string) config('mail.from.name'));
        $nome = self::nomeComeTesto($studio['nome'] ?? ($mittente !== '' ? $mittente : (string) config('app.name')));

        $piede = array_filter([
            $nome,
            $studio['indirizzo'] !== null ? self::testoComeTesto($studio['indirizzo']) : null,
            $studio['telefono'] !== null ? 'Tel. '.self::testoComeTesto($studio['telefono']) : null,
            $studio['email'] !== null ? self::testoComeTesto($studio['email']) : null,
        ]);

        return ['intestazione' => $nome, 'piede' => implode(' · ', $piede)];
    }

    /**
     * Le righe del testo, una per capoverso: senza le righe vuote e senza i segni che in un'email Markdown aprono un
     * blocco di codice (l'accento grave, una riga che comincia con «~~~»).
     *
     * @return list<string>
     */
    public static function righe(string $testo): array
    {
        return array_values(array_filter(array_map(
            fn ($riga) => preg_match('/^\s*~~~/u', $riga) === 1 ? '' : self::testoComeTesto(str_replace('`', '', $riga)),
            preg_split('/\R/u', $testo) ?: []
        ), fn ($riga) => $riga !== ''));
    }
}
