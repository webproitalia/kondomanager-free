<?php

use App\Enums\Permission;
use App\Jobs\Agenti\AvvisaSistemaEsterno;
use App\Models\Anagrafica;
use App\Models\AzioneAgente;
use App\Models\CategoriaFornitore;
use App\Models\CollegamentoEsterno;
use App\Models\Condominio;
use App\Models\Fornitore;
use App\Models\Segnalazione;
use App\Models\SegnalazioneInoltro;
use App\Models\User;
use App\Notifications\Segnalazioni\RichiestaInterventoNotification;
use App\Services\Segnalazioni\InoltriAlManutentore;
use App\Settings\PrintSettings;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role as RuoloSpatie;

require_once __DIR__.'/../Storico/StoricoHelpers.php';

/*
 * «Invia al manutentore» dalla scheda di una segnalazione (Web Pro Italia, 03/12/2026).
 *
 * L'amministratore sceglie un fornitore dell'elenco e gli gira la segnalazione: con un'email mandata dal gestionale,
 * oppure con la sola annotazione quando l'ha avvisato in un altro modo. Resta il registro degli invii
 * (`segnalazione_inoltri`), che è uno solo: ci scrivono il gestionale e l'app dei condòmini, e chi fa l'azione manda il
 * messaggio. Qui l'azione nasce nel gestionale: l'email parte da qui e l'app, se la segnalazione è collegata, riceve
 * l'avviso «è cambiata».
 *
 * Tutti i nomi, gli indirizzi e i numeri sono finti.
 */

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->utente->update(['name' => 'Giulia Prova']);

    $this->condominio = Condominio::factory()->create(['nome' => 'Condominio Aurora', 'indirizzo' => 'Via dei Tigli 12', 'comune' => 'Frosinone']);
    $this->segnalazione = inoSegnalazione($this->condominio, $this->utente);

    $this->idraulici = CategoriaFornitore::firstOrCreate(['name' => 'Idraulico']);
    $this->fornitore = Fornitore::forceCreate([
        'ragione_sociale' => 'Termoidraulica Bianchi', 'email' => 'bianchi@prova.it', 'telefono' => '0775 000001',
        'cellulare' => '333 0000001', 'categoria_id' => $this->idraulici->id,
    ]);

    // La posta del gestionale accesa: nei test, senza questo, il trasporto è `log` (posta spenta).
    config(['mail.default' => 'array']);
    Notification::fake();
});

/** Una segnalazione aperta, come arriva dall'app dei condòmini: il testo, poi la coda con chi ha segnalato. */
function inoSegnalazione(Condominio $condominio, User $utente, array $campi = []): Segnalazione
{
    return Segnalazione::create($campi + [
        'subject' => 'Perdita in cantina', 'description' => "C'è acqua sotto la scala B.\n\n—\nDa: Anna Verdi · int. 3\nTelefono: 333 1234567 · Email: anna@prova.it\nApri nell'app: https://app.prova.it/s/1",
        'created_by' => $utente->id, 'condominio_id' => $condominio->id, 'priority' => 'media', 'stato' => 'aperta',
        'is_published' => false, 'is_approved' => true, 'is_private' => false, 'is_locked' => false, 'is_featured' => false, 'can_comment' => true,
    ]);
}

/** Un collaboratore che entra nel pannello e legge le segnalazioni, ma non le può modificare. */
function inoSoloLettura(): User
{
    $ruolo = RuoloSpatie::firstOrCreate(['name' => 'collaboratore', 'guard_name' => 'web']);
    $ruolo->syncPermissions([Permission::ACCESS_ADMIN_PANEL->value, Permission::VIEW_SEGNALAZIONI->value, Permission::VIEW_ANAGRAFICHE->value]);
    $utente = User::factory()->create(['name' => 'Collaboratore Prova']);
    $utente->assignRole($ruolo);

    return $utente;
}

function inoUrl(Segnalazione $s, string $coda = ''): string
{
    return "/admin/segnalazioni/{$s->id}/inoltri".($coda !== '' ? '/'.$coda : '');
}

