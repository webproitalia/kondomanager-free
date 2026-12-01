<?php

/**
 * Un incasso con una riga che chiede più di quanto il pagante deve ancora su quella rata (Web Pro Italia, 01/12/2026).
 *
 * ## Che cosa succedeva
 *
 * Dal 28 al 30/11/2026 l'agente dello studio si è preso dieci «errori interni» registrando incassi, tutti con lo stesso
 * motivo: «Errore di integrità contabile: Sbilancio rilevato tra DARE (€ …) e AVERE (€ …)». Due famiglie a vista:
 *
 * - **un centesimo**: una riga da € 0,01 su una rata già pagata e il resto
 *   del versamento in «eccedenza» — il modo in cui l'agente provava a registrare un anticipo di chi aveva già pagato
 *   tutto —, o un centesimo di troppo per arrotondamento;
 * - **un AVERE molto più basso, o zero**: righe su
 *   rate già pagate, o più alte di quanto il pagante deve ancora (per esempio la riga di un'unità in comproprietà,
 *   che porta anche la parte dell'altro intestatario).
 *
 * La causa è una sola. Il motore paga con la riga solo le quote **del pagante** su quella rata, fino al loro residuo;
 * quello che avanza lo contava come eccedenza ma lo toglieva anche dal denaro ancora da collocare, e dalla
 * 1.10.0-beta.16 l'eccedenza scritta è il minore fra le due cifre: l'avanzo non finiva in nessuna riga. Il DARE
 * portava tutto il versamento, l'AVERE tutto meno l'avanzo, esattamente. Il controllo della partita doppia faceva
 * bene a fermarlo, ma come guasto: pagina 500 per la persona, «errore interno» per l'agente, e nessuno dei due
 * sapeva che cosa cambiare.
 *
 * ## Che cosa succede ora
 *
 * Prima di scrivere qualunque cosa l'incasso guarda, rata per rata, quanto il pagante deve ancora e quanto le righe
 * chiedono. Se chiedono di più si ferma con una frase che dice la rata, le due cifre e che cosa fare: abbassare la
 * riga e mettere il di più in «eccedenza» se è un anticipo, registrare a parte la quota dell'altro intestatario, non
 * registrare due volte un versamento già registrato. Non trasforma da solo l'avanzo in un credito: era il difetto
 * della beta.48 (il debito che si credeva di saldare restava aperto e niente lo diceva).
 *
 * Solo dati finti.
 */

use App\Actions\Gestionale\Movimenti\StoreIncassoRateAction;
use App\Exceptions\Gestionale\IncassoNonRegistrabileException;
use App\Models\Anagrafica;
use App\Models\AzioneAgente;
use App\Models\Gestionale\RataQuote;
use App\Models\Gestionale\ScritturaContabile;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;

require_once __DIR__.'/GestionaleTestHelpers.php';
require_once __DIR__.'/../Storico/StoricoHelpers.php';

uses(RefreshDatabase::class);

