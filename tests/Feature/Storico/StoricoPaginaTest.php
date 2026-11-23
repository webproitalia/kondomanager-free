<?php

/*
 * La pagina dell'archivio dello storico (Web Pro Italia, 23/11/2026): i lotti, le righe con i filtri nell'indirizzo, i
 * totali di quello che si vede, l'Excel, e chi la può aprire (chi vede i movimenti del condominio, e nessun altro).
 */

use App\Models\Storico\StoricoLotto;
use App\Models\Storico\StoricoRiga;
use App\Models\User;
use App\Services\Import\SpreadsheetReader;
use Inertia\Testing\AssertableInertia as Pagina;

require_once __DIR__.'/StoricoHelpers.php';

beforeEach(function () {
    $this->utente = stoAmministratore();
    $this->actingAs($this->utente);
    $this->mondo = stoCondominio();
    $this->condominio = $this->mondo['condominio'];

    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertCreated();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('gestione', stoGestione())])->assertCreated();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('giroconti', [['I1', '2024-04-10', 'Accantonamento', 1500.00, 'Banca Demo c/c', 'Fondo lavori', null, null, 'No']], ['esercizio' => 'Ordinario 2023', 'periodo' => '01/01/2023 - 31/12/2023'])])->assertCreated();
});

/** Le righe della pagina con questi filtri: i numeri di protocollo, in ordine. */
function stoNumeri($test, array $filtri): array
{
    $numeri = [];
    $test->get(stoUrl($test->condominio).'?'.http_build_query($filtri + ['sort' => 'numero', 'direction' => 'asc']))->assertOk()
        ->assertInertia(function (Pagina $p) use (&$numeri) {
            $numeri = collect($p->toArray()['props']['righe']['data'])->pluck('numero')->all();
        });

    return $numeri;
}

it('mostra i lotti, le righe e i totali di tutto lo storico del condominio', function () {
    $this->get(stoUrl($this->condominio))->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->component('gestionale/storico/StoricoIndex')
        ->has('lotti', 3)
        ->where('lotti.0.tipo_nome', 'Movimenti di gestione')
        ->where('lotti.0.esercizio', 'Ordinario 2024')
        ->where('lotti.0.righe', 4)
        ->where('lotti.0.totale', -61662)
        ->where('lotti.0.sorgente', 'Danea Domustudio')
        ->where('lotti.0.caricato_da', 'Studio Prova')
        ->where('lotti.2.esercizio', 'Ordinario 2023')
        ->has('righe.data', 10)
        ->where('righe.meta.total', 10)
        ->where('totali', ['righe' => 10, 'totale' => 213388, 'entrate' => 130050, 'uscite' => -66662])
        ->where('opzioni.esercizi', ['Ordinario 2024', 'Ordinario 2023'])
        ->where('opzioni.risorse', ['Banca Demo c/c', 'Cassa contanti', 'Fondo lavori'])
        ->where('opzioni.persone', ['BIANCHI ANNA', 'NERI SARA / NERI PAOLO', 'ROSSI MARIO', 'Verdi Luca'])
        ->has('opzioni.tipi', 5)
        ->has('caricamento.campi', 15)
        ->where('collegato', null));
});

it('filtra per tipo, esercizio, lotto, verso, testo, periodo, persona, unità, fornitore e risorsa', function () {
    $versamenti = StoricoLotto::where('tipo', 'versamento_rata')->value('id');

    expect(stoNumeri($this, ['tipo' => 'versamento_rata']))->toBe(['R1', 'R2', 'R3', 'R4', 'R5'])
        ->and(stoNumeri($this, ['esercizio' => 'ordinario  2023']))->toBe(['I1'])
        ->and(stoNumeri($this, ['lotto' => $versamenti, 'verso' => 'uscita']))->toBe(['R5'])
        ->and(stoNumeri($this, ['verso' => 'entrata']))->toBe(['R1', 'R2', 'R3', 'R4'])
        ->and(stoNumeri($this, ['search' => 'pompa']))->toBe(['G1'])
        ->and(stoNumeri($this, ['search' => 'fatt. 31']))->toBe(['G3'])
        ->and(stoNumeri($this, ['data_da' => '2024-02-01', 'data_a' => '2024-03-31']))->toBe(['G3', 'R2', 'R3'])
        ->and(stoNumeri($this, ['persona' => 'ROSSI MARIO']))->toBe(['R1', 'R5'])
        ->and(stoNumeri($this, ['unita' => 'Attico']))->toBe(['R4'])
        ->and(stoNumeri($this, ['fornitore' => 'Erario']))->toBe(['G2'])
        // La risorsa di un giroconto si trova sia dalla partenza sia dall'arrivo.
        ->and(stoNumeri($this, ['risorsa' => 'Fondo lavori']))->toBe(['I1'])
        ->and(stoNumeri($this, ['risorsa' => 'Cassa contanti']))->toBe(['R3', 'R5'])
        ->and(stoNumeri($this, ['tipo' => 'movimento_gestione', 'search' => 'niente del genere']))->toBe([]);
});