it('con la posta accesa manda l\'email al fornitore giusto, scrive il registro e porta la segnalazione «in lavorazione»', function () {
    $impostazioni = app(PrintSettings::class);
    $impostazioni->studio_email = 'amministratore@prova.it';
    $impostazioni->studio_nome = 'Amministrazioni Prova';
    $impostazioni->save();

    $risposta = $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), [
        'fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => "Buongiorno, c'è una perdita in cantina.\nPuò passare domani?",
    ]);

    $risposta->assertRedirect(route('admin.segnalazioni.show', $this->segnalazione->id))
        ->assertSessionHas('message', ['type' => 'success', 'message' => 'Email mandata a Termoidraulica Bianchi (bianchi@prova.it).']);

    Notification::assertSentOnDemandTimes(RichiestaInterventoNotification::class, 1);
    Notification::assertSentOnDemand(RichiestaInterventoNotification::class, function (RichiestaInterventoNotification $n, array $canali, AnonymousNotifiable $a) {
        $posta = $n->toMail($a);

        expect($a->routes['mail'])->toBe('bianchi@prova.it')
            ->and($posta->subject)->toBe('Richiesta di intervento · Condominio Aurora · Perdita in cantina')
            ->and($posta->introLines)->toBe(["Buongiorno, c'è una perdita in cantina.", 'Può passare domani?'])
            ->and($posta->replyTo)->toBe([['amministratore@prova.it', 'Amministrazioni Prova']])
            ->and($posta->salutation)->toBe('Cordiali saluti, Amministrazioni Prova, amministratore del Condominio Aurora');

        return true;
    });

    $riga = SegnalazioneInoltro::sole();
    expect($riga->only(['segnalazione_id', 'fornitore_id', 'canale', 'email_destinatario', 'esito_invio', 'origine', 'riferimento_esterno', 'creato_da', 'autore_nome']))->toBe([
        'segnalazione_id' => $this->segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'email',
        'email_destinatario' => 'bianchi@prova.it', 'esito_invio' => 'inviata', 'origine' => 'gestionale',
        'riferimento_esterno' => null, 'creato_da' => $this->utente->id, 'autore_nome' => null,
    ])->and($riga->messaggio)->toBe("Buongiorno, c'è una perdita in cantina.\nPuò passare domani?")
        ->and($this->segnalazione->fresh()->stato)->toBe('in lavorazione')
        ->and($this->segnalazione->fresh()->updated_by)->toBe($this->utente->id);
});

it('l\'email al manutentore porta in testa e in fondo lo studio, non il programma, e non porta al gestionale', function () {
    config(['app.name' => 'Programma Di Prova', 'app.url' => 'https://gestionale.prova.it', 'mail.from.name' => 'Mittente Della Posta']);
    $impostazioni = app(PrintSettings::class);
    $impostazioni->studio_nome = 'Studio Verdi – Amministrazioni condominiali';
    $impostazioni->studio_indirizzo = 'Via Roma 1 – 65100 Pescara';
    $impostazioni->studio_telefono = '085 123456';
    $impostazioni->studio_email = 'studio@prova.it';
    $impostazioni->save();

    $posta = (new RichiestaInterventoNotification('Richiesta di intervento · Condominio Aurora · Perdita', "Buongiorno.\nC'è una perdita.", 'Aurora'))->toMail(new AnonymousNotifiable);
    $html = (string) $posta->render();
    $testa = Illuminate\Support\Str::between($html, '<td class="header"', '</td>');
    $fondo = Illuminate\Support\Str::between($html, 'class="content-cell-footer"', '</td>');

    expect($posta->markdown)->toBe('mail.richiesta-intervento')
        ->and($testa)->toContain('Studio Verdi – Amministrazioni condominiali')->not->toContain('<a ')
        ->and($fondo)->toContain('Studio Verdi – Amministrazioni condominiali · Via Roma 1 – 65100 Pescara · Tel. 085 123456 · studio@prova.it')
        ->and($html)->toContain('Richiesta di intervento')->toContain('una perdita.')->toContain('Cordiali saluti, Studio Verdi')
        ->not->toContain('Programma Di Prova')->not->toContain('gestionale.prova.it')->not->toContain('open source')->not->toContain('Mittente Della Posta');

    // Senza un nome dello studio nelle impostazioni di stampa vale il nome del mittente della posta.
    $impostazioni->studio_nome = null;
    $impostazioni->studio_indirizzo = null;
    $impostazioni->studio_telefono = null;
    $impostazioni->studio_email = null;
    $impostazioni->save();

    expect(RichiestaInterventoNotification::chiScrive())->toBe(['intestazione' => 'Mittente Della Posta', 'piede' => 'Mittente Della Posta']);
});

