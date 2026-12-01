// @vitest-environment jsdom

/**
 * La finestra «Scrivi una nota» del quaderno (Web Pro Italia, 01/12/2026): una nota nuova parte verso `/admin/quaderno`,
 * una da correggere arriva con i suoi testi e parte verso `/admin/quaderno/{id}`; vuota non si salva.
 */
import { afterEach, describe, expect, test, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import type { Nota } from '@/lib/quaderno';

const inviati: { metodo: string; indirizzo: string; dati: Record<string, unknown> }[] = [];
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (iniziali: Record<string, unknown>) => {
            let predefiniti = { ...iniziali };
            let trasforma = (d: Record<string, unknown>) => d;
            const modulo: any = reactive({
                ...iniziali,
                errors: {},
                processing: false,
                data: () => Object.fromEntries(Object.keys(predefiniti).map((k) => [k, modulo[k]])),
                defaults: (v: Record<string, unknown>) => { predefiniti = { ...v }; },
                reset: () => Object.assign(modulo, predefiniti),
                clearErrors: () => { modulo.errors = {}; },
                transform: (f: typeof trasforma) => { trasforma = f; return modulo; },
                post: (indirizzo: string) => inviati.push({ metodo: 'post', indirizzo, dati: trasforma(modulo.data()) }),
                patch: (indirizzo: string) => inviati.push({ metodo: 'patch', indirizzo, dati: trasforma(modulo.data()) }),
            });

            return modulo;
        },
    };
});

const ScriviNota = (await import('./ScriviNota.vue')).default;

const nota = (altro: Partial<Nota> = {}): Nota => ({
    id: 12, quando: null, corretta: null, chi: { nome: 'Segreteria', assistente: false }, condominio: { id: 4, nome: 'Residenza Le Ginestre', eliminato: false },
    fatto: 'Registrati 4 incassi.', da_fare: 'Mancano quelli di ottobre.', da_sapere: null, propria: true, registro: null, ...altro,
});

const scatola = { template: '<div><slot /></div>' };
const stubs = { Dialog: { props: ['open'], template: '<div v-if="open"><slot /></div>' }, DialogContent: scatola, DialogHeader: scatola, DialogTitle: scatola, DialogDescription: scatola, DialogFooter: scatola };

let w: VueWrapper | null = null;
afterEach(() => { w?.unmount(); w = null; inviati.length = 0; });
const monta = (n: Nota | null) => {
    w = mount(ScriviNota, { props: { open: true, nota: n, condomini: [{ id: 4, nome: 'Residenza Le Ginestre' }, { id: 5, nome: 'Le Magnolie' }] }, global: { stubs } });

    return w;
};

describe('scrivere una nota', () => {
    test('nuova: vuota, per tutto lo studio, non si salva finché non c\'è un testo; poi parte verso il quaderno', async () => {
        const f = monta(null);
        expect((f.get('[data-testid="nota-condominio"]').element as HTMLSelectElement).value).toBe('');
        expect(f.get('[data-testid="nota-salva"]').attributes('disabled')).toBeDefined();

        await f.get('[data-testid="nota-condominio"]').setValue('4');
        await f.get('[data-testid="nota-da-fare"]').setValue('Domani ricomincia dalla Residenza Le Ginestre.');
        expect(f.get('[data-testid="nota-salva"]').attributes('disabled')).toBeUndefined();
        await f.get('form').trigger('submit');

        expect(inviati).toEqual([{ metodo: 'post', indirizzo: '/admin/quaderno', dati: { condominio_id: 4, fatto: null, da_fare: 'Domani ricomincia dalla Residenza Le Ginestre.', da_sapere: null } }]);
    });

    test('da correggere: arriva con i suoi testi e parte verso la sua pagina', async () => {
        const f = monta(nota());
        expect(f.text()).toContain('Correggi la nota');
        expect((f.get('[data-testid="nota-fatto"]').element as HTMLTextAreaElement).value).toBe('Registrati 4 incassi.');
        expect((f.get('[data-testid="nota-condominio"]').element as HTMLSelectElement).value).toBe('4');

        await f.get('[data-testid="nota-da-sapere"]').setValue('Il 18/11 va diviso.');
        await f.get('form').trigger('submit');
        expect(inviati[0]).toEqual({ metodo: 'patch', indirizzo: '/admin/quaderno/12', dati: { condominio_id: 4, fatto: 'Registrati 4 incassi.', da_fare: 'Mancano quelli di ottobre.', da_sapere: 'Il 18/11 va diviso.' } });
    });

    test('un condominio eliminato resta com\'era, se non se ne sceglie un altro', async () => {
        const f = monta(nota({ condominio: { id: null, nome: 'Villa Rosa', eliminato: true } }));
        expect(f.get('[data-testid="nota-condominio"] option[value=""]').text()).toBe('Villa Rosa (eliminato)');
        await f.get('form').trigger('submit');
        expect(inviati[0].dati).not.toHaveProperty('condominio_id');
    });
});