it('i totali in fondo sono quelli delle righe filtrate, e i filtri tornano alla pagina come sono stati applicati', function () {
    $this->get(stoUrl($this->condominio).'?tipo=versamento_rata&persona=ROSSI+MARIO&per_page=10')->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->where('totali', ['righe' => 2, 'totale' => 25000, 'entrate' => 30000, 'uscite' => -5000])
        ->where('filters', ['tipo' => 'versamento_rata', 'persona' => 'ROSSI MARIO'])
        ->where('meta.per_page', 10));
});

it('ordina sul server e pagina', function () {
    $this->get(stoUrl($this->condominio).'?sort=importo&direction=desc&per_page=10')->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->where('righe.data.0.numero', 'I1')
        ->where('righe.data.9.numero', 'G1')
        ->where('sort', 'importo')->where('direction', 'desc'));

    $this->get(stoUrl($this->condominio).'?sort=colonna_inventata')->assertSessionHasErrors('sort');
});

it('dalla scheda di una persona, di un\'unità o di un fornitore si arriva alle sue righe', function () {
    $mario = $this->mondo['persone']['Mario Rossi'];

    $this->get(stoUrl($this->condominio).'?anagrafica_id='.$mario->id)->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->where('righe.meta.total', 2)
        ->where('collegato', ['che_cosa' => 'persona', 'parametro' => 'anagrafica_id', 'nome' => 'Mario Rossi']));
    $this->get(stoUrl($this->condominio).'?immobile_id='.$this->mondo['unita']['Attico']->id)->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->where('righe.meta.total', 1)->where('collegato.che_cosa', 'unità')->where('collegato.nome', 'Attico'));
    $this->get(stoUrl($this->condominio).'?fornitore_id='.$this->mondo['fornitori']['Pulizie Alba s.n.c.']->id)->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->where('righe.meta.total', 1)->where('righe.data.0.numero', 'G3'));
});

it('la scheda di un\'unità e quella di una persona dicono quante righe dello storico hanno, per il rimando', function () {
    $this->seed(\Database\Seeders\TipologieImmobiliSeeder::class);
    $attico = $this->mondo['unita']['Attico'];
    $attico->forceFill(['tipologia_id' => \Illuminate\Support\Facades\DB::table('tipologie_immobili')->value('id')])->save();
    $mario = $this->mondo['persone']['Mario Rossi'];

    $this->get("/admin/gestionale/{$this->condominio->id}/immobili/{$attico->id}")->assertOk()->assertInertia(fn (Pagina $p) => $p->where('righe_storico', 1));
    $this->get("/admin/anagrafiche/{$mario->id}")->assertOk()->assertInertia(fn (Pagina $p) => $p
        ->where('storico', [['condominio_id' => $this->condominio->id, 'condominio' => 'Le Magnolie', 'righe' => 2]]));
    // Chi non ha righe nello storico non ha nessun rimando.
    $this->get("/admin/anagrafiche/{$this->mondo['persone']['Sara Neri']->id}")->assertOk()->assertInertia(fn (Pagina $p) => $p->where('storico', []));
});