it('senza testo manda quello proposto: condominio e indirizzo, problema senza la coda dell\'app, persona da contattare', function () {
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email'])->assertRedirect();

    $atteso = "Buongiorno, l'amministratore del Condominio Aurora (Via dei Tigli 12 Frosinone) chiede un intervento.\n\n"
        ."Problema: Perdita in cantina\nC'è acqua sotto la scala B.\n\n"
        ."Persona da contattare sul posto: Anna Verdi (int. 3), tel. 333 1234567\n\n"
        .'Per conferme o chiarimenti rispondere a questa email.';

    expect(SegnalazioneInoltro::sole()->messaggio)->toBe($atteso)->not->toContain('anna@prova.it')->not->toContain('app.prova.it');
    Notification::assertSentOnDemand(RichiestaInterventoNotification::class, fn (RichiestaInterventoNotification $n) => $n->testo === $atteso);
});

it('il testo proposto: senza indirizzo e senza coda non inventa niente, e per una segnalazione del portale la persona è il condòmino che l\'ha aperta', function () {
    $senzaIndirizzo = Condominio::factory()->create(['nome' => 'Le Rose', 'indirizzo' => '', 'comune' => null]);
    $semplice = inoSegnalazione($senzaIndirizzo, $this->utente, ['subject' => 'Lampadina fulminata', 'description' => 'Al secondo piano.']);

    expect(app(InoltriAlManutentore::class)->proposta($semplice))->toBe(
        "Buongiorno, l'amministratore del condominio Le Rose chiede un intervento.\n\nProblema: Lampadina fulminata\nAl secondo piano.\n\nPer conferme o chiarimenti rispondere a questa email."
    );

    $condomino = User::factory()->create(['name' => 'mrossi']);
    Anagrafica::factory()->create(['user_id' => $condomino->id, 'nome' => 'Mario Rossi', 'cellulare' => '347 0000002']);
    $dalPortale = inoSegnalazione($this->condominio, $condomino, ['description' => 'La porta del garage non si chiude.']);

    expect(app(InoltriAlManutentore::class)->proposta($dalPortale))->toContain("\n\nPersona da contattare sul posto: Mario Rossi, tel. 347 0000002\n\n");
});

it('⚠️ con la posta spenta non finge: niente email, la riga dice «non inviata» e l\'avviso lo spiega', function () {
    config(['mail.default' => 'log']);

    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?'])
        ->assertRedirect(route('admin.segnalazioni.show', $this->segnalazione->id))
        ->assertSessionHas('message', ['type' => 'warning', 'message' => InoltriAlManutentore::POSTA_SPENTA]);

    Notification::assertNothingSent();

    $riga = SegnalazioneInoltro::sole();
    expect(InoltriAlManutentore::POSTA_SPENTA)->toStartWith('La posta del gestionale è spenta: ho solo annotato l\'invio.')
        ->and($riga->esito_invio)->toBe('non_inviata')
        ->and($riga->canale)->toBe('email')
        ->and($riga->email_destinatario)->toBe('bianchi@prova.it')
        ->and($this->segnalazione->fresh()->stato)->toBe('in lavorazione');
});

