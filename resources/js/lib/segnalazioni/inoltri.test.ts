/**
 * «Invia al manutentore» (Web Pro Italia, 03/12/2026): quello che la scheda di una segnalazione dice e chiede.
 *
 * - La riga del registro: «Termoidraulica Bianchi (Idraulico) · email · 03/12/2026 10:30 · da Giulia».
 * - L'elenco fra cui scegliere, per mestiere, con la ricerca nel nome e nel mestiere.
 * - Quello che la finestra manda: con «Email» scrive il gestionale; con «L'ho già avvisato io» resta la sola annotazione,
 *   anche quando il modo è «Con una mia email».
 *
 * Tutti i nomi sono finti.
 */

import { describe, expect, test } from 'vitest';
import {
    MODI_GIA_AVVISATO, SENZA_CATEGORIA, corpoInoltro, dallApp, dettagliInoltro, fornitoriPerMestiere, nomeCanale, nomeFornitore, notaEsito,
    quandoLeggibile, rigaInoltro, type FornitorePerInoltro, type Inoltro,
} from '@/lib/segnalazioni/inoltri';

const invio = (campi: Partial<Inoltro> = {}): Inoltro => ({
    id: 1, fornitore: { id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico' }, canale: 'email', esito_invio: 'inviata',
    messaggio: 'Può passare?', quando: '2026-12-03T10:30:00', da: 'Giulia', origine: 'gestionale', ...campi,
});

const fornitori: FornitorePerInoltro[] = [
    { id: 3, nome: 'Zeta Luce', categoria: 'Elettricista', ha_email: false, ha_telefono: true },
    { id: 2, nome: 'Alfa Idraulica', categoria: 'Idraulico', ha_email: true, ha_telefono: false },
    { id: 7, nome: 'Termoidraulica Bianchi', categoria: 'Idraulico', ha_email: true, ha_telefono: true },
    { id: 9, nome: 'Senza Mestiere', categoria: null, ha_email: false, ha_telefono: false },
];

describe('la riga del registro degli invii', () => {
    test('il fornitore con il mestiere, il modo, quando e da chi', () => {
        expect(rigaInoltro(invio())).toBe('Termoidraulica Bianchi (Idraulico) · email · 03/12/2026 10:30 · da Giulia');
    });

    test('senza mestiere, senza autore e senza data la riga resta leggibile', () => {
        expect(rigaInoltro(invio({ fornitore: { id: 9, nome: 'Senza Mestiere', categoria: null }, canale: 'a_voce', da: null, quando: null }))).toBe('Senza Mestiere · a voce');
        expect(nomeFornitore({ fornitore: null })).toBe('Fornitore non più in elenco');
        expect(dettagliInoltro(invio({ canale: 'whatsapp', da: 'Portiere Prova' }))).toEqual(['WhatsApp', '03/12/2026 10:30', 'da Portiere Prova']);
    });

    test('i modi si leggono in italiano, e una data che non si legge resta com\'è', () => {
        expect(['email', 'whatsapp', 'telefono', 'pec', 'a_voce', 'altro'].map(nomeCanale)).toEqual(['email', 'WhatsApp', 'telefono', 'PEC', 'a voce', 'altro modo']);
        expect(nomeCanale('piccione')).toBe('piccione');
        expect(quandoLeggibile('non-una-data')).toBe('non-una-data');
        expect(quandoLeggibile(null)).toBe('');
    });

    test('«dall\'app dei condòmini» è ogni invio che non nasce nel gestionale', () => {
        expect(dallApp(invio())).toBe(false);
        expect(dallApp(invio({ origine: 'portineria' }))).toBe(true);
    });

    test('la posta: un\'email non riuscita si dice in rosso; un\'«email» del gestionale mai partita è solo un\'annotazione; il resto non ha note', () => {
        expect(notaEsito(invio({ esito_invio: 'errore' }))).toEqual({ testo: 'email non riuscita', tono: 'rosso' });
        expect(notaEsito(invio({ esito_invio: 'non_inviata' }))).toEqual({ testo: 'non partita dal gestionale: solo annotazione', tono: 'giallo' });
        expect(notaEsito(invio())).toBeNull();
        expect(notaEsito(invio({ canale: 'telefono', esito_invio: 'non_inviata' }))).toBeNull();
        // Un'email mandata dall'app: l'ha mandata lei, il gestionale non ha niente da dire.
        expect(notaEsito(invio({ origine: 'portineria', esito_invio: 'non_inviata' }))).toBeNull();
    });
});

describe('l\'elenco dei fornitori fra cui scegliere', () => {
    test('per mestiere, nell\'ordine in cui arrivano, con quelli senza categoria in un gruppo a parte', () => {
        expect(fornitoriPerMestiere(fornitori).map((g) => [g.categoria, g.fornitori.map((f) => f.nome)])).toEqual([
            ['Elettricista', ['Zeta Luce']],
            ['Idraulico', ['Alfa Idraulica', 'Termoidraulica Bianchi']],
            [SENZA_CATEGORIA, ['Senza Mestiere']],
        ]);
    });

    test('la ricerca guarda il nome e il mestiere, senza badare a maiuscole e accenti; tutte le parole devono esserci', () => {
        expect(fornitoriPerMestiere(fornitori, 'IDRAUL').flatMap((g) => g.fornitori.map((f) => f.nome))).toEqual(['Alfa Idraulica', 'Termoidraulica Bianchi']);
        expect(fornitoriPerMestiere(fornitori, 'bianchi idraulico').flatMap((g) => g.fornitori.map((f) => f.nome))).toEqual(['Termoidraulica Bianchi']);
        expect(fornitoriPerMestiere(fornitori, 'lùce').flatMap((g) => g.fornitori.map((f) => f.nome))).toEqual(['Zeta Luce']);
        expect(fornitoriPerMestiere(fornitori, 'muratore')).toEqual([]);
    });
});

describe('quello che la finestra manda al gestionale', () => {
    const scelta = { fornitoreId: 7, come: 'whatsapp' as const, testoEmail: '  Buongiorno, può passare?  ', nota: ' Passa giovedì. ' };

    test('con «Email» scrive il gestionale, con il testo dell\'email', () => {
        expect(corpoInoltro({ ...scelta, modo: 'email' })).toEqual({ fornitore_id: 7, canale: 'email', messaggio: 'Buongiorno, può passare?', invia_email: true });
        // Senza testo il gestionale usa quello proposto.
        expect(corpoInoltro({ ...scelta, modo: 'email', testoEmail: ' ' }).messaggio).toBeNull();
    });

    test('con «L\'ho già avvisato io» resta l\'annotazione: il modo scelto, la nota, e dal gestionale non parte niente', () => {
        expect(corpoInoltro({ ...scelta, modo: 'avvisato' })).toEqual({ fornitore_id: 7, canale: 'whatsapp', messaggio: 'Passa giovedì.', invia_email: false });
        expect(corpoInoltro({ ...scelta, modo: 'avvisato', come: 'email', nota: '' })).toEqual({ fornitore_id: 7, canale: 'email', messaggio: null, invia_email: false });
    });

    test('il menu di «L\'ho già avvisato io» offre i sei modi che il gestionale accetta', () => {
        expect(MODI_GIA_AVVISATO.map((m) => m.canale).sort()).toEqual(['a_voce', 'altro', 'email', 'pec', 'telefono', 'whatsapp']);
        expect(MODI_GIA_AVVISATO[0]).toEqual({ canale: 'telefono', etichetta: 'Per telefono' });
    });
});
