import { describe, expect, it } from 'vitest';
import { euro, giorno, indirizzoExcel, mappaDaScelta, moduloCaricamento, numeriDiRiga, sceltaDaResoconto, sceltaVuota, type Resoconto } from './storico';

/** Le regole dell'archivio dello storico che non dipendono dalla pagina (Web Pro Italia, 23/11/2026). */
describe('storico', () => {
    it('scrive gli importi in centesimi come li legge una persona, con il segno del file', () => {
        expect(euro(125050)).toBe('1.250,50');
        expect(euro(-38915)).toBe('−389,15');
        expect(euro(0)).toBe('0,00');
        expect(euro(null)).toBe('—');
        expect(giorno('2024-03-15')).toBe('15/03/2024');
        expect(giorno(null)).toBe('—');
    });

    it('legge le righe da saltare scritte a mano, anche a intervalli', () => {
        expect(numeriDiRiga('12, 15-18; 40 abc')).toEqual([12, 15, 16, 17, 18, 40]);
        expect(numeriDiRiga('')).toEqual([]);
        expect(numeriDiRiga('9-7')).toEqual([7, 8, 9]);
    });

    it('finché la persona non tocca la mappa non la manda: la propone Kondo', () => {
        const scelta = { ...sceltaVuota(), colonne: { importo: 'G', numero: 'A', conto: '' } };

        expect(mappaDaScelta(scelta, false)).toBeNull();
        expect(mappaDaScelta({ ...scelta, foglio: 'Movimenti', riga_intestazione: '6', salta_righe: '60', salta_se_contiene: 'Totale, riporto', salta_senza_importo: true }, true)).toEqual({
            foglio: 'Movimenti',
            riga_intestazione: 6,
            colonne: { importo: 'G', numero: 'A' },
            salta: { righe: [60], se_contiene: ['Totale', 'riporto'], senza_importo: true },
        });
    });

    it('nel modulo mette il file e solo quello che è stato scritto; mappa e totali dichiarati come testo JSON', () => {
        const file = new File(['x'], 'Movimenti.xls');
        const vuoto = moduloCaricamento(file, sceltaVuota(), false);
        expect([...vuoto.keys()]).toEqual(['file']);

        const pieno = moduloCaricamento(file, { ...sceltaVuota(), tipo: 'versamento_rata', esercizio: '2024', colonne: { importo: 'G' }, dichiarate_righe: '9', dichiarato_totale: ' 1.250,50 ', sostituisci_lotto: 7 }, true);
        expect(pieno.get('tipo')).toBe('versamento_rata');
        expect(pieno.get('esercizio')).toBe('2024');
        expect(JSON.parse(pieno.get('mappa') as string)).toEqual({ colonne: { importo: 'G' }, salta: {} });
        expect(JSON.parse(pieno.get('dichiarati') as string)).toEqual({ righe: 9, totale: '1.250,50' });
        expect(pieno.get('sostituisci_lotto')).toBe('7');
        expect(pieno.has('sorgente')).toBe(false);

        // Un campo numerico della pagina dà un numero e non un testo: il modulo lo prende lo stesso (trovato provando la finestra dal vero).
        const numerico = moduloCaricamento(file, { ...sceltaVuota(), dichiarate_righe: 104, riga_intestazione: 6 }, true);
        expect(JSON.parse(numerico.get('dichiarati') as string)).toEqual({ righe: 104 });
        expect(JSON.parse(numerico.get('mappa') as string).riga_intestazione).toBe(6);
    });

    it('dopo l\'anteprima le scelte prendono quello che Kondo ha trovato, senza cancellare quello che la persona ha scritto', () => {
        const resoconto = {
            tipo: 'versamento_rata', sorgente: 'Danea Domustudio',
            esercizio: { etichetta: 'Ordinario 2024', dal: '2024-01-01', al: '2024-12-31', esercizio_id: null },
            mappa: { colonne: { numero: 'Protoc.', data_competenza: 'Data', data_pagamento: 'Data', importo: 'Importo' } },
            file: { foglio: 'Movimenti', riga_intestazione: 6, colonne: [
                { lettera: 'A', nome: 'Protoc.', campo: 'numero', esempio: 'R1' },
                { lettera: 'B', nome: 'Data', campo: 'data_competenza', esempio: '15/01/2024' },
                { lettera: 'C', nome: 'Importo', campo: 'importo', esempio: '300' },
                { lettera: 'D', nome: 'Riconciliato', campo: null, esempio: 'Sì' },
            ] },
        } as unknown as Resoconto;

        const scelta = sceltaDaResoconto({ ...sceltaVuota(), esercizio: '2024' }, resoconto);

        expect(scelta.tipo).toBe('versamento_rata');
        expect(scelta.esercizio).toBe('2024');
        expect(scelta.esercizio_dal).toBe('2024-01-01');
        expect(scelta.sorgente).toBe('Danea Domustudio');
        expect(scelta.foglio).toBe('Movimenti');
        expect(scelta.riga_intestazione).toBe('6');
        expect(scelta.colonne).toEqual({ numero: 'A', data_competenza: 'B', data_pagamento: 'B', importo: 'C' });
    });

    it('l\'Excel si chiede con gli stessi filtri dell\'elenco', () => {
        expect(indirizzoExcel('/admin/gestionale/1/storico/scarica', {})).toBe('/admin/gestionale/1/storico/scarica');
        expect(indirizzoExcel('/admin/gestionale/1/storico/scarica', { tipo: 'versamento_rata', persona: 'ROSSI MARIO', lotto: 3 }))
            .toBe('/admin/gestionale/1/storico/scarica?tipo=versamento_rata&persona=ROSSI+MARIO&lotto=3');
    });
});
