<?php

/**
 * Il compito «Pagare <fornitore> (<condominio>)» della casella ha senso solo per un documento che ha qualcosa da pagare
 * (Web Pro Italia, 24/11/2026). Visto nel gestionale di uno studio: fra 117 compiti aperti, cinque di note di credito e
 * tre di fatture già stornate, pregresse caricate e stornate da un agente attraverso il ponte. Il ponte usa le rotte del
 * pannello, quindi qui lo storno passa dalla rotta, per la fattura normale e per la pregressa.
 *
 * - La nota di credito, e il documento con un netto a zero o a credito, non ricevono il compito.
 * - Lo storno chiude il compito della fattura (completato, con il perché); eliminare la nota dello storno lo riapre.
 * - L'eliminazione di una fattura chiude il suo compito.
 * - `kondomanager:riallinea-compiti-pagamento` chiude quelli lasciati aperti dalle versioni di prima, lascia aperti quelli
 *   giusti, non tocca gli altri tipi, rilanciato non cambia niente; con --prova non scrive.
 *
 * `FatturaRegistrata` è finta in `setupPagamentiService()`: il listener si esegue a mano, come farebbe il worker.
 */

use App\Enums\Role as Ruolo;
use App\Events\Gestionale\FatturaRegistrata;
use App\Listeners\Gestionale\SyncScadenziarioWithFattura;
use App\Models\CategoriaEvento;
use App\Models\Evento;
use App\Models\Gestionale\FatturaPassiva;
use App\Models\User;
use App\Services\Gestionale\CompitiPagamentoFornitore;
use App\Services\Gestionale\InboxService;
use App\Services\System\SystemFinalizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/GestionaleTestHelpers.php';

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $permesso = Permission::firstOrCreate(['name' => 'Accesso pannello amministratore', 'guard_name' => 'web']);
    $ruolo = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $ruolo->givePermissionTo($permesso);

    $this->user = User::factory()->create();
    $this->user->assignRole($ruolo);

    CategoriaEvento::firstOrCreate(['name' => 'Scadenze amministrative'], ['description' => 'Test']);
});

/** Il listener vero, come lo eseguirebbe il worker dopo la registrazione. */
function cpfListener(FatturaPassiva $fattura, int $userId): void
{
    (new SyncScadenziarioWithFattura())->handle(new FatturaRegistrata($fattura, $userId));
}

/** Il «Pagare» di un documento (aperto o chiuso), o null. */
function cpfCompito(FatturaPassiva|int $fattura): ?Evento
{
    $id = $fattura instanceof FatturaPassiva ? $fattura->id : $fattura;

    return Evento::where('meta->type', 'pagamento_fornitore')->where('meta->context->fattura_id', $id)->first();
}

/** Un «Pagare» com'era scritto dalle versioni di prima, per qualunque documento: aperto, da fare. */
function cpfCompitoVecchio(int $fatturaId, string $numero, int $condominioId, int $userId, string $scadenza = '2026-01-10'): Evento
{
    $inizio = \Illuminate\Support\Carbon::parse($scadenza)->setTime(9, 0);
    $evento = Evento::create([
        'title' => "Pagare Fornitore Test Srl (Condominio)",
        'start_time' => $inizio,
        'end_time' => $inizio->copy()->addHour(),
        'created_by' => $userId,
        'description' => "Scadenza fattura n. {$numero}.",
        'category_id' => CategoriaEvento::where('name', 'Scadenze amministrative')->value('id'),
        'visibility' => 'hidden',
        'is_approved' => true,
        'meta' => [
            'type' => 'pagamento_fornitore',
            'requires_action' => true,
            'is_completed' => false,
            'numero_documento' => $numero,
            'titolo_azione' => 'Registra pagamento',
            'context' => ['fattura_id' => $fatturaId, 'fornitore_id' => 1],
        ],
    ]);
    $evento->condomini()->attach($condominioId);

    return $evento;
}

/** Storna dalla rotta, come il pannello e come il ponte degli agenti, e restituisce la nota nata dallo storno. */
function cpfStorna($condominio, FatturaPassiva $fattura, User $user): FatturaPassiva
{
    test()->actingAs($user)
        ->post(route('admin.gestionale.fatture.storno', [$condominio, $fattura]))
        ->assertSessionHasNoErrors();

    $nota = FatturaPassiva::find($fattura->fresh()->dati_extra['stornata_da_id'] ?? 0);
    expect($nota)->not->toBeNull('lo storno non ha generato la nota di credito');

    return $nota;
}

