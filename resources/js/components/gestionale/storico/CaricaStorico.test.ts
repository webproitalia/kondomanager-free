// @vitest-environment jsdom

/**
 * La finestra «Carica storico» (Web Pro Italia, 23/11/2026): scelto il file parte l'anteprima con la mappa proposta dal gestionale; ogni cosa che
 * la persona cambia rende l'anteprima «da rifare», e finché non è rifatta la conferma resta spenta; la conferma manda gli stessi dati
 * dell'ultima anteprima; un doppione si sostituisce dicendolo; un rifiuto si legge con le sue righe.
 */
import { afterEach, describe, expect, test, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import type { Resoconto } from '@/lib/gestionale/storico';

const post = vi.fn();
vi.mock('axios', () => ({ default: { post: (...a: unknown[]) => post(...a) } }));

const Carica = (await import('./CaricaStorico.vue')).default;
const CampoFile = (await import('@/components/CampoFile.vue')).default;

const resoconto = (altro: Partial<Resoconto> = {}): Resoconto => ({
    salvabile: true, nessuna_riga: false, motivi: {}, avvisi: [], tipo: 'versamento_rata', tipo_nome: 'Versamenti rate',
    esercizio: { etichetta: 'Ordinario 2024', dal: '2024-01-01', al: '2024-12-31', esercizio_id: null }, sorgente: 'Danea Domustudio',
    modello: { chiave: 'danea.versamenti_rate', nome: 'Danea Domustudio: Versamenti rate', verificato: true },
    condominio_del_file: { nome: 'Le Magnolie', codice_fiscale: '91000000001', corrisponde: true },
    file: {
        nome: 'Movimenti_1.xls', fogli: [{ nome: 'Movimenti', righe: 11 }], foglio: 'Movimenti', riga_intestazione: 6, prime_righe: [{ riga: 1, celle: ['Movimenti'] }],
        colonne: [
            { lettera: 'A', nome: 'Protoc.', campo: 'numero', esempio: 'R1' }, { lettera: 'B', nome: 'Dt.compet.', campo: 'data_competenza', esempio: '15/01/2024' },
            { lettera: 'G', nome: 'Importo', campo: 'importo', esempio: '300' }, { lettera: 'L', nome: 'Riconciliato', campo: null, esempio: 'Sì' },
        ],
    },
    mappa: { foglio: 'Movimenti', riga_intestazione: 6, colonne: { numero: 'Protoc.', data_competenza: 'Dt.compet.', importo: 'Importo' } }, mappa_proposta: true,
    conteggi: { lette: 5, saltate: 0, vuote: 0, illeggibili: 0, senza_data_competenza: 0, fuori_esercizio: 0 },
    totali: { righe: 5, totale: 125050, entrate: 130050, uscite: -5000 }, dichiarati: null, saltate: [], illeggibili: [], fuori_esercizio: [], colonne_non_mappate: ['Riconciliato'],
    prime: [{ riga_file: 7, numero: 'R1', data_competenza: '2024-01-15', data_pagamento: null, descrizione: 'Rata nr. 1', importo: 30000, verso: 'entrata', conto: 'Rate', controparte: null, unita: 'Interno 1', anagrafica: 'ROSSI MARIO', risorsa: 'Banca', risorsa_destinazione: null }],
    ultime: [], collegamenti: { persone: 4, unita: 5, fornitori: 0 }, doppione: null, ...altro,
});

// Le finestre del kit si aprono in un portale: qui bastano i loro contenuti, in fila.
const scatola = { template: '<div><slot /></div>' };
const stubs = {
    Dialog: { props: ['open'], template: '<div v-if="open"><slot /></div>' },
    DialogContent: scatola, DialogHeader: scatola, DialogTitle: scatola, DialogDescription: scatola, DialogFooter: scatola,
};

let w: VueWrapper | null = null;
afterEach(() => {
    w?.unmount();
    w = null;
    post.mockReset();
});

const campi = [{ chiave: 'numero', nome: 'Numero o protocollo' }, { chiave: 'data_competenza', nome: 'Data di competenza' }, { chiave: 'importo', nome: 'Importo (con il segno)' }];
const tipi = [{ valore: 'movimento_gestione', nome: 'Movimenti di gestione' }, { valore: 'versamento_rata', nome: 'Versamenti rate' }];
const monta = () => {
    w = mount(Carica, { props: { open: true, indirizzo: '/admin/gestionale/5/storico', campi, tipi }, global: { stubs } });

    return w;
};
const scegliFile = async (pagina: VueWrapper) => {
    pagina.findComponent(CampoFile).vm.$emit('update:modelValue', new File(['x'], 'Movimenti_1.xls'));
    await flushPromises();
};
const modulo = (chiamata: number) => post.mock.calls[chiamata][1] as FormData;

describe('la finestra «Carica storico»', () => {
    test('scelto il file parte da sola l\'anteprima, con il solo file: la mappa la propone il gestionale', async () => {
        post.mockResolvedValueOnce({ data: resoconto() });
        const pagina = monta();
        expect(pagina.find('[data-testid="conferma-caricamento"]').attributes('disabled')).toBeDefined();

        await scegliFile(pagina);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/admin/gestionale/5/storico/anteprima');
        expect([...modulo(0).keys()]).toEqual(['file']);
        expect(pagina.find('[data-testid="riconosciuto"]').text()).toContain('Danea Domustudio: Versamenti rate');
        expect(pagina.find('[data-testid="righe-lette"]').text()).toBe('5');
        expect(pagina.find('[data-testid="totale-letto"]').text()).toBe('1.250,50 €');
        expect(pagina.findAll('[data-testid="riga-anteprima"]')).toHaveLength(1);
        // Le scelte prendono quello che il gestionale ha trovato.
        expect((pagina.find('[data-testid="scelta-tipo"]').element as HTMLSelectElement).value).toBe('versamento_rata');
        expect((pagina.find('[data-testid="scelta-esercizio"]').element as HTMLInputElement).value).toBe('Ordinario 2024');
        const conferma = pagina.find('[data-testid="conferma-caricamento"]');
        expect(conferma.attributes('disabled')).toBeUndefined();
        expect(conferma.text()).toBe('Conferma e carica 5 righe');
    });

    test('⚠️ i totali che la persona si aspetta partono con l\'anteprima rifatta, e finché non è rifatta la conferma è spenta', async () => {
        post.mockResolvedValueOnce({ data: resoconto() });
        const pagina = monta();
        await scegliFile(pagina);

        // Il campo delle righe è numerico: Vue lo restituisce come numero, e il modulo lo deve prendere lo stesso.
        await pagina.find('[data-testid="dichiarate-righe"]').setValue('5');
        await pagina.find('[data-testid="dichiarato-totale"]').setValue('1.250,49');
        expect(pagina.find('[data-testid="conferma-caricamento"]').attributes('disabled')).toBeDefined();

        post.mockResolvedValueOnce({ data: resoconto({ salvabile: false, motivi: { 'dichiarati.totale': 'Il totale dichiarato è 1.250,49 €, la somma delle righe lette è 1.250,50 €: non tornano al centesimo.' } }) });
        await pagina.find('[data-testid="aggiorna-anteprima"]').trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledTimes(2);
        expect(JSON.parse(modulo(1).get('dichiarati') as string)).toEqual({ righe: 5, totale: '1.250,49' });
        // La mappa non è stata toccata: non si manda, la ripropone il gestionale.
        expect(modulo(1).has('mappa')).toBe(false);
        expect(pagina.find('[data-testid="motivi"]').text()).toContain('non tornano al centesimo');
        expect(pagina.find('[data-testid="conferma-caricamento"]').attributes('disabled')).toBeDefined();
        expect(pagina.find('[data-testid="errore-caricamento"]').exists()).toBe(false);
    });

    test('una colonna cambiata a mano fa partire la mappa intera, con le lettere delle colonne', async () => {
        post.mockResolvedValueOnce({ data: resoconto() });
        const pagina = monta();
        await scegliFile(pagina);

        await pagina.find('[data-testid="apri-mappa"]').trigger('click');
        await pagina.find('[data-testid="colonna-numero"]').setValue('');
        post.mockResolvedValueOnce({ data: resoconto() });
        await pagina.find('[data-testid="aggiorna-anteprima"]').trigger('click');
        await flushPromises();

        expect(JSON.parse(modulo(1).get('mappa') as string)).toEqual({ foglio: 'Movimenti', riga_intestazione: 6, colonne: { data_competenza: 'B', importo: 'G' }, salta: {} });
    });

    test('la conferma manda gli stessi dati dell\'ultima anteprima, avvisa la pagina e chiude', async () => {
        post.mockResolvedValueOnce({ data: resoconto() });
        const pagina = monta();
        await scegliFile(pagina);

        post.mockResolvedValueOnce({ data: { salvato: true, messaggio: 'Lotto caricato nello storico: Versamenti rate Ordinario 2024 (lotto n. 9), 5 righe.', lotto: { id: 9 } } });
        await pagina.find('[data-testid="conferma-caricamento"]').trigger('click');
        await flushPromises();

        expect(post.mock.calls[1][0]).toBe('/admin/gestionale/5/storico/lotti');
        expect(modulo(1).get('tipo')).toBe('versamento_rata');
        expect(modulo(1).get('esercizio')).toBe('Ordinario 2024');
        expect(modulo(1).get('esercizio_dal')).toBe('2024-01-01');
        expect(pagina.emitted('caricato')).toEqual([[{ messaggio: 'Lotto caricato nello storico: Versamenti rate Ordinario 2024 (lotto n. 9), 5 righe.', lotto: 9 }]]);
        expect(pagina.emitted('update:open')).toEqual([[false]]);
    });

    test('un doppione dice quale lotto c\'è e si sostituisce con un clic: l\'anteprima riparte con «sostituisci_lotto»', async () => {
        const gia = { id: 3, tipo: 'versamento_rata', tipo_nome: 'Versamenti rate', esercizio: 'Ordinario 2024', righe: 5, caricato_il: '2026-11-20 10:00' };
        post.mockResolvedValueOnce({ data: resoconto({ salvabile: false, motivi: { doppione: 'C\'è già il lotto n. 3…' }, doppione: { lotto: gia as any, frase: 'C\'è già il lotto n. 3…' } }) });
        const pagina = monta();
        await scegliFile(pagina);

        expect(pagina.find('[data-testid="motivi"]').text()).toContain('C\'è già il lotto «Versamenti rate Ordinario 2024» (5 righe, caricato il 20/11/2026)');
        expect(pagina.find('[data-testid="conferma-caricamento"]').attributes('disabled')).toBeDefined();

        post.mockResolvedValueOnce({ data: resoconto() });
        await pagina.find('[data-testid="sostituisci-lotto"]').trigger('click');
        await flushPromises();

        expect(modulo(1).get('sostituisci_lotto')).toBe('3');
        expect(pagina.find('[data-testid="conferma-caricamento"]').attributes('disabled')).toBeUndefined();
    });

    test('un rifiuto della conferma si legge: la frase, le righe che non vanno, e niente chiusura', async () => {
        post.mockResolvedValueOnce({ data: resoconto() });
        const pagina = monta();
        await scegliFile(pagina);

        post.mockRejectedValueOnce({ response: { status: 422, data: {
            message: 'Il lotto non è stato caricato nello storico: 1 riga non si legge. Niente è stato salvato.',
            errors: { righe: ['1 riga non si legge (riga 9).', 'Riga 9: l\'importo non si legge («trecento»).'] },
            resoconto: resoconto({ salvabile: false, motivi: { righe: '1 riga non si legge (riga 9).' }, illeggibili: [{ riga: 9, campo: 'importo', valore: 'trecento', motivo: 'l\'importo non si legge' }] }),
        } } });
        await pagina.find('[data-testid="conferma-caricamento"]').trigger('click');
        await flushPromises();

        expect(pagina.find('[data-testid="errore-caricamento"]').text()).toContain('Niente è stato salvato').toContain('Riga 9: l\'importo non si legge («trecento»).');
        expect(pagina.find('[data-testid="illeggibili"]').text()).toContain('Riga 9: l\'importo non si legge («trecento»)');
        expect(pagina.emitted('caricato')).toBeUndefined();
        expect(pagina.emitted('update:open')).toBeUndefined();
    });

    test('il tipo e l\'esercizio che mancano si chiedono con le parole della finestra, non con i nomi dei campi; una riga saltata è «la riga saltata»', async () => {
        post.mockResolvedValueOnce({ data: resoconto({
            salvabile: false, modello: null, tipo: null, tipo_nome: null,
            esercizio: { etichetta: null, dal: null, al: null, esercizio_id: null },
            motivi: { tipo: 'Di che tipo sono queste righe? Indica «tipo»: movimento_gestione (Movimenti di gestione)…', esercizio: 'Di quale esercizio sono queste righe? Scrivi in «esercizio»…' },
            conteggi: { lette: 3, saltate: 1, vuote: 0, illeggibili: 0, senza_data_competenza: 0, fuori_esercizio: 0 }, saltate: [{ riga: 7, motivo: 'riga di totale', testo: 'Totale · 841,45' }],
        }) });
        const pagina = monta();
        await scegliFile(pagina);

        const motivi = pagina.find('[data-testid="motivi"]').text();
        expect(motivi).toContain('Scegli il tipo di righe, qui sopra');
        expect(motivi).toContain('Scrivi di quale esercizio sono le righe, qui sopra');
        expect(motivi).not.toContain('movimento_gestione');
        expect(pagina.find('[data-testid="apri-saltate"]').text()).toBe('Mostra la riga saltata');
    });

    test('quando l\'intestazione non si trova mostra l\'inizio del foglio, e la riga indicata parte senza colonne: le ripropone il gestionale', async () => {
        const senza = resoconto({ salvabile: false, modello: null, motivi: { 'mappa.riga_intestazione': 'Non trovo la riga con i nomi delle colonne…' }, conteggi: { lette: 0, saltate: 0, vuote: 0, illeggibili: 0, senza_data_competenza: 0, fuori_esercizio: 0 }, prime: [] });
        senza.file = { ...senza.file!, riga_intestazione: null, colonne: [], prime_righe: [{ riga: 1, celle: ['Estratto 2022'] }, { riga: 2, celle: ['Giorno', 'Voce', 'Euro'] }] };
        post.mockResolvedValueOnce({ data: senza });
        const pagina = monta();
        await scegliFile(pagina);

        // La mappa si apre da sola, con le prime righe del foglio com'è.
        expect(pagina.find('[data-testid="prime-righe-del-foglio"]').text()).toContain('Giorno');
        // Le colonne che mancano si leggono «non c'è», non una casella vuota.
        expect((pagina.find('[data-testid="colonna-importo"]').element as HTMLSelectElement).value).toBe('');
        await pagina.find('[data-testid="scelta-riga-intestazione"]').setValue('2');
        post.mockResolvedValueOnce({ data: resoconto({ modello: null }) });
        await pagina.find('[data-testid="aggiorna-anteprima"]').trigger('click');
        await flushPromises();

        expect(JSON.parse(modulo(1).get('mappa') as string)).toEqual({ foglio: 'Movimenti', riga_intestazione: 2, colonne: {}, salta: {} });
    });
});
