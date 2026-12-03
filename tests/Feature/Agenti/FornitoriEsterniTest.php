<?php

use App\Enums\Permission;
use App\Models\Anagrafica;
use App\Models\AzioneAgente;
use App\Models\CategoriaFornitore;
use App\Models\Fornitore;
use App\Models\User;
use Spatie\Permission\Models\Role as RuoloSpatie;

require_once __DIR__.'/../Storico/StoricoHelpers.php';

/*
 * I fornitori del gestionale per l'app dei condòmini e per gli assistenti (Web Pro Italia, 03/12/2026).
 *
 * UN REGISTRO SOLO, NEL GESTIONALE: l'elenco dei fornitori (i manutentori) è quello di KondoManager. L'app lo legge, ci
 * aggiunge un fornitore con pochi campi e corregge quei campi: tre funzioni piccole, che non toccano mai i dati fiscali
 * e bancari della scheda e non cancellano niente. Le chiamate passano dal ponte degli agenti, con una chiave, come fa
 * l'app (`agenti/esterni/fornitori`). Le stesse tre funzioni hanno anche un nome del pannello (`admin.fornitori.rapidi.*`),
 * con cui gli assistenti le trovano nel catalogo degli agenti. Tutti i nomi, gli indirizzi e i numeri sono finti.
 */

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->chiave = stoChiave($this->utente);
    $this->travelTo('2026-12-03 10:30:00');

    // Le categorie di serie non servono qui: ne restano due, per leggere la risposta intera.
    CategoriaFornitore::query()->delete();
    $this->idraulici = CategoriaFornitore::create(['name' => 'Idraulico']);
    $this->elettricisti = CategoriaFornitore::create(['name' => 'Elettricista']);
});

/** Un collaboratore che entra nel pannello ma non ha i permessi delle anagrafiche (quelli dei fornitori). */
function forSenzaAnagrafiche(): User
{
    $ruolo = RuoloSpatie::firstOrCreate(['name' => 'collaboratore', 'guard_name' => 'web']);
    $ruolo->syncPermissions([Permission::ACCESS_ADMIN_PANEL->value, Permission::VIEW_SEGNALAZIONI->value]);
    $utente = User::factory()->create();
    $utente->assignRole($ruolo);

    return $utente;
}

it('l\'elenco: i fornitori attivi per nome, con la categoria e i recapiti, e le categorie', function () {
    $bianchi = Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi', 'categoria_id' => $this->idraulici->id, 'telefono' => '0775 000001',
        'cellulare' => '333 0000001', 'email' => 'bianchi@prova.it', 'pec' => 'bianchi@pec.prova.it', 'note' => 'Reperibile anche il sabato.',
        'partita_iva' => '01234567890', 'iban_principale' => 'IT60X0542811101000000123456']);
    $alfa = Fornitore::forceCreate(['ragione_sociale' => 'alfa Luce']);
    Fornitore::forceCreate(['ragione_sociale' => 'Ditta Cessata', 'stato' => 'cessato']);
    Fornitore::forceCreate(['ragione_sociale' => 'Ditta Sospesa', 'stato' => 'sospeso']);

    $risposta = $this->withToken($this->chiave)->getJson('/agenti/esterni/fornitori');

    // La busta del ponte degli agenti e, dentro `dati`, la risposta della rotta. Niente partita IVA, niente IBAN.
    $risposta->assertOk()->assertExactJson([
        'ok' => true, 'stato' => 200, 'prova' => false, 'tipo' => 'dati',
        'dati' => [
            'fornitori' => [
                ['id' => $alfa->id, 'nome' => 'alfa Luce', 'categoria' => null, 'telefono' => null, 'cellulare' => null, 'email' => null, 'pec' => null,
                    'note' => null, 'stato' => 'attivo', 'aggiornato' => $alfa->fresh()->updated_at->toIso8601String()],
                ['id' => $bianchi->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => ['id' => $this->idraulici->id, 'nome' => 'Idraulico'], 'telefono' => '0775 000001',
                    'cellulare' => '333 0000001', 'email' => 'bianchi@prova.it', 'pec' => 'bianchi@pec.prova.it', 'note' => 'Reperibile anche il sabato.',
                    'stato' => 'attivo', 'aggiornato' => $bianchi->fresh()->updated_at->toIso8601String()],
            ],
            'categorie' => [['id' => $this->elettricisti->id, 'nome' => 'Elettricista'], ['id' => $this->idraulici->id, 'nome' => 'Idraulico']],
        ],
    ]);

    expect($risposta->getContent())->not->toContain('01234567890')->not->toContain('IT60X0542811101000000123456');
});

