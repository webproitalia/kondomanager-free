// @vitest-environment jsdom

/**
 * La scheda di una segnalazione nel pannello: la conferma di «Rendi pubblica» (Coda 304).
 *
 * «Rendi pubblica» toglie la privacy, non approva e non pubblica (decisione 127.2). La conferma dice
 * «la vedranno tutti i condòmini di <condominio>, con il nome di <autore>» (decisione 129.2) solo se la
 * segnalazione è già pubblicata e approvata; su una privata in moderazione o in bozza dice che la
 * vedranno quando sarà pubblicata e approvata. La stessa regola della mail all'autore e del messaggio
 * dopo il comando (`tests/Feature/Portale/RendiPubblicaInModerazioneTest.php`).
 *
 * Le traduzioni non sono caricate: `trans()` restituisce la chiave, e si legge la chiave.
 */

import { afterEach, describe, expect, test, vi } from 'vitest';
import { shallowMount } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import ConfirmDialog from '@/components/ConfirmDialog.vue';

const permessi = vi.hoisted(() => ({ puoApprovare: true }));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: { auth: { user: { id: 1, roles: ['amministratore'], permissions: [] } } } }),
}));
vi.mock('@/composables/permissions', () => ({
    usePermission: () => ({ generatePath: (p: string) => `/${p}`, generateRoute: (n: string) => n, hasPermission: () => permessi.puoApprovare, hasRole: () => true }),
}));
(globalThis as Record<string, unknown>).route = (nome: string) => `/${nome}`;

const SegnalazioniView = (await import('./SegnalazioniView.vue')).default;

function monta(campi: Record<string, unknown>, altreProps: Record<string, unknown> = {}) {
    return shallowMount(SegnalazioniView, {
        props: {
            ...altreProps,
            segnalazione: {
                id: 9, subject: 'Muffa in camera', description: 'Riguarda il mio appartamento', priority: 'alta', stato: 'aperta',
                is_private: true, is_locked: false, created_at: 'ieri',
                created_by: { user: { name: 'mrossi' }, anagrafica: { nome: 'Mario Rossi' } },
                condominio: { option: { value: 3, label: 'Condominio Aurora' }, full: { nome: 'Condominio Aurora' } },
                anagrafiche: [], commenti: [], commentiInAttesa: [],
                ...campi,
            },
            commenti_config: { can_comment: true, can_create: true, can_moderate: true, can_publish: true },
        },
        global: { renderStubDefaultSlot: true, mocks: { route: (n: string) => `/${n}` } },
    });
}

const descrizione = (campi: Record<string, unknown>, altreProps: Record<string, unknown> = {}) =>
    monta(campi, altreProps).findComponent(ConfirmDialog).props('description');

describe('SegnalazioniView — la conferma di «Rendi pubblica»', () => {
    test('su una privata in moderazione dice che la vedranno quando sarà pubblicata e approvata', () => {
        expect(descrizione({ is_published: false, is_approved: false })).toBe('segnalazioni.privacy.make_public_description_pending');
    });

    test('su una privata approvata e rimessa in bozza dice lo stesso', () => {
        expect(descrizione({ is_published: 0, is_approved: 1 })).toBe('segnalazioni.privacy.make_public_description_pending');
    });

    test('su una privata pubblicata e approvata dice che la vedranno tutti', () => {
        expect(descrizione({ is_published: true, is_approved: true })).toBe('segnalazioni.privacy.make_public_description');
    });
});

