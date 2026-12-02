// @vitest-environment jsdom

/**
 * Il segno «da verificare» sulle anagrafiche, nelle pagine (Web Pro Italia, 02/12/2026).
 *
 * L'app dei condòmini crea una scheda nuova per chi si iscrive senza essere riconosciuto, e la segna con il motivo in una
 * frase: può essere un doppione. Nell'elenco, accanto al nome, un triangolino giallo con il motivo nel suggerimento; nella
 * scheda e nel modulo di modifica, il riquadro giallo «Da verificare» con il motivo e, a chi ha «Modifica anagrafiche»
 * (il permesso della rotta), «Segna come verificata», che chiede al server di togliere il segno.
 *
 * Le traduzioni non sono caricate: `trans()` restituisce la chiave.
 */

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';

const chiGuarda = vi.hoisted(() => ({ ruoli: [] as string[], permessi: [] as string[] }));
const patch = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const vue = await import('vue');

    return {
        ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
        Link: vue.defineComponent({
            props: ['href'],
            setup: (p, { slots }) => () => vue.h('a', { href: p.href }, slots.default?.()),
        }),
        router: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn(), patch },
        usePage: () => ({
            props: { auth: { user: { get roles() { return chiGuarda.ruoli; }, get permissions() { return chiGuarda.permessi; } } } },
        }),
    };
});
vi.mock('laravel-vue-i18n', () => ({ trans: (chiave: string) => chiave, transChoice: (chiave: string) => chiave }));

const route = (nome: string, parametri?: Record<string, unknown>) => `/${nome}${parametri?.anagrafica ? `/${parametri.anagrafica}` : ''}`;
(globalThis as Record<string, unknown>).route = route;

const { columns } = await import('./columns');
const RiquadroDaVerificare = (await import('./RiquadroDaVerificare.vue')).default;

const MOTIVO = 'Iscritto dall\'app dei condòmini il 02/12/2026: Residenza Le Ginestre, Torre A, interno 6 (proprietario). Non è stato collegato a una scheda esistente.';

/** La cella del nome, montata come la monta la tabella. */
function cellaNome(riga: Record<string, unknown>) {
    const colonna = columns.find((c) => (c as { accessorKey?: string }).accessorKey === 'nome');
    const cella = colonna?.cell as (contesto: unknown) => ReturnType<typeof h>;

    return mount(defineComponent({ render: () => cella({ row: { original: riga, index: 0 } }) }), {
        global: { stubs: { DropdownAction: true } },
    });
}

function riquadro() {
    return mount(RiquadroDaVerificare, { props: { anagraficaId: 7, motivo: MOTIVO }, global: { mocks: { route } } });
}

beforeEach(() => {
    chiGuarda.ruoli = ['collaboratore'];
    chiGuarda.permessi = ['Accesso pannello amministratore', 'Visualizza anagrafiche', 'Crea anagrafiche', 'Modifica anagrafiche'];
    patch.mockClear();
});

describe('l\'elenco delle anagrafiche — il triangolino giallo accanto al nome', () => {
    test('una scheda segnata ha il triangolino, con il motivo nel suggerimento', () => {
        const segno = cellaNome({ id: 7, nome: 'Anna Verdi', codice_fiscale: null, da_verificare: MOTIVO }).find('[data-testid="segno-da-verificare"]');

        expect(segno.exists()).toBe(true);
        expect(segno.attributes('title')).toBe(`Da verificare: ${MOTIVO}`);
        expect(segno.attributes('aria-label')).toBe(`Da verificare: ${MOTIVO}`);
        expect(segno.classes()).toContain('text-amber-500');
    });

    test('una scheda normale non ce l\'ha, e il nome resta il collegamento alla scheda', () => {
        const cella = cellaNome({ id: 8, nome: 'Mario Rossi', codice_fiscale: null, da_verificare: null });

        expect(cella.find('[data-testid="segno-da-verificare"]').exists()).toBe(false);
        expect(cella.find('a').attributes('href')).toBe('/admin.anagrafiche.show/8');
        expect(cella.text()).toContain('Mario Rossi');
    });
});

describe('il riquadro «Da verificare» della scheda e del modulo di modifica', () => {
    test('dice il motivo, e con «Modifica anagrafiche» «Segna come verificata» chiede al server di togliere il segno', async () => {
        const r = riquadro();

        expect(r.text()).toContain('Da verificare');
        expect(r.find('[data-testid="motivo-da-verificare"]').text()).toBe(MOTIVO);

        await r.find('[data-testid="segna-verificata"]').trigger('click');

        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch).toHaveBeenCalledWith('/admin.anagrafiche.verificata/7', {}, expect.objectContaining({ preserveScroll: true, preserveState: true }));
    });

    test('con la sola consultazione il motivo c\'è, il pulsante no', () => {
        chiGuarda.ruoli = ['Consultazione'];
        chiGuarda.permessi = ['Accesso pannello amministratore', 'Visualizza anagrafiche'];
        const r = riquadro();

        expect(r.find('[data-testid="motivo-da-verificare"]').text()).toBe(MOTIVO);
        expect(r.find('[data-testid="segna-verificata"]').exists()).toBe(false);
    });
});