it('crea un fornitore con pochi campi: il resto della scheda prende i valori di serie del modulo completo', function () {
    $risposta = $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', [
        'nome' => '  Termoidraulica   Bianchi ', 'categoria_id' => $this->idraulici->id, 'telefono' => '0775 000001', 'cellulare' => '333 0000001',
        'email' => 'Bianchi@Prova.it', 'note' => 'Reperibile anche il sabato.',
        // Chiavi che da qui non si scrivono: si ignorano.
        'partita_iva' => '01234567890', 'iban_principale' => 'IT60X0542811101000000123456', 'stato' => 'cessato',
    ]);

    $fornitore = Fornitore::sole();
    $risposta->assertStatus(201)->assertExactJson([
        'ok' => true, 'stato' => 201, 'prova' => false, 'tipo' => 'dati',
        'dati' => [
            'fornitore' => ['id' => $fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => ['id' => $this->idraulici->id, 'nome' => 'Idraulico'],
                'telefono' => '0775 000001', 'cellulare' => '333 0000001', 'email' => 'bianchi@prova.it', 'pec' => null,
                'note' => 'Reperibile anche il sabato.', 'stato' => 'attivo', 'aggiornato' => $fornitore->updated_at->toIso8601String()],
            'gia_esistente' => false,
        ],
    ]);

    expect($fornitore->only(['ragione_sociale', 'modalita_pagamento_default', 'giorni_scadenza', 'stato', 'partita_iva', 'iban_principale']))->toBe([
        'ragione_sociale' => 'Termoidraulica Bianchi', 'modalita_pagamento_default' => 'bonifico', 'giorni_scadenza' => 30, 'stato' => 'attivo',
        'partita_iva' => null, 'iban_principale' => null,
    ]);

    $azione = AzioneAgente::latest('id')->first();
    expect($azione->only(['metodo', 'percorso', 'rotta', 'stato']))->toBe(['metodo' => 'POST', 'percorso' => '/agenti/esterni/fornitori', 'rotta' => 'agenti.esterni.fornitori.store', 'stato' => 201]);
});

