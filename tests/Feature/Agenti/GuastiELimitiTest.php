<?php

use App\Models\AzioneAgente;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Storico/StoricoHelpers.php';

/*
 * Quando il gestionale va in errore, o l'agente va troppo veloce (Web Pro Italia, 23/11/2026).
 *
 * Il Claude di un cliente vede il gestionale solo dal ponte degli agenti. Il 21/11/2026, in un giorno di lavoro, si è
 * preso 31 «Server Error» e 42 «Troppe richieste» senza sapere che cosa fare, e nel registro delle azioni dei primi
 * restava solo «Server Error». Qui: la frase che arriva all'agente dice che cosa fare, una contesa fra due
 * registrazioni si distingue da un guasto vero (e si può rimandare), il limite dice quanti secondi aspettare, e nel
 * registro resta il punto del codice — mai i dati mandati.
 */

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->chiave = stoChiave($this->utente);
});

function rottaDiProva(string $percorso, Closure $azione, string $metodo = 'get'): void
{
    Route::middleware('web')->{$metodo}($percorso, $azione)->name('prova.'.trim($percorso, '/'));
}

function erroreDellaBaseDati(string $classe, string $stato, int $codice, string $frase): QueryException
{
    $origine = new PDOException("SQLSTATE[{$stato}]: {$frase}");
    $origine->errorInfo = [$stato, $codice, $frase];

    // La frase SQL e i suoi valori: non devono arrivare né all'agente né al registro.
    return new $classe('mysql', 'insert into `scritture_contabili` (`causale`) values (?)', ['Versamento di Mario Rossi'], $origine);
}

it('⚠️ un guasto vero: all\'agente una frase che dice che cosa fare, nel registro il punto del codice', function () {
    rottaDiProva('/prova-guasto', fn () => throw new RuntimeException('Attempt to read property "nome" on null'), 'post');

    $risposta = $this->withToken($this->chiave)->postJson('/prova-guasto', ['causale' => 'Versamento di Mario Rossi']);

    $risposta->assertStatus(500)->assertJsonPath('ok', false)->assertJsonPath('tipo', 'errore');
    expect($risposta->json('messaggio'))->toContain('Errore interno del gestionale')
        ->toContain('controlla se la registrazione c\'è già')
        ->not->toContain('Server Error')
        ->and($risposta->json('riprovabile'))->toBeNull();

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->stato)->toBe(500)
        ->and($riga->motivo)->toContain('Guasto: RuntimeException')->toContain('Attempt to read property')
        ->and($riga->motivo)->not->toContain('Mario Rossi');
});

it('un guasto in lettura non parla di registrazioni fatte due volte', function () {
    rottaDiProva('/prova-guasto-lettura', fn () => throw new RuntimeException('qualcosa non va'));

    $risposta = $this->withToken($this->chiave)->getJson('/prova-guasto-lettura');

    $risposta->assertStatus(500);
    expect($risposta->json('messaggio'))->toContain('Errore interno del gestionale')->not->toContain('due volte');
});

it('⚠️ una contesa (blocco incrociato) si distingue: 409, si può rimandare, e nel registro non finisce la frase SQL', function () {
    rottaDiProva('/prova-contesa', fn () => throw erroreDellaBaseDati(QueryException::class, '40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock'), 'post');

    $risposta = $this->withToken($this->chiave)->postJson('/prova-contesa', []);

    $risposta->assertStatus(409)->assertJsonPath('riprovabile', true)->assertJsonPath('riprova_tra', 1);
    expect($risposta->json('messaggio'))->toContain('nello stesso istante')->toContain('Rimandala uguale');

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->stato)->toBe(409)
        ->and($riga->motivo)->toContain('Contesa (rimandabile): QueryException')->toContain('SQLSTATE 40001 (1213)')
        ->and($riga->motivo)->not->toContain('Mario Rossi')->not->toContain('insert into');
});

it('lo stesso numero di protocollo dato a due registrazioni è una contesa, e del doppione resta solo il nome della chiave', function () {
    rottaDiProva('/prova-protocollo', fn () => throw erroreDellaBaseDati(UniqueConstraintViolationException::class, '23000', 1062,
        "Integrity constraint violation: 1062 Duplicate entry '7-INC-2026-00012' for key 'scritture_contabili_condominio_id_numero_protocollo_unique'"), 'post');

    $risposta = $this->withToken($this->chiave)->postJson('/prova-protocollo', []);

    $risposta->assertStatus(409)->assertJsonPath('riprovabile', true);

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->motivo)->toContain('scritture_contabili_condominio_id_numero_protocollo_unique')->toContain('SQLSTATE 23000 (1062)')
        ->and($riga->motivo)->not->toContain('INC-2026-00012')->not->toContain('Mario Rossi');
});