it('⚠️ se il server di posta rifiuta non c\'è un errore del programma: la riga dice «errore» e la frase non mostra i dati del server', function () {
    // Il server rifiuta: l'errore vero porta l'utente e l'indirizzo del server, che chi lavora non deve leggere.
    Notification::swap(new class extends \Illuminate\Support\Testing\Fakes\NotificationFake {
        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Expected response code "250" but got code "535", with message "535 Authentication failed for posta@server-segreto.it".');
        }
    });

    $risposta = $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?']);

    $risposta->assertRedirect(route('admin.segnalazioni.show', $this->segnalazione->id));
    $avviso = session('message');
    expect($avviso['type'])->toBe('error')
        ->and($avviso['message'])->toBe('L\'email a Termoidraulica Bianchi non è partita. Il server di posta non ha accettato il messaggio (codice 535). L\'invio è nel registro come non riuscito: riprova, oppure avvisalo in un altro modo.')
        ->and($avviso['message'])->not->toContain('server-segreto')
        ->and(SegnalazioneInoltro::sole()->esito_invio)->toBe('errore');
});

it('un fornitore senza email e il canale email: errore di validazione con la frase, e niente nel registro', function () {
    $senza = Fornitore::forceCreate(['ragione_sociale' => 'Pulizie Alba s.n.c.', 'telefono' => '0775 000002']);

    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $senza->id, 'canale' => 'email'])
        ->assertSessionHasErrors(['canale' => 'Pulizie Alba s.n.c. non ha un\'email nella sua scheda: aggiungila nella scheda del fornitore, oppure avvisalo in un altro modo e scegli «L\'ho già avvisato io».']);

    Notification::assertNothingSent();
    expect(SegnalazioneInoltro::count())->toBe(0)->and($this->segnalazione->fresh()->stato)->toBe('aperta');
});

it('i campi sbagliati si rifiutano: fornitore che non c\'è, canale non previsto, messaggio troppo lungo', function () {
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => 999999, 'canale' => 'piccione', 'messaggio' => str_repeat('a', 5001)])
        ->assertSessionHasErrors(['fornitore_id', 'canale', 'messaggio']);
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), [])->assertSessionHasErrors(['fornitore_id', 'canale']);

    expect(SegnalazioneInoltro::count())->toBe(0);
});

it('in elenco ogni segnalazione dice a chi è stata girata, senza ripetere lo stesso fornitore', function () {
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'telefono'])->assertRedirect();
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'a_voce'])->assertRedirect();

    $this->actingAs($this->utente)->get(route('admin.segnalazioni.index'))
        ->assertInertia(fn ($pagina) => $pagina->where('segnalazioni.0.inviata_a', [$this->fornitore->ragione_sociale]));
});

it('a un fornitore cessato non si gira niente: errore con la frase, e niente nel registro', function () {
    $cessato = Fornitore::forceCreate(['ragione_sociale' => 'Ditta Cessata', 'categoria_id' => $this->idraulici->id, 'email' => 'cessata@prova.it', 'stato' => 'cessato']);

    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $cessato->id, 'canale' => 'email'])
        ->assertSessionHasErrors(['fornitore_id' => 'Questo fornitore risulta «cessato»: la segnalazione si gira solo a un fornitore attivo. Riattivalo dalla sua scheda oppure scegline un altro.']);

    expect(SegnalazioneInoltro::count())->toBe(0);
});

it('«a voce» è una sola annotazione: nessuna email, «non inviata», e la segnalazione passa lo stesso «in lavorazione»', function () {
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'a_voce', 'messaggio' => 'Passa giovedì mattina.'])
        ->assertRedirect(route('admin.segnalazioni.show', $this->segnalazione->id))
        ->assertSessionHas('message', ['type' => 'success', 'message' => 'Annotato: Termoidraulica Bianchi è stato avvisato a voce. Dal gestionale non è partito nessun messaggio.']);

    Notification::assertNothingSent();

    $riga = SegnalazioneInoltro::sole();
    expect($riga->only(['canale', 'esito_invio', 'email_destinatario', 'messaggio', 'origine']))->toBe([
        'canale' => 'a_voce', 'esito_invio' => 'non_inviata', 'email_destinatario' => null, 'messaggio' => 'Passa giovedì mattina.', 'origine' => 'gestionale',
    ])->and($this->segnalazione->fresh()->stato)->toBe('in lavorazione');
});

