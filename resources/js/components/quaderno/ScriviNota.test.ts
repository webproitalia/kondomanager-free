// @vitest-environment jsdom

/**
 * La finestra «Scrivi una nota» del quaderno (Web Pro Italia, 01/12/2026): una nota nuova nasce «da riprendere» e parte
 * verso `/admin/quaderno`; una voce da correggere arriva con i suoi testi e parte verso `/admin/quaderno/{id}`; «in corso»
 * si sceglie solo su una voce propria.
 */
import { afterEach, describe, expect, test, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import type { Voce } from '@/lib/quaderno';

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

const voce = (altro: Partial<Voce> = {}): Voce => ({
    id: 12, titolo: 'Incassi di novembre', stato: 'in_attesa', stato_nome: 'In attesa', condominio: { id: 4, nome: 'Residenza Le Ginestre', eliminato: false },
    chi: { nome: 'Claude', autore: null, agente: true, chiave: { id: 2, nome: 'Claude' }, utente: { id: 7, nome: 'Studio Prova' } },
    inizio: null, fine: null, aggiornata: null, aggiornata_da: null, fatto: 'Registrati 4 incassi.', da_fare: 'Mancano quelli di ottobre.', da_sapere: null,
    riferimenti: [], messa_in_attesa_da: null, registro: null, ...altro,
});

const scatola = { template: '<div><slot /></div>' };
const stubs = { Dialog: { props: ['open'], template: '<div v-if="open"><slot /></div>' }, DialogContent: scatola, DialogHeader: scatola, DialogTitle: scatola, DialogDescription: scatola, DialogFooter: scatola };

let w: VueWrapper | null = null;
afterEach(() => { w?.unmount(); w = null; inviati.length = 0; });
const monta = (v: Voce | null, utenteId = 7) => {
    w = mount(ScriviNota, { props: { open: true, voce: v, condomini: [{ id: 4, nome: 'Residenza Le Ginestre' }, { id: 5, nome: 'Le Magnolie' }], utenteId }, global: { stubs } });

    return w;
};

describe('scrivere una nota', () => {
    test('nuova: vuota, «da riprendere», per tutto lo studio; parte verso il quaderno con i testi puliti', async () => {
        const f = monta(null);
        expect((f.get('[data-testid="nota-stato"]').element as HTMLSelectElement).value).toBe('in_attesa');
        expect((f.get('[data-testid="nota-condominio"]').element as HTMLSelectElement).value).toBe('');
        expect(f.get('[data-testid="nota-salva"]').attributes('disabled')).toBeDefined();

        await f.get('[data-testid="nota-titolo"]').setValue('Domani ricomincia dalla Residenza Le Ginestre');
        await f.get('[data-testid="nota-condominio"]').setValue('4');
        await f.get('[data-testid="nota-da-fare"]').setValue('Ricomincia dagli incassi di ottobre.');
        await f.get('form').trigger('submit');

        expect(inviati).toEqual([{ metodo: 'post', indirizzo: '/admin/quaderno', dati: {
            titolo: 'Domani ricomincia dalla Residenza Le Ginestre', condominio_id: 4, fatto: null, da_fare: 'Ricomincia dagli incassi di ottobre.', da_sapere: null, stato: 'in_attesa',
        } }]);
    });

    test('una voce da correggere arriva con i suoi testi e parte verso la sua pagina; «in corso» è spento se non è tua', async () => {
        const f = monta(voce());
        expect(f.text()).toContain('Modifica la voce n. 12');
        expect((f.get('[data-testid="nota-fatto"]').element as HTMLTextAreaElement).value).toBe('Registrati 4 incassi.');
        expect((f.get('[data-testid="nota-condominio"]').element as HTMLSelectElement).value).toBe('4');
        expect(f.get('[data-testid="nota-stato"] option[value="in_corso"]').attributes('disabled')).toBeDefined();

        await f.get('[data-testid="nota-stato"]').setValue('finito');
        await f.get('form').trigger('submit');
        expect(inviati[0]).toMatchObject({ metodo: 'patch', indirizzo: '/admin/quaderno/12', dati: { stato: 'finito', fatto: 'Registrati 4 incassi.', condominio_id: 4 } });
    });

    test('una nota propria si rimette in corso; un condominio eliminato resta com\'era se non se ne sceglie un altro', async () => {
        const mia = voce({ chi: { nome: 'Segreteria', autore: 'Segreteria', agente: false, chiave: null, utente: { id: 7, nome: 'Segreteria' } }, condominio: { id: null, nome: 'Villa Rosa', eliminato: true } });
        const f = monta(mia);
        expect(f.get('[data-testid="nota-stato"] option[value="in_corso"]').attributes('disabled')).toBeUndefined();
        expect(f.get('[data-testid="nota-condominio"] option[value=""]').text()).toBe('Villa Rosa (eliminato)');

        await f.get('form').trigger('submit');
        expect(inviati[0].dati).not.toHaveProperty('condominio_id');
    });
});
