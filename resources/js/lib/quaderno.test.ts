/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): le parole della pagina. Le ore sono sempre quelle italiane, i numeri
 * del registro in una riga sola, i filtri nell'indirizzo senza quelli vuoti, e la nota che parte verso il server.
 */
import { describe, expect, test } from 'vitest';
import { datiNota, giornoDi, nomeChi, nomeCondominio, nomeGiorno, nomeRiferimento, notaDa, parametri, quando, riassuntoRegistro, type Voce } from './quaderno';

const voce = (altro: Partial<Voce> = {}): Voce => ({
    id: 12, titolo: 'Incassi di novembre', stato: 'in_corso', stato_nome: 'In corso',
    condominio: { id: 4, nome: 'Residenza Le Ginestre', eliminato: false },
    chi: { nome: 'Claude', autore: 'Claude (con la chiave di Studio Prova)', agente: true, chiave: { id: 2, nome: 'Claude' }, utente: { id: 7, nome: 'Studio Prova' } },
    inizio: '2026-11-30T09:12:00+00:00', fine: null, aggiornata: '2026-11-30T10:40:00+00:00', aggiornata_da: null,
    fatto: 'Registrati 4 incassi.', da_fare: null, da_sapere: null, riferimenti: [], messa_in_attesa_da: null, registro: null, ...altro,
});

describe('le ore', () => {
    // Le 23:30 UTC del 30 novembre sono già il primo dicembre in Italia.
    const adesso = new Date('2026-12-01T09:00:00Z');

    test('si leggono nell\'ora italiana, con «oggi» e «ieri»', () => {
        expect(giornoDi('2026-11-30T23:30:00Z')).toBe('2026-12-01');
        expect(quando('2026-12-01T08:05:00Z', adesso)).toBe('oggi alle 09:05');
        expect(quando('2026-11-30T17:03:00Z', adesso)).toBe('ieri alle 18:03');
        expect(quando('2026-11-27T09:12:00Z', adesso)).toBe('ven 27/11 alle 10:12');
        expect(quando(null, adesso)).toBe('—');
    });

    test('un giorno del registro in parole', () => {
        expect(nomeGiorno('2026-12-01', adesso)).toBe('oggi');
        expect(nomeGiorno('2026-11-30', adesso)).toBe('ieri');
        expect(nomeGiorno('2026-11-27', adesso)).toBe('ven 27/11');
    });
});

test('i numeri del registro in una riga, al singolare e al plurale, senza le parti a zero', () => {
    expect(riassuntoRegistro({ scritture: 12, rifiutate: 3, prove: 5 })).toBe('12 scritture riuscite · 3 rifiutate · 5 prove');
    expect(riassuntoRegistro({ scritture: 1, rifiutate: 0, prove: 1 })).toBe('1 scrittura riuscita · 1 prova');
    expect(riassuntoRegistro({ scritture: 0, rifiutate: 0, prove: 0 })).toBe('');
    expect(riassuntoRegistro(null)).toBe('');
});

test('chi, il condominio e i riferimenti in parole', () => {
    expect(nomeChi(voce())).toBe('Claude (chiave di Studio Prova)');
    expect(nomeChi(voce({ chi: { nome: 'Segreteria', autore: 'Segreteria', agente: false, chiave: null, utente: { id: 3, nome: 'Segreteria' } } }))).toBe('Segreteria');
    expect(nomeCondominio(voce().condominio)).toBe('Residenza Le Ginestre');
    expect(nomeCondominio(null)).toBe('Tutto lo studio');
    expect(nomeCondominio({ id: null, nome: 'Residenza Le Ginestre', eliminato: true })).toBe('Residenza Le Ginestre (eliminato)');
    expect(nomeRiferimento({ tipo: 'assemblea', id: '9', nota: 'seconda convocazione' })).toBe('assemblea 9 — seconda convocazione');
    expect(nomeRiferimento({ tipo: 'nota', id: null, nota: 'il file di ottobre' })).toBe('nota — il file di ottobre');
});

test('i filtri nell\'indirizzo: senza quelli vuoti, e un cambio di filtro riparte dalla prima pagina', () => {
    expect(parametri({ stato: 'in_corso', page: 3, search: '' }, { condominio: '4' })).toEqual({ stato: 'in_corso', condominio: '4' });
    expect(parametri({ stato: 'in_corso', page: 3 }, { stato: null })).toEqual({});
    expect(parametri({ stato: 'finito' }, { page: 2 })).toEqual({ stato: 'finito', page: '2' });
});

test('la nota: nuova nasce «da riprendere», presa da una voce porta i suoi testi; verso il server lo studio è null e i testi vuoti pure', () => {
    expect(notaDa(null)).toEqual({ titolo: '', condominio_id: '', fatto: '', da_fare: '', da_sapere: '', stato: 'in_attesa' });
    expect(notaDa(voce())).toMatchObject({ titolo: 'Incassi di novembre', condominio_id: '4', fatto: 'Registrati 4 incassi.', stato: 'in_corso' });
    expect(datiNota({ titolo: '  Domani ricomincia dalla Residenza Le Ginestre ', condominio_id: '', fatto: ' ', da_fare: 'Incassi di ottobre', da_sapere: '', stato: 'in_attesa' }))
        .toEqual({ titolo: 'Domani ricomincia dalla Residenza Le Ginestre', condominio_id: null, fatto: null, da_fare: 'Incassi di ottobre', da_sapere: null, stato: 'in_attesa' });
    expect(datiNota({ ...notaDa(voce()) }).condominio_id).toBe(4);
});
