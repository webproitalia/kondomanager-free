/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): le parole della pagina. Le ore sono sempre quelle italiane, i numeri
 * del registro in una riga, i filtri nell'indirizzo senza quelli vuoti, e la nota che parte verso il server.
 */
import { describe, expect, test } from 'vitest';
import { datiModulo, giornoDi, moduloDa, moduloPieno, nomeCondominio, parametri, quando, riassuntoRegistro, type Nota, type Registro } from './quaderno';

const adesso = new Date('2026-12-01T09:00:00Z');

describe('le ore', () => {
    test('si leggono nell\'ora italiana, con «oggi» e «ieri»', () => {
        // Le 23:30 UTC del 30 novembre sono già il primo dicembre in Italia.
        expect(giornoDi('2026-11-30T23:30:00Z')).toBe('2026-12-01');
        expect(quando('2026-12-01T08:05:00Z', adesso)).toBe('oggi alle 09:05');
        expect(quando('2026-11-30T17:03:00Z', adesso)).toBe('ieri alle 18:03');
        expect(quando('2026-11-27T09:12:00Z', adesso)).toBe('ven 27/11 alle 10:12');
        expect(quando(null, adesso)).toBe('—');
    });
});

test('i numeri del registro in una riga, con da quando si contano; niente se l\'assistente non ha scritto', () => {
    const r: Registro = { dal: '2026-11-30T17:03:00Z', dalla_nota_precedente: true, scritture: 12, rifiutate: 3, funzioni: [], rifiuti: [] };
    expect(riassuntoRegistro(r, adesso)).toBe('12 scritture riuscite · 3 rifiutate, dalla nota precedente (ieri alle 18:03)');
    expect(riassuntoRegistro({ ...r, scritture: 1, rifiutate: 0, dalla_nota_precedente: false }, adesso)).toBe('1 scrittura riuscita, nelle 24 ore prima');
    expect(riassuntoRegistro({ ...r, scritture: 0, rifiutate: 0 }, adesso)).toBe('');
    expect(riassuntoRegistro(null)).toBe('');
});

test('il condominio in parole', () => {
    expect(nomeCondominio({ id: 4, nome: 'Residenza Le Ginestre', eliminato: false })).toBe('Residenza Le Ginestre');
    expect(nomeCondominio(null)).toBe('Tutto lo studio');
    expect(nomeCondominio({ id: null, nome: 'Residenza Le Ginestre', eliminato: true })).toBe('Residenza Le Ginestre (eliminato)');
});

test('i filtri nell\'indirizzo: senza quelli vuoti, e un cambio di filtro riparte dalla prima pagina', () => {
    expect(parametri({ chi: 'chiave-2', page: 3 }, { condominio: '4' })).toEqual({ chi: 'chiave-2', condominio: '4' });
    expect(parametri({ chi: 'chiave-2' }, { chi: null })).toEqual({});
    expect(parametri({ condominio: 'studio' }, { page: 2 })).toEqual({ condominio: 'studio', page: '2' });
});

test('il modulo: vuoto o con i testi della nota; verso il server lo studio è null e i testi vuoti pure; vuoto non si salva', () => {
    const nota = { condominio: { id: 4, nome: 'Residenza Le Ginestre', eliminato: false }, fatto: 'Registrati 4 incassi.', da_fare: null, da_sapere: null } as Nota;
    expect(moduloDa(null)).toEqual({ condominio_id: '', fatto: '', da_fare: '', da_sapere: '' });
    expect(moduloDa(nota)).toEqual({ condominio_id: '4', fatto: 'Registrati 4 incassi.', da_fare: '', da_sapere: '' });
    expect(datiModulo({ condominio_id: '', fatto: ' ', da_fare: ' Domani da Residenza Le Ginestre ', da_sapere: '' })).toEqual({ condominio_id: null, fatto: null, da_fare: 'Domani da Residenza Le Ginestre', da_sapere: null });
    expect(moduloPieno(moduloDa(null))).toBe(false);
    expect(moduloPieno(moduloDa(nota))).toBe(true);
});
