// @vitest-environment jsdom

/**
 * Una nota del quaderno di lavoro (Web Pro Italia, 01/12/2026): chi, condominio e quando in vista, i testi scritti (solo
 * quelli), sotto la nota di un assistente i numeri del registro con le frasi dei rifiuti, «Modifica» solo se è propria.
 */
import { afterEach, describe, expect, test } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import NotaQuaderno from './NotaQuaderno.vue';
import type { Nota } from '@/lib/quaderno';

const nota = (altro: Partial<Nota> = {}): Nota => ({
    id: 12, quando: '2026-11-30T09:12:00Z', corretta: null, chi: { nome: 'Claude', assistente: true },
    condominio: { id: 4, nome: 'Residenza Le Ginestre', eliminato: false },
    fatto: 'Pagate due fatture di Idraulica Aurora.', da_fare: 'Resta la fattura 31 di Pulizie Alba.', da_sapere: 'La cassa contanti non basta: non riprovare da lì.',
    propria: false,
    registro: {
        dal: '2026-11-29T15:00:00Z', dalla_nota_precedente: true, scritture: 3, rifiutate: 2,
        funzioni: [{ rotta: 'admin.gestionale.pagamenti-fornitori.store', nome: 'pagamenti fornitori · crea', riuscite: 3, rifiutate: 2 }],
        rifiuti: [{ rotta: 'admin.gestionale.pagamenti-fornitori.store', nome: 'pagamenti fornitori · crea', motivo: 'La cassa non ha abbastanza saldo per questo pagamento.', campi: 'cassa_id', volte: 2 }],
    },
    ...altro,
});

let w: VueWrapper | null = null;
afterEach(() => { w?.unmount(); w = null; });

describe('una nota', () => {
    test('di un assistente: il suo nome, il condominio, i tre testi («da sapere» evidenziato) e sotto i numeri con i rifiuti', () => {
        w = mount(NotaQuaderno, { props: { nota: nota() } });
        expect(w.get('[data-testid="chi-nota"]').text()).toBe('Claude');
        expect(w.find('[data-testid="chi-nota"] [aria-label="Assistente AI"]').exists()).toBe(true);
        expect(w.get('[data-testid="condominio-nota"]').text()).toBe('Residenza Le Ginestre');
        expect(w.get('[data-testid="testo-fatto"]').text()).toContain('Pagate due fatture');
        expect(w.get('[data-testid="testo-da_fare"]').text()).toContain('Da dove ripartire');
        expect(w.get('[data-testid="testo-da_sapere"]').classes()).toContain('bg-amber-50');
        expect(w.get('[data-testid="registro-nota"]').text()).toContain('Dal registro: 3 scritture riuscite · 2 rifiutate, dalla nota precedente');
        expect(w.get('[data-testid="registro-nota"]').text()).toContain('pagamenti fornitori · crea');
        expect(w.get('[data-testid="rifiuto-nota"]').text()).toBe('Rifiutata 2 volte (pagamenti fornitori · crea): La cassa non ha abbastanza saldo per questo pagamento.');
        expect(w.find('[data-testid="modifica-nota"]').exists()).toBe(false);
    });

    test('di una persona, propria: «Modifica» c\'è e chiede alla pagina; niente numeri; solo i testi scritti; corretta lo dice', async () => {
        w = mount(NotaQuaderno, { props: { nota: nota({
            chi: { nome: 'Segreteria', assistente: false }, propria: true, registro: null, condominio: null, fatto: null, da_sapere: null,
            corretta: '2026-11-30T10:00:00Z',
        }) } });
        expect(w.find('[data-testid="chi-nota"] [aria-label="Persona dello studio"]').exists()).toBe(true);
        expect(w.get('[data-testid="condominio-nota"]').text()).toBe('Tutto lo studio');
        expect(w.findAll('[data-testid^="testo-"]').map((t) => t.attributes('data-testid'))).toEqual(['testo-da_fare']);
        expect(w.find('[data-testid="registro-nota"]').exists()).toBe(false);
        expect(w.get('[data-testid="quando-nota"]').text()).toContain('· corretta');

        await w.get('[data-testid="modifica-nota"]').trigger('click');
        expect(w.emitted('modifica')?.[0]?.[0]).toMatchObject({ id: 12 });
    });

    test('un assistente che non ha scritto niente nel gestionale: niente riga del registro', () => {
        w = mount(NotaQuaderno, { props: { nota: nota({ registro: { dal: '2026-11-29T15:00:00Z', dalla_nota_precedente: false, scritture: 0, rifiutate: 0, funzioni: [], rifiuti: [] } }) } });
        expect(w.find('[data-testid="registro-nota"]').exists()).toBe(false);
    });
});