it('il canale email con `invia_email` falso è un\'annotazione («gli ho già scritto io»), e uno stato diverso da «aperta» resta com\'è', function () {
    $this->segnalazione->update(['stato' => 'chiusa']);

    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'invia_email' => false])->assertRedirect();

    Notification::assertNothingSent();
    $riga = SegnalazioneInoltro::sole();
    expect($riga->esito_invio)->toBe('non_inviata')->and($riga->messaggio)->toBeNull()->and($riga->email_destinatario)->toBeNull()
        ->and($this->segnalazione->fresh()->stato)->toBe('chiusa');
});

it('`invia_email` vuoto vale come non detto: con il canale email l\'email parte', function () {
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'invia_email' => null, 'messaggio' => 'Può passare?'])->assertRedirect();

    Notification::assertSentOnDemandTimes(RichiestaInterventoNotification::class, 1);
    expect(SegnalazioneInoltro::sole()->esito_invio)->toBe('inviata');
});

it('toglie un\'annotazione sbagliata; quella di un\'altra segnalazione non si trova; quella arrivata dall\'app si toglie dall\'app', function () {
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'telefono'])->assertRedirect();
    $riga = SegnalazioneInoltro::sole();

    $altra = inoSegnalazione($this->condominio, $this->utente);
    $this->actingAs($this->utente)->delete(inoUrl($altra, (string) $riga->id))->assertNotFound();
    expect(SegnalazioneInoltro::count())->toBe(1);

    $this->actingAs($this->utente)->delete(inoUrl($this->segnalazione, (string) $riga->id))
        ->assertRedirect(route('admin.segnalazioni.show', $this->segnalazione->id))
        ->assertSessionHas('message', ['type' => 'success', 'message' => 'Annotazione tolta dal registro degli invii.']);
    expect(SegnalazioneInoltro::count())->toBe(0)
        // Togliere l'annotazione non riporta indietro lo stato.
        ->and($this->segnalazione->fresh()->stato)->toBe('in lavorazione');

    $dallApp = SegnalazioneInoltro::create(['segnalazione_id' => $this->segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'whatsapp',
        'esito_invio' => 'non_inviata', 'origine' => 'portineria', 'riferimento_esterno' => 'i-1', 'autore_nome' => 'Portiere Prova']);
    $this->actingAs($this->utente)->delete(inoUrl($this->segnalazione, (string) $dallApp->id))
        ->assertRedirect(route('admin.segnalazioni.show', $this->segnalazione->id))
        ->assertSessionHas('message', ['type' => 'error', 'message' => InoltriAlManutentore::SOLO_DALL_APP]);
    expect($dallApp->fresh())->not->toBeNull();
});

it('⚠️ chi non può modificare le segnalazioni non le gira, non toglie annotazioni e non legge la proposta', function () {
    $collaboratore = inoSoloLettura();
    $riga = SegnalazioneInoltro::create(['segnalazione_id' => $this->segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono',
        'esito_invio' => 'non_inviata', 'origine' => 'gestionale', 'creato_da' => $this->utente->id]);

    $this->actingAs($collaboratore)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email'])->assertForbidden();
    $this->actingAs($collaboratore)->delete(inoUrl($this->segnalazione, (string) $riga->id))->assertForbidden();
    $this->actingAs($collaboratore)->getJson(inoUrl($this->segnalazione, 'proposta'))->assertForbidden();

    Notification::assertNothingSent();
    expect(SegnalazioneInoltro::count())->toBe(1)->and($this->segnalazione->fresh()->stato)->toBe('aperta');

    // La scheda la apre: legge il registro, ma non riceve l'elenco fra cui scegliere.
    $this->actingAs($collaboratore)->get(route('admin.segnalazioni.show', $this->segnalazione->id))->assertOk()
        ->assertInertia(fn (AssertableInertia $pagina) => $pagina->where('puo_inoltrare', false)->where('fornitori_per_inoltro', [])->has('inoltri', 1));

    // Un condòmino, che nel pannello non entra, non arriva nemmeno alla rotta.
    $this->actingAs(User::factory()->create())->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email'])->assertForbidden();
});