describe('SegnalazioniView — la conferma dice quando l\'autore non la vedrà più (Coda 304)', () => {
    // Il fatto lo calcola il server (`rendi_pubblica.autore_perde_la_scheda`, provato dalle rotte in
    // `tests/Feature/Portale/AvvisiAllAutoreCheNonLaApreTest.php`): la pagina aggiunge la frase.
    test('con l\'autore fuori dal palazzo la conferma aggiunge che dopo non la vedrà più dal portale', () => {
        expect(descrizione({ is_published: true, is_approved: true }, { rendi_pubblica: { autore_perde_la_scheda: true } }))
            .toBe('segnalazioni.privacy.make_public_description segnalazioni.privacy.make_public_author_loses_access');
        expect(descrizione({ is_published: false, is_approved: false }, { rendi_pubblica: { autore_perde_la_scheda: true } }))
            .toBe('segnalazioni.privacy.make_public_description_pending segnalazioni.privacy.make_public_author_loses_access');
    });

    test('con l\'autore che la vedrà ancora, o senza il fatto, la conferma non aggiunge niente', () => {
        expect(descrizione({ is_published: true, is_approved: true }, { rendi_pubblica: { autore_perde_la_scheda: false } }))
            .toBe('segnalazioni.privacy.make_public_description');
        expect(descrizione({ is_published: true, is_approved: true })).toBe('segnalazioni.privacy.make_public_description');
    });
});

describe('SegnalazioniView — «Rendi pubblica» chiede conferma prima del comando (decisione 127.4)', () => {
    // Il comando non si annulla: la conferma è l'unica protezione. Il pulsante apre la conferma; solo la
    // conferma chiama la rotta. `PageHeaderGuide` è sostituito da un contenitore che mostra le azioni.
    afterEach(() => {
        vi.restoreAllMocks();
        permessi.puoApprovare = true;
    });

    function montaConAzioni(campi: Record<string, unknown>) {
        return shallowMount(SegnalazioniView, {
            props: {
                segnalazione: {
                    id: 9, subject: "Muffa nella camera «grande»", description: "Riguarda l'appartamento\ndel terzo piano", priority: 'alta',
                    stato: 'aperta', is_private: true, is_published: true, is_approved: true, is_locked: false, created_at: 'ieri',
                    created_by: { user: { name: 'mrossi' }, anagrafica: { nome: "Mario D'Angelo" } },
                    condominio: { option: { value: 3, label: "Condominio L'Aurora" }, full: { nome: "Condominio L'Aurora" } },
                    anagrafiche: [], commenti: [], commentiInAttesa: [],
                    ...campi,
                },
                commenti_config: { can_comment: true, can_create: true, can_moderate: true, can_publish: true },
            },
            global: {
                renderStubDefaultSlot: true,
                mocks: { route: (n: string) => `/${n}` },
                stubs: { PageHeaderGuide: { template: '<div><slot name="actions" /></div>' } },
            },
        });
    }

    const pulsante = (pagina: ReturnType<typeof montaConAzioni>) =>
        pagina.findAll('button').find((b) => b.text().includes('segnalazioni.privacy.make_public'));

    test('il pulsante apre la conferma e non chiama la rotta; la conferma la chiama, una volta, per quella segnalazione', async () => {
        const put = vi.spyOn(router, 'put').mockImplementation(() => undefined as never);
        const pagina = montaConAzioni({});

        expect(pagina.findComponent(ConfirmDialog).props('modelValue')).toBe(false);
        await pulsante(pagina)!.trigger('click');

        expect(pagina.findComponent(ConfirmDialog).props('modelValue')).toBe(true);
        expect(put).not.toHaveBeenCalled();

        pagina.findComponent(ConfirmDialog).vm.$emit('confirm');

        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0][0]).toBe('/segnalazioni.rendi-pubblica');
    });

    test('chiusa la conferma senza confermare, la rotta non parte', async () => {
        const put = vi.spyOn(router, 'put').mockImplementation(() => undefined as never);
        const pagina = montaConAzioni({});

        await pulsante(pagina)!.trigger('click');
        pagina.findComponent(ConfirmDialog).vm.$emit('cancel');
        pagina.findComponent(ConfirmDialog).vm.$emit('update:modelValue', false);

        expect(put).not.toHaveBeenCalled();
    });

    test('il pulsante c\'è solo su una privata, e solo per chi approva le segnalazioni', () => {
        expect(pulsante(montaConAzioni({}))).toBeDefined();
        expect(pulsante(montaConAzioni({ is_private: false }))).toBeUndefined();

        permessi.puoApprovare = false;
        expect(pulsante(montaConAzioni({}))).toBeUndefined();
    });
});