/** Un condominio con una cassa, un'unità in comproprietà fra Mario Rossi e Anna Verdi, un piano senza rate. */
function sbiScenario(): object
{
    [$condominio, $esercizio, $gestione, , $capitolo, , $immobileId] = setupContabile();

    $contoCassaId = DB::table('conti_contabili')->insertGetId([
        'condominio_id' => $condominio->id, 'ruolo' => null, 'codice' => '1010.01', 'nome' => 'Banca di prova',
        'tipo' => 'attivo', 'categoria' => 'liquidita', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $cassaId = DB::table('casse')->insertGetId([
        'condominio_id' => $condominio->id, 'conto_contabile_id' => $contoCassaId, 'nome' => 'Banca di prova',
        'tipo' => 'banca', 'saldo_iniziale' => 0, 'attiva' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $persone = [];
    foreach (['Mario Rossi' => 'RSSMRA80A01H501U', 'Anna Verdi' => 'VRDNNA80A41H501K'] as $nome => $cf) {
        $persone[$nome] = Anagrafica::forceCreate([
            'nome' => $nome, 'email' => strtolower(str_replace(' ', '.', $nome)).'.sbi@prova.it',
            'indirizzo' => 'Via Roma 1', 'codice_fiscale' => $cf,
        ]);
        DB::table('anagrafica_condominio')->insert([
            'anagrafica_id' => $persone[$nome]->id, 'condominio_id' => $condominio->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $pianoId = DB::table('piani_rate')->insertGetId([
        'condominio_id' => $condominio->id, 'gestione_id' => $gestione->id, 'nome' => 'Piano 2026', 'numero_rate' => 4,
        'metodo_distribuzione' => 'rata_zero', 'stato' => 'approvato', 'tipo' => 'ordinario', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) [
        'condominio' => $condominio, 'esercizio' => $esercizio, 'gestione' => $gestione, 'capitolo' => $capitolo,
        'immobileId' => $immobileId, 'cassaId' => $cassaId, 'pianoId' => $pianoId,
        'rossi' => $persone['Mario Rossi'], 'verdi' => $persone['Anna Verdi'],
    ];
}

function sbiRata(object $s, int $numero, string $scadenza): int
{
    return DB::table('rate')->insertGetId([
        'piano_rate_id' => $s->pianoId, 'conto_id' => $s->capitolo->id, 'numero_rata' => $numero, 'data_scadenza' => $scadenza,
        'descrizione' => "Rata {$numero}", 'importo_totale' => 0, 'stato' => 'emessa', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Una quota da pagare; se `$pagato`, pagata in parte o tutta con un incasso vero, perché il pagato di una quota nasce dai suoi incassi. */
function sbiQuota(object $s, int $rataId, Anagrafica $persona, int $importo, int $pagato = 0, ?int $immobileId = null): int
{
    $quota = DB::table('rate_quote')->insertGetId([
        'rata_id' => $rataId, 'anagrafica_id' => $persona->id, 'immobile_id' => $immobileId ?? $s->immobileId,
        'importo' => $importo, 'importo_pagato' => 0, 'stato' => 'da_pagare',
        'data_scadenza' => DB::table('rate')->where('id', $rataId)->value('data_scadenza'), 'created_at' => now(), 'updated_at' => now(),
    ]);

    if ($pagato > 0) {
        app(StoreIncassoRateAction::class)->execute(
            sbiIncasso($s, [[$quota, $pagato / 100]], $pagato / 100) + ['pagante_id' => $persona->id, 'data_pagamento' => '2026-11-20'],
            $s->condominio,
            $s->esercizio,
        );
    }

    return $quota;
}

/** @param  array<int, array{0:int,1:float}>  $righe  [quota, importo in euro] */
function sbiIncasso(object $s, array $righe, float $totale, float $eccedenza = 0): array
{
    return [
        'pagante_id' => $s->rossi->id, 'cassa_id' => $s->cassaId, 'data_pagamento' => '2026-11-28',
        'importo_totale' => $totale, 'descrizione' => 'Bonifico di prova', 'eccedenza' => $eccedenza,
        'dettaglio_pagamenti' => array_map(fn ($r) => ['rata_id' => $r[0], 'importo' => $r[1]], $righe),
    ];
}

function sbiUtente(): \App\Models\User
{
    Permission::firstOrCreate(['name' => 'Accesso pannello amministratore', 'guard_name' => 'web']);
    $utente = \App\Models\User::factory()->create();
    $utente->givePermissionTo('Accesso pannello amministratore');

    return $utente;
}

/** L'incasso mandato dal modulo: la risposta e la frase sulla casella delle righe. */
function sbiDalModulo($test, object $s, array $payload): array
{
    $risposta = $test->actingAs(sbiUtente())
        ->from(route('admin.gestionale.movimenti-rate.create', $s->condominio->id))
        ->post(route('admin.gestionale.movimenti-rate.store', $s->condominio->id), $payload);

    return [$risposta, $risposta->status() === 302 ? $risposta->getSession()->get('errors')?->first('dettaglio_pagamenti') : null];
}

/** Le scritture, i legami con le quote e il pagato di ogni quota: quello che un incasso rifiutato non deve toccare. */
function sbiFoto(object $s): array
{
    return [
        ScritturaContabile::where('condominio_id', $s->condominio->id)->count(),
        DB::table('righe_scritture')->count(),
        DB::table('quota_scrittura')->count(),
        DB::table('rate_quote')->orderBy('id')->pluck('importo_pagato', 'id')->map(fn ($v) => (int) $v)->all(),
    ];
}

it('⚠️ un centesimo su una rata già pagata e il resto in eccedenza (sbilancio di un centesimo): rifiutato con la frase, non un 500', function () {
    $s = sbiScenario();
    $rata = sbiRata($s, 3, '2026-11-01');
    $quota = sbiQuota($s, $rata, $s->rossi, 20000, 20000);
    $prima = sbiFoto($s);

    [$risposta, $frase] = sbiDalModulo($this, $s, sbiIncasso($s, [[$quota, 0.01]], 150.01, 150.00));

    expect($risposta->status())->toBe(302)
        ->and($frase)->toContain('rata n.3')->toContain('01/11/2026')->toContain('Mario Rossi')->toContain('già pagata')
        ->toContain('€ 0,01')->toContain('già registrato')
        // Rossi non ha altre rate da pagare: la frase lo dice, invece di mandarlo a cercarne una.
        ->toContain('non ha rate da pagare');
    expect(sbiFoto($s))->toBe($prima);
});

it('⚠️ tutta la riga su una rata già pagata (AVERE a zero): rifiutato prima di scrivere', function () {
    $s = sbiScenario();
    $pagata = sbiQuota($s, sbiRata($s, 0, '2026-01-01'), $s->rossi, 40000, 40000);
    $aperta = sbiQuota($s, sbiRata($s, 1, '2026-02-01'), $s->rossi, 12000);
    $prima = sbiFoto($s);

    expect(fn () => app(StoreIncassoRateAction::class)->execute(sbiIncasso($s, [[$pagata, 400.00]], 400.00), $s->condominio, $s->esercizio))
        ->toThrow(IncassoNonRegistrabileException::class);

    try {
        app(StoreIncassoRateAction::class)->execute(sbiIncasso($s, [[$pagata, 400.00]], 400.00), $s->condominio, $s->esercizio);
    } catch (IncassoNonRegistrabileException $e) {
        // Rossi ha un'altra rata aperta: la frase dice dove mettere un anticipo.
        expect($e->getMessage())->toContain('rata n.0')->toContain('già pagata')->toContain('€ 400,00')
            ->toContain('eccedenza')->toContain('rata ancora da pagare');
        expect($e->campo())->toBe('dettaglio_pagamenti');
    }

    expect(sbiFoto($s))->toBe($prima);
});

it('⚠️ la riga chiede più di quanto il pagante deve ancora (AVERE più basso): la frase dà le due cifre e la differenza', function () {
    $s = sbiScenario();
    $quota = sbiQuota($s, sbiRata($s, 2, '2026-04-10'), $s->rossi, 30000, 5000);
    $prima = sbiFoto($s);

    [$risposta, $frase] = sbiDalModulo($this, $s, sbiIncasso($s, [[$quota, 300.00]], 300.00));

    expect($risposta->status())->toBe(302)
        ->and($frase)->toContain('rata n.2')->toContain('Mario Rossi deve ancora € 250,00')->toContain('€ 300,00')
        ->toContain('€ 50,00 in più')->toContain('al massimo € 250,00')->toContain('eccedenza');
    expect(sbiFoto($s))->toBe($prima);
});

it('⚠️ cercando per unità la riga porta anche la parte del comproprietario: la frase nomina chi deve il resto', function () {
    $s = sbiScenario();
    $rata = sbiRata($s, 2, '2026-04-10');
    $suaRossi = sbiQuota($s, $rata, $s->rossi, 6000);
    $suaVerdi = sbiQuota($s, $rata, $s->verdi, 4000);
    $prima = sbiFoto($s);

    [$risposta, $frase] = sbiDalModulo($this, $s, sbiIncasso($s, [[$suaRossi, 100.00]], 100.00));

    expect($risposta->status())->toBe(302)
        ->and($frase)->toContain('Mario Rossi deve ancora € 60,00')->toContain('€ 100,00')
        ->toContain('Anna Verdi')->toContain('con Anna Verdi come pagante');
    expect(sbiFoto($s))->toBe($prima);
});

it('un centesimo in più per arrotondamento (83,34 su 83,33): rifiutato, e la frase dice la cifra giusta', function () {
    $s = sbiScenario();
    $quota = sbiQuota($s, sbiRata($s, 4, '2026-10-10'), $s->rossi, 8333);
    $prima = sbiFoto($s);

    [$risposta, $frase] = sbiDalModulo($this, $s, sbiIncasso($s, [[$quota, 83.34]], 83.34));

    expect($risposta->status())->toBe(302)->and($frase)->toContain('deve ancora € 83,33')->toContain('€ 0,01 in più');
    expect(sbiFoto($s))->toBe($prima);
});

it('due righe sulla stessa rata (due unità dello stesso pagante) si contano insieme', function () {
    $s = sbiScenario();
    $rata = sbiRata($s, 1, '2026-02-01');
    $box = DB::table('immobili')->insertGetId([
        'condominio_id' => $s->condominio->id, 'interno' => '2', 'nome' => 'Box', 'descrizione' => '',
        'codice_immobile' => 'BOX-SBI-'.$s->condominio->id, 'attivo' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $casa = sbiQuota($s, $rata, $s->rossi, 10000);
    $suBox = sbiQuota($s, $rata, $s->rossi, 5000, 0, $box);
    $prima = sbiFoto($s);

    [$risposta, $frase] = sbiDalModulo($this, $s, sbiIncasso($s, [[$casa, 100.00], [$suBox, 100.00]], 200.00));

    expect($risposta->status())->toBe(302)->and($frase)->toContain('deve ancora € 150,00')->toContain('le righe di quella rata ne chiedono € 200,00');
    expect(sbiFoto($s))->toBe($prima);
});

it('⚠️ all\'agente arriva un 422 con la frase, e nel registro resta il rifiuto, non un guasto', function () {
    $s = sbiScenario();
    $quota = sbiQuota($s, sbiRata($s, 3, '2026-11-01'), $s->rossi, 20000, 20000);
    $prima = sbiFoto($s);

    $risposta = $this->withToken(stoChiave(stoAmministratore()))
        ->postJson("/admin/gestionale/{$s->condominio->id}/movimenti-rate", sbiIncasso($s, [[$quota, 0.01]], 150.01, 150.00));

    $risposta->assertStatus(422)->assertJsonPath('ok', false);
    expect(collect($risposta->json('errori.dettaglio_pagamenti'))->first())->toContain('già pagata');

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->stato)->toBe(422)
        ->and($riga->motivo)->toContain('già pagata')->not->toContain('Sbilancio')->not->toContain('Guasto')
        ->and($riga->campi)->toBe('dettaglio_pagamenti');
    expect(sbiFoto($s))->toBe($prima);
});

it('⚠️ se la rata viene pagata da un altro incasso mentre questo parte, si ferma con la frase e non lascia niente', function () {
    $s = sbiScenario();
    $quota = sbiQuota($s, sbiRata($s, 2, '2026-04-10'), $s->rossi, 30000);
    $prima = sbiFoto($s);

    // L'altro incasso arriva fra il controllo e la scrittura: alla prima transazione che si apre, la quota risulta pagata.
    $fatto = false;
    Event::listen(TransactionBeginning::class, function () use (&$fatto, $quota) {
        if (! $fatto) {
            $fatto = true;
            DB::table('rate_quote')->where('id', $quota)->update(['importo_pagato' => 30000, 'stato' => 'pagata']);
        }
    });

    expect(fn () => app(StoreIncassoRateAction::class)->execute(sbiIncasso($s, [[$quota, 300.00]], 300.00), $s->condominio, $s->esercizio))
        ->toThrow(IncassoNonRegistrabileException::class, 'già pagata');

    // Il pagato scritto dall'«altro incasso» del test resta; dell'incasso rifiutato niente.
    $dopo = sbiFoto($s);
    expect(array_slice($dopo, 0, 3))->toBe(array_slice($prima, 0, 3));
});

it('controprova: la riga pari al residuo e il di più in eccedenza passano, e il di più diventa credito della quota', function () {
    $s = sbiScenario();
    $quota = sbiQuota($s, sbiRata($s, 3, '2026-11-01'), $s->rossi, 20000, 19999);

    $scrittura = app(StoreIncassoRateAction::class)->execute(sbiIncasso($s, [[$quota, 0.01]], 150.01, 150.00), $s->condominio, $s->esercizio);

    assertQuadraturaPerfetta($scrittura->id);
    $q = RataQuote::find($quota);
    expect($q->importo_pagato)->toBe(19999 + 15001)
        ->and($q->credito_disponibile)->toBe(15000);
});

it('controprova: un pagamento parziale e uno pari al residuo passano come prima', function () {
    $s = sbiScenario();
    $uno = sbiQuota($s, sbiRata($s, 1, '2026-02-01'), $s->rossi, 30000, 5000);
    $due = sbiQuota($s, sbiRata($s, 2, '2026-04-10'), $s->rossi, 12000);

    $scrittura = app(StoreIncassoRateAction::class)->execute(sbiIncasso($s, [[$uno, 250.00], [$due, 50.00]], 300.00), $s->condominio, $s->esercizio);

    assertQuadraturaPerfetta($scrittura->id);
    expect(RataQuote::find($uno)->importo_pagato)->toBe(30000)
        ->and(RataQuote::find($due)->importo_pagato)->toBe(5000);
});
