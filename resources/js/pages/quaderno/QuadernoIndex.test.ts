// @vitest-environment jsdom

/**
 * La pagina «Quaderno di lavoro» (Web Pro Italia, 01/12/2026): le voci, le schede degli stati con i numeri, i filtri che
 * chiedono al server (nell'indirizzo, dalla prima pagina), «Scrivi una nota», «Segna finita», e il lavoro degli assistenti
 * senza una voce.
 */
import { afterEach, describe, expect, test, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import type { GruppoSenzaVoce, Voce } from '@/lib/quaderno';

const router = { get: vi.fn(), post: vi.fn() };
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    router,
    usePage: () => ({ props: { auth: { user: { id: 7 } }, flash: { message: { type: 'warning', message: 'Aperta la voce n. 3. La voce n. 2 era ancora in corso: ora è in attesa.' } } } }),
}));

const Pagina = (await import('./QuadernoIndex.vue')).default;

const voce = (id: number, altro: Partial<Voce> = {}): Voce => ({
    id, titolo: `Voce ${id}`, stato: 'in_corso', stato_nome: 'In corso', condominio: null,
    chi: { nome: 'Claude', autore: null, agente: true, chiave: { id: 2, nome: 'Claude' }, utente: { id: 7, nome: 'Studio Prova' } },
    inizio: '2026-11-30T09:12:00+00:00', fine: null, aggiornata: null, aggiornata_da: null, fatto: 'Fatto qualcosa.', da_fare: null, da_sapere: null,
    riferimenti: [], messa_in_attesa_da: null, registro: null, ...altro,
});
const gruppo: GruppoSenzaVoce = {
    chiave: { id: 2, nome: 'Maeve', utente: 'Studio Prova' }, giorno: '2026-11-30', scritture: 5, rifiutate: 1, prove: 0, rifiuti_diversi: 1,
    funzioni: [{ rotta: 'admin.gestionale.movimenti-rate.store', nome: 'movimenti rate · crea', metodo: 'POST', riuscite: 5, rifiutate: 1, prove: 0 }],
    rifiuti: [{ rotta: 'admin.gestionale.movimenti-rate.store', nome: 'movimenti rate · crea', stato: 422, motivo: 'La rata è già pagata.', campi: null, volte: 1, ultima: null }],
    condomini: [{ id: 4, nome: 'Residenza Le Ginestre' }], prima: '2026-11-30T09:00:00+00:00', ultima: '2026-11-30T10:30:00+00:00',
};
const props = (altro: Record<string, unknown> = {}) => ({
    voci: { data: [voce(3), voce(2, { stato: 'in_attesa', stato_nome: 'In attesa' })], meta: { current_page: 1, last_page: 2, per_page: 20, total: 25 } },
    conteggi: { in_corso: 1, in_attesa: 1, finito: 23 },
    senza_voce: { dal: new Date(Date.now() - 7 * 86400000).toISOString(), gruppi: [gruppo] },
    filtri: {},
    opzioni: {
        stati: [], condomini: [{ id: 4, nome: 'Residenza Le Ginestre' }],
        chi: [{ valore: 'chiave-2', nome: 'Claude', dettaglio: 'chiave di Studio Prova', agente: true }, { valore: 'utente-7', nome: 'Studio Prova', dettaglio: null, agente: false }],
    },
    ...altro,
});

const slot = { template: '<div><slot /></div>' };
const intestazione = { props: ['pageTitle'], template: '<header><h1>{{ pageTitle }}</h1><slot name="actions" /></header>' };
const nota = { props: ['open', 'voce'], template: '<div v-if="open" data-testid="finestra-nota">{{ voce ? `modifica ${voce.id}` : "nuova" }}</div>' };

let w: VueWrapper | null = null;
afterEach(() => { w?.unmount(); w = null; router.get.mockReset(); router.post.mockReset(); });
const monta = (altro: Record<string, unknown> = {}) => {
    w = mount(Pagina, { props: props(altro) as any, global: { stubs: { AppLayout: slot, PageHeaderGuide: intestazione, ScriviNota: nota, Alert: { props: ['message'], template: '<p data-testid="avviso">{{ message }}</p>' } } } });

    return w;
};