describe('SegnalazioniView — «Invia al manutentore» (Web Pro Italia, 03/12/2026)', () => {
    // Chi può girare la segnalazione lo dice il server (`puo_inoltrare`, lo stesso permesso della modifica): la pagina
    // mostra il pulsante, la finestra e la sezione «Inviata a». Gli altri leggono il registro solo se c'è qualcosa.
    const invio = { id: 1, fornitore: { id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico' }, canale: 'email', esito_invio: 'inviata', messaggio: null, quando: '2026-12-03T10:30:00', da: 'Giulia', origine: 'gestionale' };
    const fornitori = [{ id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico', ha_email: true, ha_telefono: true }];

    function montaConAzioni(altreProps: Record<string, unknown>) {
        return shallowMount(SegnalazioniView, {
            props: {
                ...altreProps,
                segnalazione: {
                    id: 9, subject: 'Perdita in cantina', description: 'Sotto la scala B', priority: 'alta', stato: 'aperta', is_private: false,
                    is_published: true, is_approved: true, is_locked: false, created_at: 'ieri', created_by: { user: { name: 'mrossi' }, anagrafica: { nome: 'Mario Rossi' } },
                    condominio: { option: { value: 3, label: 'Condominio Aurora' }, full: { nome: 'Condominio Aurora' } }, anagrafiche: [], commenti: [], commentiInAttesa: [],
                },
                commenti_config: { can_comment: true, can_create: true, can_moderate: true, can_publish: true },
            },
            global: { renderStubDefaultSlot: true, mocks: { route: (n: string) => `/${n}` }, stubs: { PageHeaderGuide: { template: '<div><slot name="actions" /></div>' } } },
        });
    }

    const finestra = (pagina: ReturnType<typeof montaConAzioni>) => pagina.findComponent({ name: 'InviaAlManutentore' });
    const sezione = (pagina: ReturnType<typeof montaConAzioni>) => pagina.findComponent({ name: 'InviataA' });

    test('chi può girarla ha il pulsante, che apre la finestra con l\'elenco dei fornitori, e la sezione «Inviata a» anche vuota', async () => {
        const pagina = montaConAzioni({ puo_inoltrare: true, inoltri: [], fornitori_per_inoltro: fornitori });

        expect(finestra(pagina).props('open')).toBe(false);
        expect(finestra(pagina).props('fornitori')).toEqual(fornitori);
        expect(finestra(pagina).props('segnalazioneId')).toBe(9);

        await pagina.find('[data-testid="invia-al-manutentore"]').trigger('click');
        expect(finestra(pagina).props('open')).toBe(true);

        expect(sezione(pagina).props()).toMatchObject({ segnalazioneId: 9, inoltri: [], puoInoltrare: true });
    });

    test('anche il pulsante della sezione apre la finestra', async () => {
        const pagina = montaConAzioni({ puo_inoltrare: true, inoltri: [invio], fornitori_per_inoltro: fornitori });

        sezione(pagina).vm.$emit('invia');
        await pagina.vm.$nextTick();

        expect(finestra(pagina).props('open')).toBe(true);
    });

    test('chi non può girarla non ha né il pulsante né la finestra; il registro lo legge solo se c\'è qualcosa', () => {
        const senza = montaConAzioni({ puo_inoltrare: false, inoltri: [], fornitori_per_inoltro: [] });
        expect(senza.find('[data-testid="invia-al-manutentore"]').exists()).toBe(false);
        expect(finestra(senza).exists()).toBe(false);
        expect(sezione(senza).exists()).toBe(false);

        const conRegistro = montaConAzioni({ puo_inoltrare: false, inoltri: [invio], fornitori_per_inoltro: [] });
        expect(finestra(conRegistro).exists()).toBe(false);
        expect(sezione(conRegistro).props()).toMatchObject({ inoltri: [invio], puoInoltrare: false });
    });

    test('una pagina che non riceve queste props (una versione precedente del server) resta com\'era', () => {
        const pagina = montaConAzioni({});

        expect(pagina.find('[data-testid="invia-al-manutentore"]').exists()).toBe(false);
        expect(sezione(pagina).exists()).toBe(false);
    });
});
