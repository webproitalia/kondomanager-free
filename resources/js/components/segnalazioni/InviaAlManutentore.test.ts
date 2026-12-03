// @vitest-environment jsdom

/**
 * «Invia al manutentore» nella scheda di una segnalazione (Web Pro Italia, 03/12/2026): la finestra e la sezione
 * «Inviata a». Si montano i componenti veri; il server è finto (le risposte sono scritte come le manda
 * `SegnalazioneInoltroController`).
 *
 * - La finestra: l'elenco dei fornitori per mestiere con la ricerca; «Email» solo per chi ha un'email in scheda;
 *   «L'ho già avvisato io» con il menu piccolo del modo; il testo dell'email precompilato con quello proposto dal
 *   server e modificabile; «Invia» o «Annota» chiamano la rotta con i campi giusti; l'errore del server si legge.
 * - La sezione: una riga per invio, la dicitura «dall'app dei condòmini», il cestino solo sulle righe nate nel
 *   gestionale e solo per chi può girare la segnalazione, con la conferma prima di togliere.
 *
 * Che cosa NON copre: il server (nei test PHP `InviaAlManutentoreTest`) e l'aspetto vero. Tutti i nomi sono finti.
 */

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import type { FornitorePerInoltro, Inoltro } from '@/lib/segnalazioni/inoltri';

const axiosGet = vi.fn();
const post = vi.fn();
const elimina = vi.fn();

vi.mock('axios', () => ({ default: { get: (...a: unknown[]) => axiosGet(...a) } }));
vi.mock('@inertiajs/vue3', () => ({ router: { post: (...a: unknown[]) => post(...a), delete: (...a: unknown[]) => elimina(...a) } }));
vi.mock('@/composables/permissions', () => ({ usePermission: () => ({ generateRoute: (nome: string) => `admin.${nome}` }) }));
(globalThis as unknown as { route: unknown }).route = (nome: string, parametri?: Record<string, unknown>) =>
    `/${nome}/${parametri?.segnalazione ?? ''}${parametri?.inoltro ? `/${parametri.inoltro}` : ''}`;

const InviaAlManutentore = (await import('./InviaAlManutentore.vue')).default;
const InviataA = (await import('./InviataA.vue')).default;

const PROPOSTA = 'Buongiorno, l\'amministratore del Condominio Aurora (Via dei Tigli 12 Frosinone) chiede un intervento.\n\nProblema: Perdita in cantina';