it('scarica in Excel le righe che si vedono, con date, importi, entrata e uscita', function () {
    $risposta = $this->get(stoUrl($this->condominio, 'scarica').'?tipo=versamento_rata');

    $risposta->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect($risposta->headers->get('Content-Disposition'))->toContain('storico-le-magnolie-')->toContain('.xlsx');

    $copia = tempnam(sys_get_temp_dir(), 'sto_').'.xlsx';
    copy($risposta->baseResponse->getFile()->getPathname(), $copia);
    $righe = (new SpreadsheetReader)->leggi($copia)[0]->righe;
    @unlink($copia);

    expect($righe)->toHaveCount(6)
        ->and($righe[0])->toBe(['Esercizio', 'Tipo', 'Numero', 'Data competenza', 'Data pagamento', 'Descrizione', 'Importo', 'Entrata', 'Uscita', 'Conto', 'Fornitore', 'Unità', 'Persona', 'Risorsa', 'Risorsa di arrivo', 'Documento', 'Rif. pagamento'])
        ->and(array_slice($righe[1], 0, 9))->toEqual(['Ordinario 2024', 'Versamenti rate', 'R1', 45306, 45305, 'Rata nr. 1', 300, 300, null])
        ->and(array_slice($righe[5], 5, 4))->toEqual(['Rimborso quote', -50, null, 50])
        ->and($righe[1][12])->toBe('ROSSI MARIO');
});

it('⚠️ chi non entra nel gestionale non vede lo storico: stessi permessi dei movimenti', function () {
    $condomino = User::factory()->create();
    $this->actingAs($condomino);

    // La pagina degli incassi è il termine di paragone: lo storico risponde allo stesso modo.
    $this->get("/admin/gestionale/{$this->condominio->id}/movimenti-rate")->assertForbidden();
    $this->get(stoUrl($this->condominio))->assertForbidden();
    $this->get(stoUrl($this->condominio, 'scarica'))->assertForbidden();
    $this->post(stoUrl($this->condominio, 'anteprima'), ['file' => stoFileDanea('versamenti', stoVersamenti())])->assertForbidden();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti(), ['esercizio' => 'Ordinario 2020'])])->assertForbidden();
    $this->delete(stoUrl($this->condominio, 'lotti/'.StoricoLotto::value('id')))->assertForbidden();

    expect(StoricoLotto::count())->toBe(3);

    auth()->logout();
    $this->get(stoUrl($this->condominio))->assertRedirect('/login');
});

it('un collaboratore dello studio lo vede e lo carica, come i movimenti', function () {
    $ruolo = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'collaboratore', 'guard_name' => 'web']);
    $collaboratore = User::factory()->create();
    $collaboratore->assignRole($ruolo);
    $this->actingAs($collaboratore);

    $this->get(stoUrl($this->condominio))->assertOk();
    $this->post(stoUrl($this->condominio, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti(), ['esercizio' => 'Ordinario 2022', 'periodo' => '01/01/2022 - 31/12/2022'])])->assertCreated();
});

it('⚠️ lo storico di un condominio non si legge e non si tocca da un altro condominio', function () {
    $altro = stoCondominio('Altro Condominio')['condominio'];
    $lotto = StoricoLotto::where('tipo', 'versamento_rata')->first();

    $this->get(stoUrl($altro))->assertOk()->assertInertia(fn (Pagina $p) => $p->has('lotti', 0)->where('righe.meta.total', 0)->where('opzioni.persone', []));
    $this->get(stoUrl($altro).'?lotto='.$lotto->id)->assertOk()->assertInertia(fn (Pagina $p) => $p->where('righe.meta.total', 0));
    $this->delete(stoUrl($altro, 'lotti/'.$lotto->id))->assertNotFound();
    $this->post(stoUrl($altro, 'lotti'), ['file' => stoFileDanea('versamenti', stoVersamenti()), 'sostituisci_lotto' => $lotto->id])->assertStatus(422);

    expect(StoricoLotto::find($lotto->id))->not->toBeNull()
        ->and(StoricoRiga::where('lotto_id', $lotto->id)->count())->toBe(5);
});

it('eliminando il condominio lo storico se ne va con lui', function () {
    \Illuminate\Support\Facades\DB::table('storico_lotti')->where('condominio_id', $this->condominio->id)->exists() || $this->fail('Manca lo storico di partenza.');

    \Illuminate\Support\Facades\DB::table('condomini')->where('id', $this->condominio->id)->delete();

    expect(StoricoLotto::count())->toBe(0)->and(StoricoRiga::count())->toBe(0);
});