function cpfPregressa(array $ctx, string $numero): FatturaPassiva
{
    return registraFatturaServiceTest($ctx, [
        'numero_documento' => $numero,
        'data_documento' => '2025-11-30',
        'data_scadenza' => '2025-12-31',
        'is_pregresso' => true,
        'imponibile_pregresso' => 500.00,
        'aliquota_iva_pregressa' => 22,
        'righe' => [],
    ]);
}

function cpfAperto(?Evento $compito): bool
{
    $compito?->refresh();

    return $compito !== null && $compito->is_completed === false && ($compito->meta['requires_action'] ?? false) === true;
}

/** Ogni riga di `eventi`, com'è a database: per dire «non è cambiato niente». */
function cpfFotoEventi(): array
{
    return DB::table('eventi')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
}

// ─── Nessun «Pagare» per chi non ha niente da pagare ──────────────────────────────────────────────

it('una fattura da pagare riceve il suo «Pagare», aperto — la premessa', function () {
    $ctx = setupPagamentiService();
    $fattura = registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-PREMESSA']);
    cpfListener($fattura, $this->user->id);

    expect(cpfAperto(cpfCompito($fattura)))->toBeTrue();
});

it('una nota di credito non riceve un «Pagare»', function () {
    $ctx = setupPagamentiService();
    $nota = registraFatturaServiceTest($ctx, ['numero_documento' => 'NC-FORN-1', 'tipo_documento' => 'nota_credito']);
    expect($nota->netto_a_pagare)->toBeLessThan(0);

    cpfListener($nota, $this->user->id);

    expect(cpfCompito($nota))->toBeNull();
});

it('una fattura con il netto a credito non riceve un «Pagare»', function () {
    $ctx = setupPagamentiService();
    [, , , , , $capitolo] = $ctx;
    // La bolletta in cui il conguaglio a credito supera il consumo: un documento di tipo «fattura» che vale meno di zero.
    $fattura = registraFatturaServiceTest($ctx, [
        'numero_documento' => 'FT-A-CREDITO',
        'righe' => [
            ['descrizione' => 'Consumo', 'importo_imponibile' => 50, 'aliquota_iva' => 22, 'conto_id' => $capitolo->id, 'is_sopravvenienza' => false],
            ['descrizione' => 'Conguaglio a credito', 'importo_imponibile' => -100, 'aliquota_iva' => 22, 'conto_id' => $capitolo->id, 'is_sopravvenienza' => false],
        ],
    ]);
    expect($fattura->tipo_documento)->toBe('fattura')->and($fattura->netto_a_pagare)->toBeLessThan(0);

    cpfListener($fattura, $this->user->id);

    expect(cpfCompito($fattura))->toBeNull();
});

// ─── Lo storno chiude il «Pagare» ─────────────────────────────────────────────────────────────────

it('lo storno chiude il «Pagare» della fattura, e la nota nata dallo storno non ne ha uno aperto', function (string $tipo) {
    $ctx = setupPagamentiService();
    [$condominio] = $ctx;
    $fattura = $tipo === 'pregressa'
        ? cpfPregressa($ctx, 'FT-PREG-STORNO')
        : registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-NORM-STORNO']);
    cpfListener($fattura, $this->user->id);
    expect(cpfAperto(cpfCompito($fattura)))->toBeTrue();

    $nota = cpfStorna($condominio, $fattura, $this->user);
    // La registrazione della nota passa dallo stesso listener: il worker la esegue dopo lo storno.
    cpfListener($nota, $this->user->id);

    $compito = cpfCompito($fattura)->refresh();
    expect($compito->is_completed)->toBeTrue()
        ->and($compito->completed_at)->not->toBeNull()
        ->and($compito->meta['requires_action'])->toBeFalse()
        ->and($compito->meta['is_completed'])->toBeTrue()
        ->and($compito->meta['chiuso_perche'])->toBe('stornata')
        ->and($compito->note)->toContain('la fattura è stata stornata con la nota di credito n. ' . $nota->numero_protocollo);

    expect(cpfCompito($nota))->toBeNull()
        ->and(InboxService::getCounts()['all'])->toBe(0);
})->with(['normale', 'pregressa']);

it('eliminando la nota dello storno la fattura torna da pagare e il suo «Pagare» si riapre', function () {
    $ctx = setupPagamentiService();
    [$condominio] = $ctx;
    $fattura = registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-RESURREZIONE']);
    cpfListener($fattura, $this->user->id);
    $nota = cpfStorna($condominio, $fattura, $this->user);
    expect(cpfAperto(cpfCompito($fattura)))->toBeFalse();

    $this->actingAs($this->user)
        ->delete(route('admin.gestionale.fatture.destroy', [$condominio, $nota]))
        ->assertSessionHasNoErrors();

    expect(FatturaPassiva::find($nota->id))->toBeNull()
        ->and($fattura->fresh()->stato_pagamento->value)->toBe('aperta');

    $compito = cpfCompito($fattura)->refresh();
    expect(cpfAperto($compito))->toBeTrue()
        ->and($compito->completed_at)->toBeNull()
        ->and($compito->meta)->not->toHaveKey('chiuso_perche')
        ->and($compito->note)->toContain('Riaperto da solo');
});