it('⚠️ dalla creazione leggera la ritenuta resta DA DECIDERE: non soggetto, ma senza la data della decisione, e alla prima fattura il gestionale lo chiede', function () {
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'Termoidraulica Bianchi', 'telefono' => '0775 000001'])->assertStatus(201);
    $leggero = Fornitore::sole()->fresh();

    // Nasce «non soggetto», e nessuna delle cose che si dichiarano risulta dichiarata: niente date di decisione.
    expect($leggero->getAttributes())->toMatchArray([
        'ritenuta_decisa_il'           => null,
        'tipo_ritenuta'                => null,
        'natura_percipiente'           => null,
        'perc_ritenuta'                => null,
        'codice_tributo'               => null,
        'forfetario_dichiarato_il'     => null,
        'forfetario_riferimento'       => null,
        'provvigioni_dichiarazione_il' => null,
        'partita_iva'                  => null,
        'codice_fiscale'               => null,
        'iban_principale'              => null,
    ])->and((bool) $leggero->soggetto_ritenuta)->toBeFalse()
        ->and((bool) $leggero->regime_forfetario)->toBeFalse()
        ->and((bool) $leggero->provvigioni_base_ridotta)->toBeFalse()
        // I due valori di serie della base dati, gli stessi di un fornitore qualunque.
        ->and((bool) $leggero->residente_fiscale)->toBeTrue()
        ->and((float) $leggero->perc_imponibile_ritenuta)->toBe(100.0)
        // È il segnale che il gestionale guarda alla registrazione di una fattura (StoreFatturaRequest): la domanda arriva.
        ->and($leggero->posizioneRitenutaMaiDecisa())->toBeTrue();

    // Il confronto: dal modulo completo la decisione risulta presa, anche quando la risposta è «non soggetto».
    $this->withoutToken()->actingAs($this->utente)->post(route('admin.fornitori.store'), [
        'ragione_sociale' => 'Pulizie Alba', 'modalita_pagamento_default' => 'bonifico', 'giorni_scadenza' => 30,
    ])->assertSessionHasNoErrors();
    $completo = Fornitore::where('ragione_sociale', 'Pulizie Alba')->sole();

    expect($completo->ritenuta_decisa_il)->not->toBeNull()->and($completo->posizioneRitenutaMaiDecisa())->toBeFalse();

    // Correggere un recapito dalla modifica leggera non è pronunciarsi sulla ritenuta: resta da decidere.
    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$leggero->id}", ['telefono' => '0775 111111', 'nome' => 'Termoidraulica Bianchi s.r.l.'])->assertOk();
    expect($leggero->fresh()->ritenuta_decisa_il)->toBeNull()->and($leggero->fresh()->posizioneRitenutaMaiDecisa())->toBeTrue();
});

it('basta il nome', function () {
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'Pulizie Alba'])
        ->assertStatus(201)->assertJsonPath('dati.fornitore.nome', 'Pulizie Alba')->assertJsonPath('dati.fornitore.categoria', null)->assertJsonPath('dati.gia_esistente', false);

    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => '   '])->assertStatus(422)->assertJsonPath('errori.nome.0', 'Il nome del fornitore è obbligatorio.');
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['telefono' => '0775 000001'])->assertStatus(422)->assertJsonPath('errori.nome.0', 'Il nome del fornitore è obbligatorio.');
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta', 'categoria_id' => 999999])->assertStatus(422)
        ->assertJsonPath('errori.categoria_id.0', 'Questa categoria non c\'è fra le categorie dei fornitori del gestionale.');

    expect(Fornitore::count())->toBe(1);
});

it('⚠️ un nome che c\'è già (senza badare a maiuscole e spazi doppi) non crea un doppione: torna quello che c\'è, com\'è', function () {
    $esistente = Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi', 'email' => 'bianchi@prova.it', 'telefono' => '0775 000001', 'categoria_id' => $this->idraulici->id]);

    $risposta = $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', [
        'nome' => '  termoidraulica   BIANCHI ', 'telefono' => '0775 999999', 'email' => 'bianchi@prova.it', 'categoria_id' => $this->elettricisti->id,
    ]);

    $risposta->assertOk()->assertExactJson([
        'ok' => true, 'stato' => 200, 'prova' => false, 'tipo' => 'dati',
        'dati' => [
            'fornitore' => ['id' => $esistente->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => ['id' => $this->idraulici->id, 'nome' => 'Idraulico'],
                'telefono' => '0775 000001', 'cellulare' => null, 'email' => 'bianchi@prova.it', 'pec' => null, 'note' => null, 'stato' => 'attivo',
                'aggiornato' => $esistente->fresh()->updated_at->toIso8601String()],
            'gia_esistente' => true,
        ],
    ]);

    expect(Fornitore::count())->toBe(1)->and($esistente->fresh()->telefono)->toBe('0775 000001');

    // Anche un fornitore cessato conta: non se ne crea un secondo con lo stesso nome, e la risposta dice che è cessato.
    Fornitore::forceCreate(['ragione_sociale' => 'Vecchia Ditta', 'stato' => 'cessato']);
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'vecchia ditta'])
        ->assertOk()->assertJsonPath('dati.gia_esistente', true)->assertJsonPath('dati.fornitore.stato', 'cessato');
    expect(Fornitore::count())->toBe(2);
});

