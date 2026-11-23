// @vitest-environment jsdom

/**
 * Le righe dello storico (Web Pro Italia, 23/11/2026): i filtri chiedono al server (uno alla volta, `null` per toglierlo), i totali in fondo
 * sono quelli che il server ha calcolato su tutte le righe filtrate, l'importo ha il segno del file, e una riga aperta mostra le colonne
 * com'erano nel file. Senza storico non ci sono filtri da mostrare.
 */
import { afterEach, describe, expect, test, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import type { Riga } from '@/lib/gestionale/storico';

const filtra = vi.fn();
vi.mock('@/composables/useTabellaServer', async () => {
    const { ref } = await import('vue');

    return { useTabellaServer: () => ({ ordinamento: ref([]), filtra, suPaginazione: vi.fn(), suOrdinamento: vi.fn() }) };
});
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { paginazione: { consentite: [10, 20, 50] } } }),
}));

const Tabella = (await import('./TabellaRighe.vue')).default;

const riga = (id: number, altro: Partial<Riga> = {}): Riga => ({
    id, lotto_id: 1, esercizio: 'Ordinario 2024', tipo: 'versamento_rata', tipo_nome: 'Versamenti rate', riga_file: 6 + id, numero: `R${id}`,
    data_competenza: '2024-01-15', data_pagamento: '2024-01-14', descrizione: 'Rata nr. 1', importo: 30000, verso: 'entrata', conto: 'Rate', controparte: null,
    unita: 'Interno 1', anagrafica: 'ROSSI MARIO', risorsa: 'Banca Demo c/c', risorsa_destinazione: null, documento: null, riferimento_pagamento: 'Bonifico',
    originali: { 'Protoc.': `R${id}`, 'Dt.compet.': '15/01/2024', Importo: 300, Riconciliato: 'Sì' }, ...altro,
});

const opzioni = {
    tipi: [{ valore: 'movimento_gestione', nome: 'Movimenti di gestione' }, { valore: 'versamento_rata', nome: 'Versamenti rate' }],
    esercizi: ['Ordinario 2024', 'Ordinario 2023'], persone: ['BIANCHI ANNA', 'ROSSI MARIO'], unita: ['Interno 1'], fornitori: [], risorse: ['Banca Demo c/c'],
};
const scatola = { template: '<div><slot /></div>' };
const stubs = {
    Dialog: { props: ['open'], template: '<div v-if="open" data-testid="finestra"><slot /></div>' },
    DialogContent: scatola, DialogHeader: scatola, DialogTitle: scatola, DialogDescription: scatola,
    DataTablePagination: true,
};

let w: VueWrapper | null = null;
afterEach(() => {
    w?.unmount();
    w = null;
    filtra.mockReset();
});

const monta = (altro: Record<string, unknown> = {}) => {
    w = mount(Tabella, {
        props: {
            indirizzo: '/admin/gestionale/5/storico', righe: [riga(1), riga(2, { importo: -5000, verso: 'uscita', descrizione: 'Rimborso quote' })],
            meta: { current_page: 1, per_page: 10, last_page: 1, total: 2 }, totali: { righe: 2, totale: 25000, entrate: 30000, uscite: -5000 }, filtri: {}, opzioni,
            collegato: null, lottoScelto: null, haStorico: true, ...altro,
        },
        global: { stubs },
    });

    return w;
};