it('la proposta dà il testo, l\'oggetto, se la posta è accesa e i contatti del fornitore', function () {
    $this->actingAs($this->utente)->getJson(inoUrl($this->segnalazione, 'proposta').'?fornitore_id='.$this->fornitore->id)
        ->assertOk()
        ->assertExactJson([
            'oggetto'      => 'Richiesta di intervento · Condominio Aurora · Perdita in cantina',
            'messaggio'    => "Buongiorno, l'amministratore del Condominio Aurora (Via dei Tigli 12 Frosinone) chiede un intervento.\n\nProblema: Perdita in cantina\nC'è acqua sotto la scala B.\n\nPersona da contattare sul posto: Anna Verdi (int. 3), tel. 333 1234567\n\nPer conferme o chiarimenti rispondere a questa email.",
            'posta_accesa' => true,
            'fornitore'    => ['id' => $this->fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => 'Idraulico', 'ha_email' => true, 'ha_telefono' => true,
                'email' => 'bianchi@prova.it', 'telefono' => '0775 000001', 'cellulare' => '333 0000001'],
        ]);

    config(['mail.default' => 'log']);
    $this->actingAs($this->utente)->getJson(inoUrl($this->segnalazione, 'proposta'))->assertOk()
        ->assertJsonPath('posta_accesa', false)->assertJsonPath('fornitore', null);

    $this->actingAs($this->utente)->getJson(inoUrl($this->segnalazione, 'proposta').'?fornitore_id=999999')->assertStatus(422)->assertJsonValidationErrors('fornitore_id');
});

it('la scheda della segnalazione porta il registro degli invii e l\'elenco dei fornitori per categoria e nome, senza i cessati', function () {
    $elettricisti = CategoriaFornitore::firstOrCreate(['name' => 'Elettricista']);
    Fornitore::forceCreate(['ragione_sociale' => 'Zeta Luce', 'categoria_id' => $elettricisti->id, 'cellulare' => '333 0000003']);
    Fornitore::forceCreate(['ragione_sociale' => 'alfa Idraulica', 'categoria_id' => $this->idraulici->id, 'email' => 'alfa@prova.it']);
    Fornitore::forceCreate(['ragione_sociale' => 'Senza Mestiere']);
    Fornitore::forceCreate(['ragione_sociale' => 'Ditta Cessata', 'categoria_id' => $this->idraulici->id, 'stato' => 'cessato']);

    $this->travelTo('2026-12-03 10:30:00');
    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?'])->assertRedirect();
    $riga = SegnalazioneInoltro::sole();

    $this->actingAs($this->utente)->get(route('admin.segnalazioni.show', $this->segnalazione->id))->assertOk()
        ->assertInertia(fn (AssertableInertia $pagina) => $pagina
            ->component('segnalazioni/SegnalazioniView')
            ->where('puo_inoltrare', true)
            ->where('inoltri', [[
                'id' => $riga->id, 'fornitore' => ['id' => $this->fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => 'Idraulico'],
                'canale' => 'email', 'esito_invio' => 'inviata', 'messaggio' => 'Può passare?', 'quando' => $riga->created_at->toIso8601String(),
                'da' => 'Giulia Prova', 'origine' => 'gestionale',
            ]])
            ->where('fornitori_per_inoltro', [
                ['id' => Fornitore::where('ragione_sociale', 'Zeta Luce')->value('id'), 'nome' => 'Zeta Luce', 'categoria' => 'Elettricista', 'ha_email' => false, 'ha_telefono' => true],
                ['id' => Fornitore::where('ragione_sociale', 'alfa Idraulica')->value('id'), 'nome' => 'alfa Idraulica', 'categoria' => 'Idraulico', 'ha_email' => true, 'ha_telefono' => false],
                ['id' => $this->fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => 'Idraulico', 'ha_email' => true, 'ha_telefono' => true],
                ['id' => Fornitore::where('ragione_sociale', 'Senza Mestiere')->value('id'), 'nome' => 'Senza Mestiere', 'categoria' => null, 'ha_email' => false, 'ha_telefono' => false],
            ]));

    expect($riga->created_at->toIso8601String())->toStartWith('2026-12-03T10:30:00');
});