it('un\'email già usata altrove si rifiuta con la frase che dice dove', function () {
    Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi', 'email' => 'bianchi@prova.it']);
    Anagrafica::forceCreate(['nome' => 'Anna Verdi', 'email' => 'anna@prova.it', 'indirizzo' => 'Via Roma 1']);

    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta', 'email' => 'BIANCHI@prova.it'])
        ->assertStatus(422)->assertJsonPath('ok', false)->assertJsonPath('errori.email.0', 'Questo indirizzo email è già in uso: risulta su un altro fornitore.');
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta', 'email' => 'anna@prova.it'])
        ->assertStatus(422)->assertJsonPath('errori.email.0', 'Questo indirizzo email è già in uso: risulta su un\'anagrafica.');
    $this->withToken($this->chiave)->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta', 'email' => 'non-una-email'])
        ->assertStatus(422)->assertJsonPath('errori.email.0', 'L\'email del fornitore non è un indirizzo valido.');

    expect(Fornitore::count())->toBe(1);
});

it('⚠️ la modifica tocca solo le chiavi mandate: IBAN, partita IVA, ritenute e stato restano come sono', function () {
    $fornitore = Fornitore::forceCreate([
        'ragione_sociale' => 'Termoidraulica Bianchi', 'categoria_id' => $this->idraulici->id, 'telefono' => '0775 000001', 'cellulare' => '333 0000001',
        'email' => 'bianchi@prova.it', 'pec' => 'bianchi@pec.prova.it', 'note' => 'Reperibile anche il sabato.',
        'partita_iva' => '01234567890', 'codice_fiscale' => 'TRMBNC80A01D810X', 'iban_principale' => 'IT60X0542811101000000123456',
        'soggetto_ritenuta' => true, 'perc_ritenuta' => 20, 'codice_tributo' => '1040', 'giorni_scadenza' => 60, 'modalita_pagamento_default' => 'ri.ba',
        'indirizzo' => 'Via dei Tigli 12', 'stato' => 'sospeso',
    ]);
    $prima = $fornitore->fresh()->getAttributes();
    $this->travelTo('2026-12-04 09:00:00');

    $risposta = $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", [
        'telefono' => '0775 111111', 'note' => null,
        // Chiavi che da qui non si scrivono: si ignorano, non danno errore.
        'partita_iva' => '99999999999', 'iban_principale' => 'IT00X0000000000000000000000', 'soggetto_ritenuta' => false, 'stato' => 'attivo', 'pec' => 'altra@pec.prova.it',
    ]);

    $dopo = $fornitore->fresh();
    $risposta->assertOk()->assertExactJson([
        'ok' => true, 'stato' => 200, 'prova' => false, 'tipo' => 'dati',
        'dati' => ['fornitore' => ['id' => $fornitore->id, 'nome' => 'Termoidraulica Bianchi', 'categoria' => ['id' => $this->idraulici->id, 'nome' => 'Idraulico'],
            'telefono' => '0775 111111', 'cellulare' => '333 0000001', 'email' => 'bianchi@prova.it', 'pec' => 'bianchi@pec.prova.it', 'note' => null,
            'stato' => 'sospeso', 'aggiornato' => $dopo->updated_at->toIso8601String()]],
    ]);

    // Sono cambiati il telefono e le note (più la data di modifica), e nient'altro.
    $cambiate = array_keys(array_diff_assoc(array_map('strval', array_map(fn ($v) => $v ?? '∅', $dopo->getAttributes())), array_map('strval', array_map(fn ($v) => $v ?? '∅', $prima))));
    expect($cambiate)->toEqualCanonicalizing(['telefono', 'note', 'updated_at'])
        ->and($dopo->iban_principale)->toBe('IT60X0542811101000000123456')
        ->and($dopo->partita_iva)->toBe('01234567890')
        ->and((bool) $dopo->soggetto_ritenuta)->toBeTrue();

    // Il nome, la categoria (anche vuota) e l'email si cambiano allo stesso modo, una chiave alla volta.
    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['nome' => 'Termoidraulica  Bianchi s.r.l.', 'categoria_id' => null, 'email' => 'Nuova@Prova.it'])
        ->assertOk()->assertJsonPath('dati.fornitore.nome', 'Termoidraulica Bianchi s.r.l.')->assertJsonPath('dati.fornitore.categoria', null)->assertJsonPath('dati.fornitore.email', 'nuova@prova.it');
    expect($fornitore->fresh()->cellulare)->toBe('333 0000001')->and($fornitore->fresh()->iban_principale)->toBe('IT60X0542811101000000123456');

    // Un corpo vuoto non cambia niente.
    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", [])->assertOk()->assertJsonPath('dati.fornitore.telefono', '0775 111111');
});