describe('le righe dello storico', () => {
    test('mostra le righe con l\'importo e il suo segno, e in fondo i totali di tutte le righe filtrate', () => {
        const pagina = monta();
        const importi = pagina.findAll('[data-testid="importo-riga"]');

        expect(pagina.findAll('[data-testid="riga-storico"]')).toHaveLength(2);
        expect(importi.map((i) => i.text())).toEqual(['300,00', '−50,00']);
        expect(importi[0].classes()).toContain('text-emerald-700');
        expect(importi[1].classes()).toContain('text-rose-700');
        const totali = pagina.find('[data-testid="totali-storico"]').text();
        expect(totali).toContain('2 righe in tutto');
        expect(totali).toContain('Entrate 300,00');
        expect(totali).toContain('Uscite −50,00');
        // Tipi mescolati: niente somma (metterebbe insieme spese, incassi e giroconti).
        expect(pagina.find('[data-testid="somma-storico"]').text()).toBe('');

        // Da telefono le stesse righe sono un elenco, con l'importo sempre in vista e i totali sotto.
        const telefono = pagina.findAll('[data-testid="riga-telefono"]');
        expect(telefono).toHaveLength(2);
        expect(telefono[1].text()).toContain('Rimborso quote');
        expect(telefono[1].text()).toContain('−50,00');
        expect(pagina.find('[data-testid="totali-telefono"]').text()).toContain('2 righe in tutto');
        expect(pagina.find('[data-testid="totali-telefono"]').text()).not.toContain('somma');
    });

    test('la somma degli importi compare solo quando le righe sono di un tipo solo: un tipo scelto, o un lotto', () => {
        const perTipo = monta({ filtri: { tipo: 'versamento_rata' } });
        expect(perTipo.find('[data-testid="somma-storico"]').text()).toBe('250,00');
        expect(perTipo.find('[data-testid="totali-telefono"]').text()).toContain('2 righe con questi filtri · somma 250,00');

        const perLotto = monta({ filtri: { lotto: 7 } });
        expect(perLotto.find('[data-testid="somma-storico"]').text()).toBe('250,00');

        // Un filtro che lascia i tipi mescolati (una persona, un periodo) non basta.
        const perPersona = monta({ filtri: { persona: 'ROSSI MARIO' } });
        expect(perPersona.find('[data-testid="somma-storico"]').text()).toBe('');
        expect(perPersona.find('[data-testid="totali-telefono"]').text()).not.toContain('somma');
    });

    test('le colonne elastiche non hanno una larghezza fissa: l\'importo, che è l\'ultima, resta dentro il foglio', () => {
        const teste = monta().findAll('thead th').map((th) => th.attributes('style') ?? '');

        // Data, numero, risorsa e importo: larghezza fissa. Descrizione, persona e conto: nessuna, si dividono lo spazio che resta.
        expect(teste.map((s) => /width/.test(s))).toEqual([true, true, false, false, false, true, true]);
    });

    test('un filtro scelto parte da solo; svuotato parte come `null`, che vuol dire «toglilo»', async () => {
        const pagina = monta({ filtri: { tipo: 'versamento_rata' } });

        expect((pagina.find('[data-testid="filtro-tipo"]').element as HTMLSelectElement).value).toBe('versamento_rata');
        expect(pagina.find('[data-testid="totali-storico"]').text()).toContain('con questi filtri');

        await pagina.find('[data-testid="filtro-persona"]').setValue('ROSSI MARIO');
        expect(filtra).toHaveBeenLastCalledWith({ persona: 'ROSSI MARIO' });
        await pagina.find('[data-testid="filtro-tipo"]').setValue('');
        expect(filtra).toHaveBeenLastCalledWith({ tipo: null });
        await pagina.find('[data-testid="filtro-esercizio"]').setValue('Ordinario 2023');
        expect(filtra).toHaveBeenLastCalledWith({ esercizio: 'Ordinario 2023' });
        await pagina.find('[data-testid="filtro-verso"]').setValue('uscita');
        expect(filtra).toHaveBeenLastCalledWith({ verso: 'uscita' });

        await pagina.find('[data-testid="azzera-filtri"]').trigger('click');
        const tutti = filtra.mock.calls.at(-1)![0] as Record<string, unknown>;
        expect(Object.values(tutti).every((v) => v === null)).toBe(true);
        expect(Object.keys(tutti)).toEqual(expect.arrayContaining(['search', 'tipo', 'esercizio', 'lotto', 'persona', 'unita', 'fornitore', 'risorsa', 'anagrafica_id', 'immobile_id', 'fornitore_id']));
        // Le tendine senza valori non si mostrano.
        expect(pagina.find('[data-testid="filtro-fornitore"]').exists()).toBe(false);
    });

    test('arrivando da un lotto o dalla scheda di una persona lo dice, e si toglie con un clic', async () => {
        const pagina = monta({ filtri: { lotto: 3, anagrafica_id: 12 }, lottoScelto: 'Versamenti rate Ordinario 2024', collegato: { che_cosa: 'persona', parametro: 'anagrafica_id', nome: 'Mario Rossi' } });

        expect(pagina.find('[data-testid="pastiglia-lotto"]').text()).toContain('Solo il lotto: Versamenti rate Ordinario 2024');
        expect(pagina.find('[data-testid="pastiglia-collegato"]').text()).toContain('alla persona: Mario Rossi');
        await pagina.find('[data-testid="pastiglia-collegato"] button').trigger('click');
        expect(filtra).toHaveBeenLastCalledWith({ anagrafica_id: null });
        await pagina.find('[data-testid="pastiglia-lotto"] button').trigger('click');
        expect(filtra).toHaveBeenLastCalledWith({ lotto: null });
    });

    test('una riga aperta mostra i campi comuni e tutte le colonne com\'erano nel file', async () => {
        const pagina = monta();
        expect(pagina.find('[data-testid="finestra"]').exists()).toBe(false);

        await pagina.findAll('[data-testid="riga-storico"]')[0].trigger('click');

        const finestra = pagina.find('[data-testid="finestra"]').text();
        expect(finestra).toContain('Nel file era la riga 7');
        expect(finestra).toContain('non entra nei conti');
        expect(finestra).toContain('Data di competenza15/01/2024');
        expect(finestra).toContain('Importo300,00 €');
        expect(pagina.find('[data-testid="originali-riga"]').text()).toBe('Protoc.R1Dt.compet.15/01/2024Importo300RiconciliatoSì');
    });

    test('fra le colonne com\'erano nel file un numero si legge all\'italiana', async () => {
        const pagina = monta({ righe: [riga(1, { originali: { Importo: 84.62, 'Protoc.': 'R43', Quota: 1234.5 } })] });

        await pagina.find('[data-testid="riga-storico"]').trigger('click');

        expect(pagina.find('[data-testid="originali-riga"]').text()).toBe('Importo84,62Protoc.R43Quota1234,5');
    });

    test('senza storico dice come si riempie e non mostra filtri; con lo storico e nessuna riga dice che i filtri non trovano niente', () => {
        const vuoto = monta({ righe: [], totali: { righe: 0, totale: 0, entrate: 0, uscite: 0 }, haStorico: false });
        expect(vuoto.find('[data-testid="nessuna-riga"]').text()).toContain('Lo storico di questo condominio è vuoto');
        expect(vuoto.find('[data-testid="filtri-storico"]').exists()).toBe(false);
        vuoto.unmount();

        const filtrato = monta({ righe: [], totali: { righe: 0, totale: 0, entrate: 0, uscite: 0 }, filtri: { search: 'niente' } });
        expect(filtrato.find('[data-testid="nessuna-riga"]').text()).toBe('Nessuna riga con questi filtri.');
        expect(filtrato.find('[data-testid="filtri-storico"]').exists()).toBe(true);
    });
});