describe('la pagina del quaderno', () => {
    test('il titolo, il messaggio dell\'ultimo salvataggio, le voci e le schede degli stati con i numeri', () => {
        const p = monta();
        expect(p.get('h1').text()).toBe('Quaderno di lavoro');
        expect(p.get('[data-testid="avviso"]').text()).toContain('ora è in attesa');
        expect(p.findAll('[data-testid="voce-quaderno"]').map((v) => v.attributes('data-voce'))).toEqual(['3', '2']);
        expect(p.findAll('[data-testid="schede-stato"] button').map((b) => b.text().replace(/\s+/g, ' '))).toEqual(['Tutte 25', 'In corso 1', 'In attesa 1', 'Finite 23']);
        expect(p.get('[data-testid="pagine-quaderno"]').text()).toContain('Pagina 1 di 2 · 25 voci');
    });

    test('i filtri chiedono al server dalla prima pagina, uno alla volta; azzerarli torna all\'elenco intero', async () => {
        const p = monta({ filtri: { chi: 'chiave-2', page: 2 } });
        await p.get('[data-testid="scheda-in_attesa"]').trigger('click');
        expect(router.get).toHaveBeenLastCalledWith('/admin/quaderno', { chi: 'chiave-2', stato: 'in_attesa' }, expect.objectContaining({ preserveState: true }));

        await p.get('[data-testid="filtro-condominio"]').setValue('studio');
        expect(router.get).toHaveBeenLastCalledWith('/admin/quaderno', { chi: 'chiave-2', condominio: 'studio' }, expect.anything());
        expect(p.get('[data-testid="filtro-chi"]').text()).toContain('Claude (chiave di Studio Prova)');

        await p.get('[data-testid="azzera-filtri"]').trigger('click');
        expect(router.get).toHaveBeenLastCalledWith('/admin/quaderno', {}, expect.anything());
    });

    test('«Scrivi una nota» apre la finestra vuota, «Modifica» con la voce; «Segna finita» chiude la voce', async () => {
        const p = monta();
        expect(p.find('[data-testid="finestra-nota"]').exists()).toBe(false);
        await p.get('[data-testid="scrivi-nota-apri"]').trigger('click');
        expect(p.get('[data-testid="finestra-nota"]').text()).toBe('nuova');

        await p.findAll('[data-testid="modifica-voce"]')[1].trigger('click');
        expect(p.get('[data-testid="finestra-nota"]').text()).toBe('modifica 2');

        await p.findAll('[data-testid="chiudi-voce"]')[0].trigger('click');
        expect(router.post).toHaveBeenCalledWith('/admin/quaderno/3/chiudi', { stato: 'finito' }, expect.objectContaining({ preserveScroll: true }));
    });

    test('il lavoro degli assistenti senza una voce: chi, quando, i numeri, dove, che cosa e i rifiuti', () => {
        const g = monta().get('[data-testid="gruppo-senza-voce"]').text();
        expect(g).toContain('Maeve');
        expect(g).toContain('(chiave di Studio Prova)');
        expect(g).toContain('10:00–11:30');
        expect(g).toContain('5 scritture riuscite · 1 rifiutata · Residenza Le Ginestre');
        expect(g).toContain('movimenti rate · crea');
        expect(g).toContain('Rifiutata: La rata è già pagata.');
    });

    test('vuoto: dice come si riempie; con i filtri dice che non c\'è niente con quei filtri', () => {
        const vuoto = { voci: { data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } }, conteggi: { in_corso: 0, in_attesa: 0, finito: 0 }, senza_voce: { dal: new Date().toISOString(), gruppi: [] } };
        expect(monta(vuoto).get('[data-testid="quaderno-vuoto"]').text()).toContain('Il quaderno è ancora vuoto');
        expect(w!.find('[data-testid="senza-voce"]').exists()).toBe(false);
        expect(w!.find('[data-testid="pagine-quaderno"]').exists()).toBe(false);
        w!.unmount();
        expect(monta({ ...vuoto, filtri: { stato: 'finito' } }).get('[data-testid="quaderno-vuoto"]').text()).toBe('Nessuna voce con questi filtri.');
    });
});