it('la modifica rifiuta il nome di un altro fornitore, un\'email già usata e un fornitore che non c\'è', function () {
    $fornitore = Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi', 'email' => 'bianchi@prova.it']);
    Fornitore::forceCreate(['ragione_sociale' => 'Pulizie Alba', 'email' => 'alba@prova.it']);

    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['nome' => 'pulizie  alba'])
        ->assertStatus(422)->assertJsonPath('errori.nome.0', 'C\'è già un altro fornitore con questo nome: «Pulizie Alba».');
    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['email' => 'alba@prova.it'])
        ->assertStatus(422)->assertJsonPath('errori.email.0', 'Questo indirizzo email è già in uso: risulta su un altro fornitore.');
    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['nome' => ''])
        ->assertStatus(422)->assertJsonPath('errori.nome.0', 'Il nome del fornitore non può restare vuoto.');

    // Il suo stesso nome e la sua stessa email non sono doppioni.
    $this->withToken($this->chiave)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['nome' => 'TERMOIDRAULICA Bianchi', 'email' => 'bianchi@prova.it'])
        ->assertOk()->assertJsonPath('dati.fornitore.nome', 'TERMOIDRAULICA Bianchi');

    $this->withToken($this->chiave)->putJson('/agenti/esterni/fornitori/999999', ['telefono' => '0775 000001'])->assertNotFound();
});

it('⚠️ da qui non si cancella niente', function () {
    $fornitore = Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi']);

    $this->withToken($this->chiave)->deleteJson("/agenti/esterni/fornitori/{$fornitore->id}")->assertStatus(405);

    expect($fornitore->fresh())->not->toBeNull();
});

it('⚠️ valgono i permessi dei fornitori del pannello, e una chiave di sola lettura legge e basta', function () {
    $fornitore = Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi', 'telefono' => '0775 000001']);

    $senzaPermessi = stoChiave(forSenzaAnagrafiche());
    $this->withToken($senzaPermessi)->getJson('/agenti/esterni/fornitori')->assertForbidden();
    $this->withToken($senzaPermessi)->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta'])->assertForbidden();
    $this->withToken($senzaPermessi)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['telefono' => '0775 999999'])->assertForbidden();

    $solaLettura = stoChiave($this->utente, true);
    $this->withToken($solaLettura)->getJson('/agenti/esterni/fornitori')->assertOk()->assertJsonCount(1, 'dati.fornitori');
    $this->withToken($solaLettura)->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta'])->assertForbidden();
    $this->withToken($solaLettura)->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['telefono' => '0775 999999'])->assertForbidden();

    expect(Fornitore::count())->toBe(1)->and($fornitore->fresh()->telefono)->toBe('0775 000001');
});

it('senza chiave e senza login non si entra, e una chiave sbagliata è rifiutata', function () {
    $fornitore = Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi']);

    $this->getJson('/agenti/esterni/fornitori')->assertUnauthorized();
    $this->postJson('/agenti/esterni/fornitori', ['nome' => 'Nuova Ditta'])->assertUnauthorized();
    $this->putJson("/agenti/esterni/fornitori/{$fornitore->id}", ['telefono' => '0775 999999'])->assertUnauthorized();
    $this->withToken('kag_'.str_repeat('x', 48))->getJson('/agenti/esterni/fornitori')->assertUnauthorized();

    expect(Fornitore::count())->toBe(1);
});