it('un «Pagare» chiuso a mano dall\'amministratore non si riapre da solo', function () {
    $ctx = setupPagamentiService();
    $fattura = registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-CHIUSO-A-MANO']);
    cpfListener($fattura, $this->user->id);
    cpfCompito($fattura)->update(['is_completed' => true, 'completed_at' => now()]);

    // Una modifica qualunque della fattura, che resta da pagare.
    $fattura->update(['netto_a_pagare' => $fattura->netto_a_pagare + 100]);

    expect(cpfCompito($fattura)->is_completed)->toBeTrue();
});

it('eliminando una fattura il suo «Pagare» si chiude', function () {
    $ctx = setupPagamentiService();
    [$condominio] = $ctx;
    $fattura = registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-DA-ELIMINARE']);
    cpfListener($fattura, $this->user->id);
    $compitoId = cpfCompito($fattura)->id;

    $this->actingAs($this->user)
        ->delete(route('admin.gestionale.fatture.destroy', [$condominio, $fattura]))
        ->assertSessionHasNoErrors();

    expect(FatturaPassiva::find($fattura->id))->toBeNull();
    $compito = Evento::find($compitoId);
    expect($compito)->not->toBeNull('il compito non si cancella: si completa')
        ->and($compito->is_completed)->toBeTrue()
        ->and($compito->meta['chiuso_perche'])->toBe('eliminata');
});

it('il «Pagare» si chiude quando una modifica porta il netto a zero, qualunque sia la strada', function () {
    $ctx = setupPagamentiService();
    $fattura = registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-NETTO-ZERO']);
    cpfListener($fattura, $this->user->id);

    $fattura->update(['netto_a_pagare' => 0]);

    expect(cpfCompito($fattura)->is_completed)->toBeTrue()
        ->and(cpfCompito($fattura)->meta['chiuso_perche'])->toBe('netto_non_positivo');
});

it('lo storno di una compensazione riapre il «Pagare» della fattura, non quello della nota di credito', function () {
    $ctx = setupPagamentiService();
    [$condominio] = $ctx;
    $fattura = registraFatturaServiceTest($ctx, ['numero_documento' => 'FT-COMPENSATA']);
    cpfListener($fattura, $this->user->id);
    $nota = registraFatturaServiceTest($ctx, ['numero_documento' => 'NC-FORN-COMP', 'tipo_documento' => 'nota_credito']);
    // Il «Pagare» che le versioni di prima davano alla nota, già chiuso dal riallineamento.
    $compitoNota = cpfCompitoVecchio($nota->id, $nota->numero_documento, $condominio->id, $this->user->id);
    $this->artisan('kondomanager:riallinea-compiti-pagamento')->assertSuccessful();
    expect($compitoNota->refresh()->is_completed)->toBeTrue();

    $servizio = app(\App\Services\Gestionale\PagamentoFornitoreService::class);
    $pagamento = $servizio->registraPagamento(datiPagamento($ctx, $fattura, ['allocazioni' => [
        ['fattura_id' => $fattura->id, 'tipo' => \App\Enums\TipoAllocazioneFattura::COMPENSAZIONE->value, 'importo_allocato_cents' => $fattura->netto_a_pagare],
        ['fattura_id' => $nota->id, 'tipo' => \App\Enums\TipoAllocazioneFattura::COMPENSAZIONE->value, 'importo_allocato_cents' => $fattura->netto_a_pagare],
    ]]));
    $ascoltatore = new \App\Listeners\Gestionale\SyncScadenziarioWithPagamento();
    $ascoltatore->handlePagamentoRegistrato(new \App\Events\Gestionale\PagamentoRegistrato($pagamento));
    expect(cpfAperto(cpfCompito($fattura)))->toBeFalse();

    $servizio->stornaPagamento($pagamento, 'Compensazione sbagliata');
    $ascoltatore->handlePagamentoStornato(new \App\Events\Gestionale\PagamentoStornato($pagamento, 'Compensazione sbagliata'));

    expect(cpfAperto(cpfCompito($fattura)))->toBeTrue('la fattura è di nuovo da pagare')
        ->and($compitoNota->refresh()->is_completed)->toBeTrue('per la nota di credito non c\'è niente da pagare');
});