describe('una segnalazione collegata all\'app dei condòmini', function () {
    beforeEach(function () {
        config(['agenti.webhook_url' => 'https://app.prova.it/kondo', 'agenti.webhook_segreto' => 'segreto-di-prova']);
        CollegamentoEsterno::create(['sorgente' => 'portineria', 'riferimento' => 'S-77', 'collegabile_type' => $this->segnalazione->getMorphClass(), 'collegabile_id' => $this->segnalazione->id]);
        Queue::fake();
    });

    $avvisi = fn () => Queue::pushed(AvvisaSistemaEsterno::class)->map(fn (AvvisaSistemaEsterno $a) => [$a->evento, $a->sorgente, $a->riferimento, $a->id])->all();

    it('⚠️ girarla fa partire UN avviso «è cambiata» verso l\'app: l\'app si rimette in pari e legge l\'annotazione', function () use ($avvisi) {
        $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?'])->assertRedirect();

        // Lo stato è cambiato (aperta → in lavorazione): l'avviso è uno, non due.
        expect($avvisi())->toBe([['segnalazione.cambiata', 'portineria', 'S-77', $this->segnalazione->id]]);
    });

    it('l\'avviso parte anche quando lo stato non cambia, e quando si toglie un\'annotazione', function () use ($avvisi) {
        $this->segnalazione->updateQuietly(['stato' => 'in lavorazione']);

        $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'whatsapp'])->assertRedirect();
        expect($avvisi())->toBe([['segnalazione.cambiata', 'portineria', 'S-77', $this->segnalazione->id]]);

        $this->actingAs($this->utente)->delete(inoUrl($this->segnalazione, (string) SegnalazioneInoltro::sole()->id))->assertRedirect();
        expect($avvisi())->toHaveCount(2)->and($avvisi()[1])->toBe(['segnalazione.cambiata', 'portineria', 'S-77', $this->segnalazione->id]);
    });

    it('una validazione fallita non avvisa nessuno', function () use ($avvisi) {
        $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'piccione'])->assertSessionHasErrors('canale');

        expect($avvisi())->toBe([]);
    });
});

it('una segnalazione non collegata non avvisa nessuno', function () {
    config(['agenti.webhook_url' => 'https://app.prova.it/kondo']);
    Queue::fake();

    $this->actingAs($this->utente)->post(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'telefono'])->assertRedirect();

    Queue::assertNotPushed(AvvisaSistemaEsterno::class);
});