const fornitori: FornitorePerInoltro[] = [
    { id: 3, nome: 'Zeta Luce', categoria: 'Elettricista', ha_email: false, ha_telefono: true },
    { id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico', ha_email: true, ha_telefono: true },
    { id: 9, nome: 'Senza Mestiere', categoria: null, ha_email: false, ha_telefono: false },
];

/** La risposta di `…inoltri.proposta`, con o senza il fornitore. */
function proposta(fornitoreId: number | null, extra: Record<string, unknown> = {}) {
    const f = fornitori.find((x) => x.id === fornitoreId);

    return { data: {
        oggetto: 'Richiesta di intervento · Condominio Aurora · Perdita in cantina', messaggio: PROPOSTA, posta_accesa: true,
        fornitore: f ? { ...f, email: f.ha_email ? 'bianchi@prova.it' : null, telefono: f.ha_telefono ? '0775 000001' : null, cellulare: null } : null,
        ...extra,
    } };
}

let finestra: VueWrapper | null = null;

async function apri(extra: Record<string, unknown> = {}) {
    axiosGet.mockImplementation((_url: string, opzioni?: { params?: { fornitore_id?: number } }) => Promise.resolve(proposta(opzioni?.params?.fornitore_id ?? null, extra)));
    finestra = mount(InviaAlManutentore, { attachTo: document.body, props: { open: false, segnalazioneId: 9, fornitori } });
    await finestra.setProps({ open: true });
    await flushPromises();
}

const qui = <T extends Element = HTMLElement>(testid: string) => document.body.querySelector<T>(`[data-testid="${testid}"]`);
const testo = () => (document.body.textContent ?? '').replace(/\s+/g, ' ');

async function clicca(testid: string) {
    qui<HTMLButtonElement>(testid)!.click();
    await flushPromises();
}

async function scrivi(testid: string, valore: string) {
    const campo = qui<HTMLTextAreaElement | HTMLInputElement | HTMLSelectElement>(testid)!;
    campo.value = valore;
    campo.dispatchEvent(new Event(campo.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    await flushPromises();
}

beforeEach(() => {
    axiosGet.mockReset();
    post.mockReset();
    elimina.mockReset();
});

afterEach(() => {
    finestra?.unmount();
    finestra = null;
    document.body.innerHTML = '';
});

describe('la finestra «Invia al manutentore»', () => {
    test('all\'apertura chiede il testo proposto e mostra i fornitori per mestiere; «Invia» aspetta la scelta', async () => {
        await apri();

        expect(axiosGet).toHaveBeenCalledTimes(1);
        expect(axiosGet.mock.calls[0][0]).toBe('/admin.segnalazioni.inoltri.proposta/9');
        expect([...document.body.querySelectorAll('[data-testid="mestiere"]')].map((e) => e.textContent?.trim())).toEqual(['Elettricista', 'Idraulico', 'Senza categoria']);
        expect(testo()).toContain('Zeta Luce');
        expect(qui<HTMLButtonElement>('conferma-inoltro')!.disabled).toBe(true);
        expect(qui('testo-email')).toBeNull();
    });

    test('la ricerca stringe l\'elenco per nome o per mestiere, e dice quando non trova nessuno', async () => {
        await apri();

        await scrivi('cerca-fornitore', 'idraul');
        expect(qui('fornitore-7')).not.toBeNull();
        expect(qui('fornitore-3')).toBeNull();

        await scrivi('cerca-fornitore', 'muratore');
        expect(qui('nessun-fornitore')).not.toBeNull();
    });

    test('⚠️ scelto un fornitore con l\'email: «Email» con il testo proposto, che si corregge; «Invia» manda l\'email dal gestionale', async () => {
        await apri();
        await clicca('fornitore-7');

        expect(axiosGet).toHaveBeenLastCalledWith('/admin.segnalazioni.inoltri.proposta/9', { params: { fornitore_id: 7 } });
        expect(qui('modo-email')!.getAttribute('aria-pressed')).toBe('true');
        expect(qui<HTMLTextAreaElement>('testo-email')!.value).toBe(PROPOSTA);
        expect(qui('recapiti')!.textContent!.replace(/\s+/g, ' ').trim()).toBe('Termoidraulica Bianchi · bianchi@prova.it · tel. 0775 000001');
        expect(qui('conferma-inoltro')!.textContent).toContain('Invia');

        await scrivi('testo-email', 'Buongiorno, può passare domani?');
        await clicca('conferma-inoltro');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/admin.segnalazioni.inoltri.store/9');
        expect(post.mock.calls[0][1]).toEqual({ fornitore_id: 7, canale: 'email', messaggio: 'Buongiorno, può passare domani?', invia_email: true });
    });

    test('il testo già corretto non viene sostituito da quello proposto quando si cambia fornitore', async () => {
        await apri();
        await clicca('fornitore-7');
        await scrivi('testo-email', 'Testo mio');
        await clicca('fornitore-7');

        expect(qui<HTMLTextAreaElement>('testo-email')!.value).toBe('Testo mio');
    });

    test('⚠️ un fornitore senza email: «Email» è spenta, resta «L\'ho già avvisato io» con il menu del modo, e il pulsante è «Annota»', async () => {
        await apri();
        await clicca('fornitore-3');

        expect(qui<HTMLButtonElement>('modo-email')!.disabled).toBe(true);
        expect(qui('modo-email')!.textContent).toContain('Non ha un\'email in scheda');
        expect(qui('modo-avvisato')!.getAttribute('aria-pressed')).toBe('true');
        expect(qui('testo-email')).toBeNull();
        expect([...qui<HTMLSelectElement>('come-avvisato')!.options].map((o) => o.textContent?.trim())).toEqual(['Per telefono', 'Su WhatsApp', 'A voce', 'Con una mia email', 'Per PEC', 'In un altro modo']);
        expect(qui('conferma-inoltro')!.textContent).toContain('Annota');

        await scrivi('come-avvisato', 'whatsapp');
        await scrivi('nota-avviso', 'Passa giovedì mattina.');
        await clicca('conferma-inoltro');

        expect(post.mock.calls[0][1]).toEqual({ fornitore_id: 3, canale: 'whatsapp', messaggio: 'Passa giovedì mattina.', invia_email: false });
    });

    test('anche chi ha l\'email si può segnare come già avvisato: dal gestionale non parte niente', async () => {
        await apri();
        await clicca('fornitore-7');
        await clicca('modo-avvisato');
        await clicca('conferma-inoltro');

        expect(post.mock.calls[0][1]).toEqual({ fornitore_id: 7, canale: 'telefono', messaggio: null, invia_email: false });
    });

    test('⚠️ con la posta spenta lo dice prima dell\'invio', async () => {
        await apri({ posta_accesa: false });
        await clicca('fornitore-7');

        expect(qui('posta-spenta')!.textContent).toContain('La posta del gestionale è spenta: l\'email non partirà e resterà solo l\'annotazione.');
    });

    test('l\'errore del server si legge nella finestra, che resta aperta; a invio riuscito si chiude', async () => {
        await apri();
        await clicca('fornitore-7');
        await clicca('conferma-inoltro');

        const opzioni = post.mock.calls[0][2] as { onError: (e: Record<string, string>) => void; onSuccess: () => void };
        opzioni.onError({ canale: 'Termoidraulica Bianchi non ha un\'email nella sua scheda.' });
        await flushPromises();
        expect(qui('errore-inoltro')!.textContent).toBe('Termoidraulica Bianchi non ha un\'email nella sua scheda.');
        expect(finestra!.emitted('update:open')).toBeUndefined();

        opzioni.onSuccess();
        await flushPromises();
        expect(finestra!.emitted('update:open')!.at(-1)).toEqual([false]);
    });

    test('se la proposta non arriva la finestra funziona lo stesso: il testo resta vuoto e il gestionale userà quello proposto', async () => {
        axiosGet.mockRejectedValue(new Error('rete'));
        finestra = mount(InviaAlManutentore, { attachTo: document.body, props: { open: false, segnalazioneId: 9, fornitori } });
        await finestra.setProps({ open: true });
        await flushPromises();
        await clicca('fornitore-7');
        await clicca('conferma-inoltro');

        expect(post.mock.calls[0][1]).toEqual({ fornitore_id: 7, canale: 'email', messaggio: null, invia_email: true });
    });

    test('la finestra dice «manutentore» e «fornitore», mai «studio»', async () => {
        await apri({ posta_accesa: false });
        await clicca('fornitore-7');

        expect(testo().toLowerCase()).not.toContain('studio');
        expect(testo()).toContain('Invia al manutentore');
    });
});

describe('la sezione «Inviata a»', () => {
    const invii: Inoltro[] = [
        { id: 1, fornitore: { id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico' }, canale: 'email', esito_invio: 'inviata', messaggio: 'Può passare?', quando: '2026-12-03T10:30:00', da: 'Giulia', origine: 'gestionale' },
        { id: 2, fornitore: { id: 3, nome: 'Zeta Luce', categoria: 'Elettricista' }, canale: 'whatsapp', esito_invio: 'non_inviata', messaggio: null, quando: '2026-12-03T11:00:00', da: 'Portiere Prova', origine: 'portineria' },
        { id: 3, fornitore: { id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico' }, canale: 'email', esito_invio: 'errore', messaggio: 'Riprovo.', quando: '2026-12-03T12:00:00', da: 'Giulia', origine: 'gestionale' },
    ];

    function sezione(props: Record<string, unknown> = {}) {
        finestra = mount(InviataA, { attachTo: document.body, props: { segnalazioneId: 9, inoltri: invii, puoInoltrare: true, ...props } });

        return finestra;
    }

    const riga = (id: number) => qui(`invio-${id}`)!.textContent!.replace(/\s+/g, ' ').trim();
    /** I pezzi della riga sotto il nome, com'è scritta: il modo, quando, da chi, separati dal puntino. */
    const dettagli = (id: number) => [...qui(`invio-${id}`)!.querySelectorAll('[data-testid="dettagli-invio"] > span')].map((e) => e.textContent!.trim()).join(' ');

    test('una riga per invio: il fornitore con il mestiere, il modo, quando e da chi', () => {
        sezione();

        expect(riga(1)).toContain('Termoidraulica Bianchi (Idraulico)');
        expect(dettagli(1)).toBe('email · 03/12/2026 10:30 · da Giulia');
        expect(riga(2)).toContain('Zeta Luce (Elettricista)');
        expect(dettagli(2)).toBe('WhatsApp · 03/12/2026 11:00 · da Portiere Prova');
    });

    test('⚠️ l\'invio arrivato dall\'app porta la dicitura «dall\'app dei condòmini» e non ha il cestino; quelli nati qui sì', () => {
        sezione();

        expect(qui('invio-2')!.querySelector('[data-testid="dall-app"]')!.textContent).toContain('dall\'app dei condòmini');
        expect(qui('invio-2')!.querySelector('[data-testid="togli-invio"]')).toBeNull();
        expect(qui('invio-1')!.querySelector('[data-testid="dall-app"]')).toBeNull();
        expect(qui('invio-1')!.querySelector('[data-testid="togli-invio"]')).not.toBeNull();
    });

    test('un\'email non riuscita si vede sulla riga', () => {
        sezione();

        expect(qui('invio-3')!.querySelector('[data-testid="nota-esito"]')!.textContent).toContain('email non riuscita');
        expect(qui('invio-1')!.querySelector('[data-testid="nota-esito"]')).toBeNull();
    });

    test('⚠️ il cestino chiede conferma, e solo la conferma chiama la rotta per quell\'invio', async () => {
        const s = sezione();

        qui('invio-1')!.querySelector<HTMLButtonElement>('[data-testid="togli-invio"]')!.click();
        await flushPromises();

        expect(s.findComponent(ConfirmDialog).props('modelValue')).toBe(true);
        expect(s.findComponent(ConfirmDialog).props('description')).toContain('Termoidraulica Bianchi (Idraulico)');
        expect(elimina).not.toHaveBeenCalled();

        s.findComponent(ConfirmDialog).vm.$emit('confirm');

        expect(elimina).toHaveBeenCalledTimes(1);
        expect(elimina.mock.calls[0][0]).toBe('/admin.segnalazioni.inoltri.destroy/9/1');
    });

    test('il testo mandato si apre e si richiude', async () => {
        sezione();

        expect(qui('testo-invio')).toBeNull();
        qui('invio-1')!.querySelector<HTMLButtonElement>('[data-testid="mostra-testo"]')!.click();
        await flushPromises();
        expect(qui('testo-invio')!.textContent).toBe('Può passare?');
        // Un invio senza testo non ha niente da aprire.
        expect(qui('invio-2')!.querySelector('[data-testid="mostra-testo"]')).toBeNull();
    });

    test('chi non può girare la segnalazione legge il registro, senza cestini e senza il pulsante', () => {
        sezione({ puoInoltrare: false });

        expect(riga(1)).toContain('Termoidraulica Bianchi (Idraulico)');
        expect(document.body.querySelector('[data-testid="togli-invio"]')).toBeNull();
        expect(qui('invia-dal-riquadro')).toBeNull();
    });

    test('senza invii lo dice, e il pulsante «Invia al manutentore» apre la finestra', async () => {
        const s = sezione({ inoltri: [] });

        expect(qui('nessun-invio')!.textContent).toContain('non è ancora stata girata a un manutentore');
        qui<HTMLButtonElement>('invia-dal-riquadro')!.click();
        await flushPromises();
        expect(s.emitted('invia')).toHaveLength(1);
    });
});