// ─── Il riallineamento dei compiti lasciati aperti dalle versioni di prima ─────────────────────────

/**
 * I compiti come li lasciavano le versioni di prima. Gli stati si scrivono con `DB::table`, cioè senza passare dal
 * modello: così l'osservatore non li chiude subito, come non c'era prima di questa versione.
 *
 * @return array<string, Evento>
 */
function cpfScenarioVecchio(array $ctx, int $userId): array
{
    [$condominio, , , , , $capitolo] = $ctx;
    $c = [];
    $fattura = fn (string $numero, array $extra = []) => registraFatturaServiceTest($ctx, array_merge(['numero_documento' => $numero], $extra));

    $f = $fattura('FT-APERTA-SCADUTA', ['data_scadenza' => '2026-01-10']);
    $c['aperta_scaduta'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId, '2026-01-10');

    $f = $fattura('FT-APERTA-FUTURA', ['data_scadenza' => now()->addDays(30)->format('Y-m-d')]);
    $c['aperta_futura'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId, now()->addDays(30)->format('Y-m-d'));

    $f = $fattura('FT-PARZIALE');
    DB::table('fatture_passive')->where('id', $f->id)->update(['stato_pagamento' => 'parziale']);
    $c['parziale'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId);

    $f = $fattura('FT-STORNATA');
    DB::table('fatture_passive')->where('id', $f->id)->update(['stato_pagamento' => 'stornata', 'dati_extra' => json_encode(['is_stornata' => true])]);
    $c['stornata'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId);
    $c['altro_tipo'] = Evento::create([
        'title' => 'Convocare Assemblea - Sforo Urgente', 'start_time' => now()->subDay(), 'end_time' => now(), 'created_by' => $userId,
        'visibility' => 'hidden', 'is_approved' => true,
        'meta' => ['type' => 'convocazione_urgenza', 'requires_action' => true, 'context' => ['fattura_id' => $f->id]],
    ]);
    $c['gia_chiuso'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId);
    DB::table('eventi')->where('id', $c['gia_chiuso']->id)->update(['is_completed' => true, 'completed_at' => now()->subWeek()]);

    $f = $fattura('NC-VECCHIA', ['tipo_documento' => 'nota_credito']);
    $c['nota_credito'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId);

    $f = $fattura('FT-A-CREDITO-VECCHIA', ['righe' => [
        ['descrizione' => 'Consumo', 'importo_imponibile' => 50, 'aliquota_iva' => 22, 'conto_id' => $capitolo->id, 'is_sopravvenienza' => false],
        ['descrizione' => 'Conguaglio', 'importo_imponibile' => -100, 'aliquota_iva' => 22, 'conto_id' => $capitolo->id, 'is_sopravvenienza' => false],
    ]]);
    $c['netto_a_credito'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId);

    $f = $fattura('FT-PAGATA');
    DB::table('fatture_passive')->where('id', $f->id)->update(['stato_pagamento' => 'pagata']);
    $c['pagata'] = cpfCompitoVecchio($f->id, $f->numero_documento, $condominio->id, $userId);

    $c['eliminata'] = cpfCompitoVecchio((int) DB::table('fatture_passive')->max('id') + 1000, 'FT-SPARITA', $condominio->id, $userId);

    return $c;
}

it('con --prova dice che cosa chiuderebbe e non tocca niente', function () {
    $ctx = setupPagamentiService();
    cpfScenarioVecchio($ctx, $this->user->id);
    $prima = cpfFotoEventi();

    $esito = Artisan::call('kondomanager:riallinea-compiti-pagamento', ['--prova' => true]);
    $uscita = Artisan::output();

    expect($esito)->toBe(0)
        ->and(cpfFotoEventi())->toBe($prima)
        ->and($uscita)->toContain('Compiti «Pagare» aperti: 8; da chiudere: 5; restano aperti: 3.')
        ->and($uscita)->toContain('è una nota di credito')
        ->and($uscita)->toContain('la fattura è stata stornata')
        ->and($uscita)->toContain('la fattura non esiste più')
        ->and($uscita)->toContain('Prova: nessun compito è stato toccato.');
});