describe('dal ponte degli assistenti (una chiave al posto del login)', function () {
    it('un assistente gira la segnalazione come dal pannello: la busta dice com\'è andata, e la scrittura è nel registro delle azioni', function () {
        $chiave = stoChiave($this->utente);

        $risposta = $this->withToken($chiave)->postJson(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?']);

        $risposta->assertOk()->assertJson([
            'ok' => true, 'stato' => 200, 'prova' => false, 'tipo' => 'esito', 'rimanda_a' => '/admin/segnalazioni/'.$this->segnalazione->id,
            'avvisi' => [['tipo' => 'success', 'testo' => 'Email mandata a Termoidraulica Bianchi (bianchi@prova.it).']],
        ]);
        Notification::assertSentOnDemandTimes(RichiestaInterventoNotification::class, 1);

        $azione = AzioneAgente::latest('id')->first();
        expect($azione->only(['metodo', 'percorso', 'rotta', 'stato', 'prova']))->toBe([
            'metodo' => 'POST', 'percorso' => inoUrl($this->segnalazione), 'rotta' => 'admin.segnalazioni.inoltri.store', 'stato' => 200, 'prova' => false,
        ])->and(SegnalazioneInoltro::sole()->creato_da)->toBe($this->utente->id);
    });

    it('legge la proposta come dati, e riceve la frase quando il fornitore non ha l\'email', function () {
        $chiave = stoChiave($this->utente);

        $this->withToken($chiave)->getJson(inoUrl($this->segnalazione, 'proposta').'?fornitore_id='.$this->fornitore->id)
            ->assertOk()->assertJsonPath('tipo', 'dati')->assertJsonPath('dati.fornitore.email', 'bianchi@prova.it')
            ->assertJsonPath('dati.oggetto', 'Richiesta di intervento · Condominio Aurora · Perdita in cantina');

        $senza = Fornitore::forceCreate(['ragione_sociale' => 'Pulizie Alba s.n.c.']);
        $this->withToken($chiave)->postJson(inoUrl($this->segnalazione), ['fornitore_id' => $senza->id, 'canale' => 'email'])
            ->assertStatus(422)->assertJsonPath('ok', false)
            ->assertJsonPath('errori.canale.0', 'Pulizie Alba s.n.c. non ha un\'email nella sua scheda: aggiungila nella scheda del fornitore, oppure avvisalo in un altro modo e scegli «L\'ho già avvisato io».');

        expect(AzioneAgente::latest('id')->first()->only(['rotta', 'stato', 'campi']))->toBe(['rotta' => 'admin.segnalazioni.inoltri.store', 'stato' => 422, 'campi' => 'canale']);
    });

    it('in prova (X-Kondo-Prova) dice che cosa farebbe e non lascia niente: né la riga, né l\'email, né lo stato', function () {
        $chiave = stoChiave($this->utente);

        $this->withToken($chiave)->withHeader('X-Kondo-Prova', '1')
            ->postJson(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email', 'messaggio' => 'Può passare?'])
            ->assertOk()->assertJsonPath('prova', true)->assertJsonPath('avvisi.0.testo', 'Email mandata a Termoidraulica Bianchi (bianchi@prova.it).');

        expect(SegnalazioneInoltro::count())->toBe(0)->and($this->segnalazione->fresh()->stato)->toBe('aperta');
    });

    it('una chiave di sola lettura legge la proposta ma non gira la segnalazione', function () {
        $chiave = stoChiave($this->utente, true);

        $this->withToken($chiave)->getJson(inoUrl($this->segnalazione, 'proposta'))->assertOk();
        $this->withToken($chiave)->postJson(inoUrl($this->segnalazione), ['fornitore_id' => $this->fornitore->id, 'canale' => 'email'])->assertForbidden();

        expect(SegnalazioneInoltro::count())->toBe(0);
    });
});

it('un fornitore con invii nel registro non si elimina, e la frase dice che cosa fare', function () {
    SegnalazioneInoltro::create(['segnalazione_id' => $this->segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono',
        'esito_invio' => 'non_inviata', 'origine' => 'gestionale', 'creato_da' => $this->utente->id]);

    $this->actingAs($this->utente)->delete(route('admin.fornitori.destroy', $this->fornitore->id))
        ->assertSessionHas('message', fn ($m) => $m['type'] === 'error' && str_contains($m['message'], 'sono state girate delle segnalazioni') && str_contains($m['message'], 'Cessato'));

    expect($this->fornitore->fresh())->not->toBeNull()->and(SegnalazioneInoltro::count())->toBe(1);
});

it('eliminata la segnalazione, i suoi invii se ne vanno con lei', function () {
    SegnalazioneInoltro::create(['segnalazione_id' => $this->segnalazione->id, 'fornitore_id' => $this->fornitore->id, 'canale' => 'telefono',
        'esito_invio' => 'non_inviata', 'origine' => 'gestionale', 'creato_da' => $this->utente->id]);

    $this->segnalazione->delete();

    expect(SegnalazioneInoltro::count())->toBe(0)->and($this->fornitore->fresh())->not->toBeNull();
});