describe('per gli assistenti: le stesse funzioni con un nome del pannello, nel catalogo degli agenti', function () {
    it('⚠️ il catalogo elenca le tre funzioni dei fornitori rapidi e le tre degli invii al manutentore, con i loro campi', function () {
        $rotte = collect($this->withToken($this->chiave)->getJson('/agenti/catalogo')->assertOk()->json('dati.rotte'))->keyBy('nome');

        // Le rotte `agenti.*` (quelle dell'app) nel catalogo non ci sono: per questo servono i nomi del pannello.
        expect($rotte->keys()->filter(fn ($n) => str_starts_with($n, 'agenti.'))->all())->toBe([]);

        expect($rotte['admin.fornitori.rapidi.index'])->toMatchArray(['metodi' => ['GET'], 'percorso' => '/admin/fornitori-rapidi', 'scrive' => false, 'consentita' => true])
            ->and($rotte['admin.fornitori.rapidi.store'])->toMatchArray([
                'metodi' => ['POST'], 'percorso' => '/admin/fornitori-rapidi', 'scrive' => true, 'consentita' => true, 'modulo' => 'CreaFornitoreRapidoRequest',
                'campi' => [
                    'nome' => ['required', 'string', 'max:255'], 'categoria_id' => ['nullable', 'integer', 'exists:categorie_fornitore,id'],
                    'telefono' => ['nullable', 'string', 'max:50'], 'cellulare' => ['nullable', 'string', 'max:50'],
                    'email' => ['nullable', 'email', 'max:255'], 'note' => ['nullable', 'string', 'max:10000'],
                ],
            ])
            ->and($rotte['admin.fornitori.rapidi.update'])->toMatchArray([
                'metodi' => ['PUT'], 'percorso' => '/admin/fornitori-rapidi/{fornitore}', 'parametri' => ['fornitore'], 'scrive' => true, 'modulo' => 'AggiornaFornitoreRapidoRequest',
            ])
            ->and(array_keys($rotte['admin.fornitori.rapidi.update']['campi']))->toBe(['nome', 'categoria_id', 'telefono', 'cellulare', 'email', 'note']);

        // In modifica nessun campo è obbligatorio: cambiano solo quelli mandati.
        foreach ($rotte['admin.fornitori.rapidi.update']['campi'] as $regole) {
            expect($regole)->toContain('sometimes')->not->toContain('required');
        }

        expect($rotte['admin.segnalazioni.inoltri.store'])->toMatchArray([
            'metodi' => ['POST'], 'percorso' => '/admin/segnalazioni/{segnalazione}/inoltri', 'parametri' => ['segnalazione'], 'scrive' => true, 'consentita' => true,
            'modulo' => 'InoltraSegnalazioneRequest',
            'campi' => [
                // «controllo» = la regola che accetta solo un fornitore attivo
                'fornitore_id' => ['required', 'integer', 'exists:fornitori,id', 'controllo'],
                'canale' => ['required', 'string', 'in:"email","whatsapp","telefono","pec","a_voce","altro"'],
                'messaggio' => ['nullable', 'string', 'max:5000'],
                'invia_email' => ['nullable', 'boolean'],
            ],
        ])
            ->and($rotte['admin.segnalazioni.inoltri.destroy'])->toMatchArray(['metodi' => ['DELETE'], 'percorso' => '/admin/segnalazioni/{segnalazione}/inoltri/{inoltro}', 'parametri' => ['segnalazione', 'inoltro'], 'scrive' => true])
            ->and($rotte['admin.segnalazioni.inoltri.proposta'])->toMatchArray(['metodi' => ['GET'], 'percorso' => '/admin/segnalazioni/{segnalazione}/inoltri/proposta', 'parametri' => ['segnalazione'], 'scrive' => false]);

        // Una chiave di sola lettura legge l'elenco e la proposta, e non scrive.
        $sola = collect($this->withToken(stoChiave($this->utente, true))->getJson('/agenti/catalogo')->assertOk()->json('dati.rotte'))->keyBy('nome');
        expect($sola['admin.fornitori.rapidi.index']['consentita'])->toBeTrue()
            ->and($sola['admin.segnalazioni.inoltri.proposta']['consentita'])->toBeTrue()
            ->and($sola['admin.fornitori.rapidi.store']['consentita'])->toBeFalse()
            ->and($sola['admin.fornitori.rapidi.update']['consentita'])->toBeFalse()
            ->and($sola['admin.segnalazioni.inoltri.store']['consentita'])->toBeFalse();
    });

    it('con i nomi del pannello un assistente legge, aggiunge e corregge come fa l\'app, e le scritture sono nel registro delle azioni', function () {
        $this->withToken($this->chiave)->postJson(route('admin.fornitori.rapidi.store', [], false), ['nome' => 'Termoidraulica Bianchi', 'categoria_id' => $this->idraulici->id, 'email' => 'bianchi@prova.it'])
            ->assertStatus(201)->assertJsonPath('tipo', 'dati')->assertJsonPath('dati.gia_esistente', false)->assertJsonPath('dati.fornitore.categoria.nome', 'Idraulico');
        $fornitore = Fornitore::sole();

        $this->withToken($this->chiave)->postJson('/admin/fornitori-rapidi', ['nome' => 'termoidraulica  bianchi'])->assertOk()->assertJsonPath('dati.gia_esistente', true)->assertJsonPath('dati.fornitore.id', $fornitore->id);

        $this->withToken($this->chiave)->putJson("/admin/fornitori-rapidi/{$fornitore->id}", ['cellulare' => '333 0000001'])
            ->assertOk()->assertJsonPath('dati.fornitore.cellulare', '333 0000001')->assertJsonPath('dati.fornitore.email', 'bianchi@prova.it');

        $this->withToken($this->chiave)->getJson('/admin/fornitori-rapidi')
            ->assertOk()->assertJsonCount(1, 'dati.fornitori')->assertJsonPath('dati.fornitori.0.nome', 'Termoidraulica Bianchi')->assertJsonCount(2, 'dati.categorie');

        expect(AzioneAgente::orderBy('id')->get()->map(fn ($a) => [$a->metodo, $a->rotta, $a->stato])->all())->toBe([
            ['POST', 'admin.fornitori.rapidi.store', 201],
            ['POST', 'admin.fornitori.rapidi.store', 200],
            ['PUT', 'admin.fornitori.rapidi.update', 200],
        ])->and($fornitore->fresh()->posizioneRitenutaMaiDecisa())->toBeTrue();

        // Il dettaglio di una funzione, con il fornitore vero: gli stessi campi.
        $this->withToken($this->chiave)->getJson('/agenti/catalogo?rotta=admin.fornitori.rapidi.update&parametri[fornitore]='.$fornitore->id)
            ->assertOk()->assertJsonPath('dati.url', "/admin/fornitori-rapidi/{$fornitore->id}")->assertJsonPath('dati.campi.telefono', ['sometimes', 'nullable', 'string', 'max:50']);
    });

    it('dal pannello valgono gli stessi permessi, e una persona con il login riceve lo stesso JSON', function () {
        Fornitore::forceCreate(['ragione_sociale' => 'Termoidraulica Bianchi']);

        $this->actingAs(forSenzaAnagrafiche())->getJson('/admin/fornitori-rapidi')->assertForbidden();
        $this->actingAs($this->utente)->getJson('/admin/fornitori-rapidi')->assertOk()->assertJsonPath('fornitori.0.nome', 'Termoidraulica Bianchi')->assertJsonStructure(['fornitori', 'categorie']);
        // La scheda del fornitore resta al suo indirizzo: «fornitori-rapidi» non è l'id di un fornitore.
        $this->actingAs($this->utente)->deleteJson('/admin/fornitori-rapidi/1')->assertStatus(405);
    });
});