it('il riallineamento chiude i compiti sbagliati, lascia aperti quelli giusti e non tocca gli altri tipi', function () {
    $ctx = setupPagamentiService();
    $c = cpfScenarioVecchio($ctx, $this->user->id);
    $altroPrima = DB::table('eventi')->where('id', $c['altro_tipo']->id)->first();
    $giaChiusoPrima = DB::table('eventi')->where('id', $c['gia_chiuso']->id)->first();
    $quanti = DB::table('eventi')->count();

    $this->artisan('kondomanager:riallinea-compiti-pagamento')
        ->expectsOutputToContain('Chiusi 5 compiti')
        ->assertSuccessful();

    foreach (['aperta_scaduta', 'aperta_futura', 'parziale'] as $giusto) {
        expect(cpfAperto($c[$giusto]))->toBeTrue("il compito «{$giusto}» doveva restare aperto");
    }
    $attesi = ['stornata' => 'stornata', 'nota_credito' => 'nota_credito', 'netto_a_credito' => 'netto_non_positivo', 'pagata' => 'pagata', 'eliminata' => 'eliminata'];
    foreach ($attesi as $chiave => $motivo) {
        $compito = $c[$chiave]->refresh();
        expect($compito->is_completed)->toBeTrue("il compito «{$chiave}» doveva chiudersi")
            ->and($compito->completed_at)->not->toBeNull()
            ->and($compito->meta['requires_action'])->toBeFalse()
            ->and($compito->meta['chiuso_perche'])->toBe($motivo)
            ->and($compito->note)->toStartWith('Chiuso da solo il ');
    }

    expect(DB::table('eventi')->count())->toBe($quanti, 'nessun compito si cancella')
        ->and(DB::table('eventi')->where('id', $c['altro_tipo']->id)->first())->toEqual($altroPrima)
        ->and(DB::table('eventi')->where('id', $c['gia_chiuso']->id)->first())->toEqual($giaChiusoPrima);
});

it('il riallineamento, rilanciato, non cambia niente', function () {
    $ctx = setupPagamentiService();
    cpfScenarioVecchio($ctx, $this->user->id);

    $this->artisan('kondomanager:riallinea-compiti-pagamento')->assertSuccessful();
    $dopoIlPrimo = cpfFotoEventi();

    $this->artisan('kondomanager:riallinea-compiti-pagamento')
        ->expectsOutputToContain('Compiti «Pagare» aperti: 3; da chiudere: 0; restano aperti: 3.')
        ->expectsOutputToContain('Niente da chiudere.')
        ->assertSuccessful();

    expect(cpfFotoEventi())->toBe($dopoIlPrimo);
});

it('il riallineamento svuota il contatore della casella in cache', function () {
    $ctx = setupPagamentiService();
    cpfScenarioVecchio($ctx, $this->user->id);
    // `InboxService::clearAdminCache()` cerca i due ruoli dello staff: senza uno dei due non svuota niente.
    Role::findOrCreate(Ruolo::AMMINISTRATORE->value, 'web');
    Role::findOrCreate(Ruolo::COLLABORATORE->value, 'web');
    $admin = User::factory()->create();
    $admin->assignRole(Ruolo::AMMINISTRATORE->value);
    Cache::put("inbox_count_{$admin->id}", 99, now()->addMinutes(10));

    $this->artisan('kondomanager:riallinea-compiti-pagamento')->assertSuccessful();

    expect(Cache::has("inbox_count_{$admin->id}"))->toBeFalse();
});

it('l\'aggiornamento all\'avvio esegue il riallineamento', function () {
    $ctx = setupPagamentiService();
    $c = cpfScenarioVecchio($ctx, $this->user->id);

    app(SystemFinalizer::class)->passiDatabase()['compiti_pagamento']();

    expect($c['nota_credito']->refresh()->is_completed)->toBeTrue()
        ->and(cpfAperto($c['aperta_scaduta']))->toBeTrue();
});

it('la regola: chi chiede un «Pagare» e chi no', function () {
    $fattura = fn (array $a) => new FatturaPassiva(array_merge(['tipo_documento' => 'fattura', 'netto_a_pagare' => 12200, 'stato_pagamento' => 'aperta', 'dati_extra' => []], $a));

    expect(CompitiPagamentoFornitore::motivoChiusura($fattura([])))->toBeNull()
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['stato_pagamento' => 'parziale'])))->toBeNull()
        ->and(CompitiPagamentoFornitore::motivoChiusura(null))->toBe('eliminata')
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['tipo_documento' => 'nota_credito', 'netto_a_pagare' => -12200])))->toBe('nota_credito')
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['stato_pagamento' => 'stornata'])))->toBe('stornata')
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['dati_extra' => ['is_stornata' => true]])))->toBe('stornata')
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['netto_a_pagare' => 0])))->toBe('netto_non_positivo')
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['netto_a_pagare' => -500])))->toBe('netto_non_positivo')
        ->and(CompitiPagamentoFornitore::motivoChiusura($fattura(['stato_pagamento' => 'pagata'])))->toBe('pagata');
});
