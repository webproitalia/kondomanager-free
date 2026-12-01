// @vitest-environment jsdom

/**
 * La pagina «Quaderno di lavoro» (Web Pro Italia, 01/12/2026): le note dalla più recente, i filtri per condominio e per chi
 * (nell'indirizzo, dalla prima pagina), «Scrivi una nota» e «Modifica» sulle note proprie.
 */
import { afterEach, describe, expect, test, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import type { Nota } from '@/lib/quaderno';

const router = { get: vi.fn() };
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    router,
    usePage: () => ({ props: { flash: { message: { type: 'success', message: 'Nota scritta nel quaderno.' } } } }),
}));

const Pagina = (await import('./QuadernoIndex.vue')).default;

const nota = (id: number, altro: Partial<Nota> = {}): Nota => ({
    id, quando: '2026-11-30T09:12:00Z', corretta: null, chi: { nome: 'Claude', assistente: true }, condominio: null,
    fatto: `Lavoro ${id}.`, da_fare: null, da_sapere: null, propria: false, registro: null, ...altro,
});
const props = (altro: Record<string, unknown> = {}) => ({
    note: { data: [nota(3, { propria: true, chi: { nome: 'Studio Prova', assistente: false } }), nota(2)], meta: { current_page: 1, last_page: 2, total: 25 } },
    filtri: {},
    opzioni: { condomini: [{ id: 4, nome: 'Residenza Le Ginestre' }], chi: [{ valore: 'chiave-2', nome: 'Claude', assistente: true }, { valore: 'utente-7', nome: 'Studio Prova', assistente: false }] },
    ...altro,
});

const slot = { template: '<div><slot /></div>' };
const intestazione = { props: ['pageTitle'], template: '<header><h1>{{ pageTitle }}</h1><slot name="actions" /></header>' };
const finestra = { props: ['open', 'nota'], template: '<div v-if="open" data-testid="finestra-nota">{{ nota ? `correggi ${nota.id}` : "nuova" }}</div>' };

let w: VueWrapper | null = null;
afterEach(() => { w?.unmount(); w = null; router.get.mockReset(); });
const monta = (altro: Record<string, unknown> = {}) => {
    w = mount(Pagina, { props: props(altro) as any, global: { stubs: { AppLayout: slot, PageHeaderGuide: intestazione, ScriviNota: finestra, Alert: { props: ['message'], template: '<p data-testid="avviso">{{ message }}</p>' } } } });

    return w;
};

describe('la pagina del quaderno', () => {
    test('il titolo, il messaggio dell\'ultimo salvataggio, le note dalla più recente e quante sono; niente stati', () => {
        const p = monta();
        expect(p.get('h1').text()).toBe('Quaderno di lavoro');
        expect(p.get('[data-testid="avviso"]').text()).toBe('Nota scritta nel quaderno.');
        expect(p.findAll('[data-testid="nota-quaderno"]').map((n) => n.attributes('data-nota'))).toEqual(['3', '2']);
        expect(p.get('[data-testid="filtri-quaderno"]').text()).toContain('25 note');
        expect(p.text()).not.toMatch(/In corso|In attesa|Segna finita/);
        expect(p.get('[data-testid="pagine-quaderno"]').text()).toContain('Pagina 1 di 2');
    });

    test('i filtri per condominio e per chi chiedono al server, dalla prima pagina', async () => {
        const p = monta({ filtri: { chi: 'chiave-2', page: 2 } });
        await p.get('[data-testid="filtro-condominio"]').setValue('studio');
        expect(router.get).toHaveBeenLastCalledWith('/admin/quaderno', { chi: 'chiave-2', condominio: 'studio' }, expect.objectContaining({ preserveState: true }));
        await p.get('[data-testid="filtro-chi"]').setValue('');
        expect(router.get).toHaveBeenLastCalledWith('/admin/quaderno', {}, expect.anything());
        expect(p.get('[data-testid="filtro-chi"]').findAll('option').map((o) => o.text())).toEqual(['Tutti', 'Claude', 'Studio Prova']);
    });

    test('«Scrivi una nota» apre la finestra vuota; «Modifica» c\'è solo sulla nota propria e la apre con quella nota', async () => {
        const p = monta();
        await p.get('[data-testid="scrivi-nota-apri"]').trigger('click');
        expect(p.get('[data-testid="finestra-nota"]').text()).toBe('nuova');

        const modifica = p.findAll('[data-testid="modifica-nota"]');
        expect(modifica).toHaveLength(1);
        await modifica[0].trigger('click');
        expect(p.get('[data-testid="finestra-nota"]').text()).toBe('correggi 3');
    });

    test('vuoto: dice come si riempie; con i filtri dice che non c\'è niente con quei filtri', () => {
        const vuoto = { note: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } } };
        expect(monta(vuoto).get('[data-testid="quaderno-vuoto"]').text()).toContain('Il quaderno è ancora vuoto');
        expect(w!.find('[data-testid="pagine-quaderno"]').exists()).toBe(false);
        w!.unmount();
        expect(monta({ ...vuoto, filtri: { condominio: '4' } }).get('[data-testid="quaderno-vuoto"]').text()).toBe('Nessuna nota con questi filtri.');
    });
});
