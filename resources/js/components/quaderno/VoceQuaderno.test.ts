// @vitest-environment jsdom

/**
 * Una voce del quaderno di lavoro (Web Pro Italia, 01/12/2026): stato, chi e condominio in vista, le tre parti scritte
 * (solo quelle che ci sono), i numeri del registro con il dettaglio a richiesta, i comandi.
 */
import { afterEach, describe, expect, test } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import VoceQuaderno from './VoceQuaderno.vue';
import type { Voce } from '@/lib/quaderno';

const voce = (altro: Partial<Voce> = {}): Voce => ({
    id: 12, titolo: 'Pagamenti fornitori', stato: 'in_corso', stato_nome: 'In corso',
    condominio: { id: 4, nome: 'Residenza Le Ginestre', eliminato: false },
    chi: { nome: 'Claude', autore: 'Claude (con la chiave di Studio Prova)', agente: true, chiave: { id: 2, nome: 'Claude' }, utente: { id: 7, nome: 'Studio Prova' } },
    inizio: '2026-11-30T09:12:00+00:00', fine: null, aggiornata: '2026-11-30T10:40:00+00:00', aggiornata_da: null,
    fatto: 'Pagate due fatture di Idraulica Aurora.', da_fare: 'Resta la fattura 31 di Pulizie Alba.', da_sapere: 'La cassa contanti non basta: non riprovare da lì.',
    riferimenti: [{ tipo: 'fattura', id: '31', nota: null }], messa_in_attesa_da: null,
    registro: {
        scritture: 3, rifiutate: 2, prove: 1, rifiuti_diversi: 1, condomini: [{ id: 4, nome: 'Residenza Le Ginestre' }], prima: null, ultima: null,
        funzioni: [
            { rotta: 'admin.gestionale.pagamenti-fornitori.store', nome: 'pagamenti fornitori · crea', metodo: 'POST', riuscite: 3, rifiutate: 2, prove: 1 },
        ],
        rifiuti: [{ rotta: 'admin.gestionale.pagamenti-fornitori.store', nome: 'pagamenti fornitori · crea', stato: 422, motivo: 'La cassa non ha abbastanza saldo per questo pagamento.', campi: 'cassa_id', volte: 2, ultima: null }],
    },
    ...altro,
});

let w: VueWrapper | null = null;
afterEach(() => { w?.unmount(); w = null; });

describe('una voce', () => {
    test('stato, titolo, chi (un assistente) e condominio in vista; le tre parti scritte, «da sapere» evidenziata; i riferimenti', () => {
        w = mount(VoceQuaderno, { props: { voce: voce() } });
        expect(w.get('[data-testid="stato-voce"]').text()).toBe('In corso');
        expect(w.get('[data-testid="stato-voce"]').classes()).toContain('bg-sky-100');
        expect(w.get('h3').text()).toBe('Pagamenti fornitori');
        expect(w.get('[data-testid="chi-voce"]').text()).toBe('Claude (chiave di Studio Prova)');
        expect(w.get('[data-testid="chi-voce"] [aria-label="Assistente AI"]').exists()).toBe(true);
        expect(w.get('[data-testid="condominio-voce"]').text()).toBe('Residenza Le Ginestre');
        expect(w.get('[data-testid="parte-fatto"]').text()).toContain('Pagate due fatture');
        expect(w.get('[data-testid="parte-da_fare"]').text()).toContain('Da dove ripartire');
        expect(w.get('[data-testid="parte-da_sapere"]').classes()).toContain('bg-amber-50');
        expect(w.get('[data-testid="riferimenti-voce"]').text()).toBe('fattura 31');
    });

    test('i numeri del registro in una riga; il dettaglio per funzione e le frasi dei rifiuti si aprono a richiesta', async () => {
        w = mount(VoceQuaderno, { props: { voce: voce() } });
        expect(w.get('[data-testid="registro-voce"]').text()).toContain('Dal registro: 3 scritture riuscite · 2 rifiutate · 1 prova');
        expect(w.get('[data-testid="registro-voce"]').text()).toContain('leggi il perché');
        expect(w.find('[data-testid="registro-dettagli"]').exists()).toBe(false);

        await w.get('[data-testid="registro-voce"] button').trigger('click');
        const dettagli = w.get('[data-testid="registro-dettagli"]');
        expect(dettagli.text()).toContain('pagamenti fornitori · crea');
        expect(w.get('[data-testid="rifiuto-voce"]').text()).toContain('2 volte · campi: cassa_id');
        expect(w.get('[data-testid="rifiuto-voce"]').text()).toContain('La cassa non ha abbastanza saldo per questo pagamento.');
        expect(dettagli.text()).toContain('Condomìni toccati: Residenza Le Ginestre');
    });

    test('una nota di una persona, finita, senza registro: niente «Segna finita», niente numeri; senza testi lo dice', () => {
        w = mount(VoceQuaderno, { props: { voce: voce({
            stato: 'finito', stato_nome: 'Finito', fine: '2026-11-30T11:00:00+00:00', fatto: null, da_fare: null, da_sapere: null, riferimenti: [], registro: null, condominio: null,
            chi: { nome: 'Segreteria', autore: 'Segreteria', agente: false, chiave: null, utente: { id: 3, nome: 'Segreteria' } },
        }) } });
        expect(w.get('[data-testid="chi-voce"] [aria-label="Persona"]').exists()).toBe(true);
        expect(w.get('[data-testid="condominio-voce"]').text()).toBe('Tutto lo studio');
        expect(w.find('[data-testid="chiudi-voce"]').exists()).toBe(false);
        expect(w.find('[data-testid="registro-voce"]').exists()).toBe(false);
        expect(w.text()).toContain('Niente di scritto, per ora.');
        expect(w.get('[data-testid="tempi-voce"]').text()).toContain('finita');
    });

    test('una nota nata già «in attesa» dice solo quando è stata scritta', () => {
        w = mount(VoceQuaderno, { props: { voce: voce({ stato: 'in_attesa', stato_nome: 'In attesa', inizio: '2026-11-30T17:12:00+00:00', fine: '2026-11-30T17:12:00+00:00', aggiornata: '2026-11-30T17:12:00+00:00', registro: null }) } });
        expect(w.get('[data-testid="tempi-voce"]').text()).not.toContain('ferma');
        expect(w.get('[data-testid="tempi-voce"]').text()).not.toContain('aggiornata');
    });

    test('messa in attesa da un\'altra voce della stessa chiave: lo dice', () => {
        w = mount(VoceQuaderno, { props: { voce: voce({ stato: 'in_attesa', stato_nome: 'In attesa', fine: '2026-11-30T10:50:00+00:00', messa_in_attesa_da: { id: 13, titolo: 'Solleciti' } }) } });
        expect(w.get('[data-testid="sospesa-voce"]').text()).toBe('In attesa perché con la stessa chiave è stata aperta la voce n. 13 «Solleciti».');
        expect(w.get('[data-testid="stato-voce"]').classes()).toContain('bg-amber-100');
    });

    test('i comandi chiedono alla pagina: modifica e segna finita', async () => {
        w = mount(VoceQuaderno, { props: { voce: voce() } });
        await w.get('[data-testid="modifica-voce"]').trigger('click');
        await w.get('[data-testid="chiudi-voce"]').trigger('click');
        expect(w.emitted('modifica')?.[0]?.[0]).toMatchObject({ id: 12 });
        expect(w.emitted('chiudi')?.[0]?.[0]).toMatchObject({ id: 12 });
    });
});