it('⚠️ «la riga è cambiata dall\'ultima lettura» (MariaDB con l\'isolamento a istantanea) è una contesa, anche quando arriva come DeadlockException', function () {
    // È quello che succede davvero su MariaDB 11.8: due registrazioni insieme sul contatore del protocollo, e alla seconda la
    // base dati risponde 1020 invece di farla aspettare. Laravel la consegna come `DeadlockException`, che non è una QueryException.
    rottaDiProva('/prova-istantanea', fn () => throw new \Illuminate\Database\DeadlockException(
        "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'protocolli_contatori'; try restarting transaction "
        ."(Connection: mysql, Host: db, Port: 3306, Database: kondomanager, SQL: select * from `protocolli_contatori` where (`condominio_id` = 7 and `prefisso` = INC) limit 1 for update)"), 'post');

    $risposta = $this->withToken($this->chiave)->postJson('/prova-istantanea', []);

    $risposta->assertStatus(409)->assertJsonPath('riprovabile', true);

    $riga = AzioneAgente::latest('id')->first();
    expect($riga->motivo)->toContain('Contesa (rimandabile): DeadlockException')->toContain("SQLSTATE HY000 (1020) · Record has changed since last read in table 'protocolli_contatori'")
        ->and($riga->motivo)->not->toContain('select *')->not->toContain('Connection:');
});

it('un valore sbagliato citato dall\'errore della base dati non finisce nel registro', function () {
    rottaDiProva('/prova-valore', fn () => throw erroreDellaBaseDati(QueryException::class, 'HY000', 1366, "General error: 1366 Incorrect integer value: 'Mario Rossi' for column `kondomanager`.`saldi`.`importo` at row 1"), 'post');

    $this->withToken($this->chiave)->postJson('/prova-valore', [])->assertStatus(500);

    expect(AzioneAgente::latest('id')->first()->motivo)->toContain('SQLSTATE HY000 (1366)')->toContain("Incorrect integer value: '…' for column")->not->toContain('Mario Rossi');
});

it('un altro errore della base dati resta un guasto: non si rimanda da solo', function () {
    rottaDiProva('/prova-colonna', fn () => throw erroreDellaBaseDati(QueryException::class, '42S22', 1054, "Column not found: 1054 Unknown column 'pippo' in 'field list'"), 'post');

    $risposta = $this->withToken($this->chiave)->postJson('/prova-colonna', []);

    $risposta->assertStatus(500);
    expect($risposta->json('riprovabile'))->toBeNull()
        ->and(AzioneAgente::latest('id')->first()->motivo)->toContain('Guasto: QueryException')->toContain("SQLSTATE 42S22 (1054) · Unknown column 'pippo'");
});

it('⚠️ un errore tecnico della base dati mostrato da una funzione diventa una frase, senza la frase SQL', function () {
    $tecnico = 'SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row: a foreign key constraint fails '
        .'(Connection: mysql, Host: db, Port: 3306, Database: kondomanager, SQL: delete from `righe_fattura` where `descrizione` = Pulizia scale di Mario Rossi)';
    rottaDiProva('/prova-sql', fn () => response()->json(['message' => $tecnico, 'errors' => ['error' => [$tecnico]]], 422), 'post');

    $risposta = $this->withToken($this->chiave)->postJson('/prova-sql', []);

    $risposta->assertStatus(422);
    $tutto = json_encode($risposta->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expect($tutto)->toContain('un altro dato del gestionale dipende')->toContain('errore 23000/1451')
        ->not->toContain('SQLSTATE[')->not->toContain('delete from')->not->toContain('Mario Rossi')
        ->and(AzioneAgente::latest('id')->first()->motivo)->not->toContain('Mario Rossi')->not->toContain('delete from');
});

it('⚠️ oltre il limite al minuto: 429 con i secondi da aspettare, e niente è stato fatto', function () {
    config(['agenti.richieste_al_minuto' => 2]);
    $fatte = 0;
    rottaDiProva('/prova-limite', function () use (&$fatte) {
        $fatte++;

        return response()->json(['fatto' => true]);
    });

    $this->withToken($this->chiave)->getJson('/prova-limite')->assertOk();
    $this->withToken($this->chiave)->getJson('/prova-limite')->assertOk();
    $terza = $this->withToken($this->chiave)->getJson('/prova-limite');

    $terza->assertStatus(429)->assertJsonPath('riprovabile', true);
    expect($terza->json('riprova_tra'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60)
        ->and((int) $terza->headers->get('Retry-After'))->toBe($terza->json('riprova_tra'))
        ->and($terza->json('messaggio'))->toContain('aspetta')->toContain('rimanda la stessa richiesta')
        ->and($fatte)->toBe(2)
        ->and(AzioneAgente::where('stato', 429)->count())->toBe(1);
});
