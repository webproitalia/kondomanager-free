<?php

use App\Helpers\DateHelper;
use App\Models\Gestionale\ScritturaContabile;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/GestionaleTestHelpers.php';

/*
 * Il numero di protocollo si prende da un contatore (Web Pro Italia, 23/11/2026).
 *
 * Il difetto: «leggo il più alto e aggiungo uno» dà lo stesso numero a due registrazioni nello stesso istante, e la
 * seconda cade sulla chiave unica (condominio, protocollo) con un errore del server. Un test su SQLite non può far
 * correre due richieste insieme: qui si prova il meccanismo (il contatore è quello che decide, e non ridà un numero
 * già dato); la corsa vera si prova sulla copia con MariaDB.
 */

function scritturaDiProva(array $ctx, string $tipo = 'incasso_rata', array $altro = []): ScritturaContabile
{
    [$condominio, $esercizio, $gestione] = $ctx;

    return ScritturaContabile::create(array_merge([
        'condominio_id' => $condominio->id,
        'esercizio_id' => $esercizio->id,
        'gestione_id' => $gestione->id,
        'data_registrazione' => now()->toDateString(),
        'data_competenza' => now()->toDateString(),
        'causale' => 'Prova del protocollo',
        'tipo_movimento' => $tipo,
        'stato' => 'registrata',
    ], $altro));
}

function contatore(int $condominioId, string $prefisso): ?int
{
    $ultimo = DB::table('protocolli_contatori')
        ->where(['condominio_id' => $condominioId, 'prefisso' => $prefisso, 'anno' => (int) DateHelper::adessoUtente()->format('Y')])
        ->value('ultimo');

    return $ultimo === null ? null : (int) $ultimo;
}

it('dà i numeri di seguito e li segna nel contatore del condominio', function () {
    $ctx = setupContabile();
    $anno = DateHelper::adessoUtente()->format('Y');

    expect(contatore($ctx[0]->id, 'INC'))->toBeNull();

    $numeri = collect(range(1, 3))->map(fn () => scritturaDiProva($ctx)->numero_protocollo)->all();

    expect($numeri)->toBe(["INC-{$anno}-00001", "INC-{$anno}-00002", "INC-{$anno}-00003"])
        ->and(contatore($ctx[0]->id, 'INC'))->toBe(3);
});

it('⚠️ il contatore decide: un numero già dato non si ridà, anche se la sua scrittura non si vede ancora', function () {
    // È la corsa, vista da chi arriva secondo: un'altra registrazione ha già preso il 5 (il contatore lo sa) ma la sua
    // scrittura non è ancora leggibile. Leggendo solo le scritture si ridarebbe il 5.
    $ctx = setupContabile();
    $anno = DateHelper::adessoUtente()->format('Y');
    scritturaDiProva($ctx);                                            // 00001, e nasce la riga del contatore
    DB::table('protocolli_contatori')->where('condominio_id', $ctx[0]->id)->where('prefisso', 'INC')->update(['ultimo' => 5]);

    expect(scritturaDiProva($ctx)->numero_protocollo)->toBe("INC-{$anno}-00006")
        ->and(contatore($ctx[0]->id, 'INC'))->toBe(6);
});

it('parte dal più alto che c\'è già: i numeri di prima del contatore, o scritti a mano, non si ridanno', function () {
    $ctx = setupContabile();
    $anno = DateHelper::adessoUtente()->format('Y');
    scritturaDiProva($ctx, 'incasso_rata', ['numero_protocollo' => "INC-{$anno}-00041"]);   // numero scritto a mano: il contatore non lo sa

    expect(contatore($ctx[0]->id, 'INC'))->toBeNull()
        ->and(scritturaDiProva($ctx)->numero_protocollo)->toBe("INC-{$anno}-00042");

    // Un altro numero a mano, più alto del contatore: si riparte da lì.
    scritturaDiProva($ctx, 'incasso_rata', ['numero_protocollo' => "INC-{$anno}-00050"]);

    expect(scritturaDiProva($ctx)->numero_protocollo)->toBe("INC-{$anno}-00051");
});

it('ogni prefisso e ogni condominio ha la sua numerazione', function () {
    $uno = setupContabile();
    $due = setupContabile();
    $anno = DateHelper::adessoUtente()->format('Y');

    scritturaDiProva($uno);
    scritturaDiProva($uno);

    expect(scritturaDiProva($uno, 'giroconto')->numero_protocollo)->toBe("GIR-{$anno}-00001")
        ->and(scritturaDiProva($due)->numero_protocollo)->toBe("INC-{$anno}-00001")
        ->and(scritturaDiProva($uno)->numero_protocollo)->toBe("INC-{$anno}-00003")
        ->and(contatore($uno[0]->id, 'INC'))->toBe(3)
        ->and(contatore($uno[0]->id, 'GIR'))->toBe(1)
        ->and(contatore($due[0]->id, 'INC'))->toBe(1);
});

it('⚠️ una registrazione annullata restituisce il suo numero: nessun buco nella numerazione', function () {
    $ctx = setupContabile();
    $anno = DateHelper::adessoUtente()->format('Y');
    scritturaDiProva($ctx);

    try {
        DB::transaction(function () use ($ctx) {
            scritturaDiProva($ctx);                                    // prende il 2…
            throw new RuntimeException('la registrazione non va a buon fine');
        });
    } catch (RuntimeException) {
        // …e lo restituisce, perché il contatore torna indietro con lei.
    }

    expect(contatore($ctx[0]->id, 'INC'))->toBe(1)
        ->and(scritturaDiProva($ctx)->numero_protocollo)->toBe("INC-{$anno}-00002");
});

it('l\'anteprima del prossimo numero non lo prende', function () {
    $ctx = setupContabile();
    $anno = DateHelper::adessoUtente()->format('Y');
    scritturaDiProva($ctx, 'regolazione_immediata');

    expect(ScritturaContabile::previewNextProtocolNumber($ctx[0]->id, 'RIM'))->toBe("RIM-{$anno}-00002")
        ->and(ScritturaContabile::previewNextProtocolNumber($ctx[0]->id, 'RIM'))->toBe("RIM-{$anno}-00002")
        ->and(contatore($ctx[0]->id, 'RIM'))->toBe(1);
});

it('eliminando il condominio se ne va anche il suo contatore', function () {
    $ctx = setupContabile();
    scritturaDiProva($ctx);
    DB::table('scritture_contabili')->where('condominio_id', $ctx[0]->id)->delete();

    expect(DB::table('protocolli_contatori')->where('condominio_id', $ctx[0]->id)->count())->toBe(1);

    DB::table('condomini')->where('id', $ctx[0]->id)->delete();

    expect(DB::table('protocolli_contatori')->where('condominio_id', $ctx[0]->id)->count())->toBe(0);
});
