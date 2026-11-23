/**
 * L'archivio dello storico (Web Pro Italia, 23/11/2026): i tipi di ciò che la pagina riceve e manda, e le piccole regole
 * che non dipendono dalla pagina (come si scrive un importo, che cosa viaggia in una richiesta di caricamento).
 *
 * Gli importi arrivano in centesimi, con il segno che avevano nel file del vecchio gestionale.
 */

export type TipoRiga = 'movimento_gestione' | 'movimento_personale' | 'versamento_rata' | 'giroconto' | 'operazione_fondo';

export interface Lotto {
    id: number; tipo: TipoRiga; tipo_nome: string; esercizio: string; esercizio_dal: string | null; esercizio_al: string | null;
    sorgente: string | null; nome_file: string | null; righe: number; totale: number; entrate: number; uscite: number;
    saltate: number; caricato_il: string | null; caricato_da: string | null; agente: string | null;
}

export interface Riga {
    id: number; lotto_id: number; esercizio: string | null; tipo: TipoRiga; tipo_nome: string; riga_file: number | null;
    numero: string | null; data_competenza: string | null; data_pagamento: string | null; descrizione: string | null;
    importo: number; verso: 'entrata' | 'uscita' | null; conto: string | null; controparte: string | null; unita: string | null;
    anagrafica: string | null; risorsa: string | null; risorsa_destinazione: string | null; documento: string | null;
    riferimento_pagamento: string | null; originali: Record<string, string | number | null> | null;
}

export interface Totali { righe: number; totale: number; entrate: number; uscite: number }

/** I filtri dell'elenco: quelli che il server rimanda dopo averli applicati. */
export interface Filtri {
    search?: string; tipo?: TipoRiga; verso?: 'entrata' | 'uscita'; esercizio?: string; lotto?: number; data_da?: string; data_a?: string;
    persona?: string; unita?: string; fornitore?: string; risorsa?: string; anagrafica_id?: number; immobile_id?: number; fornitore_id?: number;
}

export interface Campo { chiave: string; nome: string }

/** La mappa delle colonne: quello che si manda e quello che Kondo rimanda completato. */
export interface Mappa {
    foglio?: string | null;
    riga_intestazione?: number | null;
    colonne?: Record<string, string>;
    salta?: { righe?: number[]; se_contiene?: string[]; senza_importo?: boolean };
}

export interface ColonnaFile { lettera: string; nome: string; campo: string | null; esempio: string | null }

export interface RigaLetta {
    riga_file: number; numero: string | null; data_competenza: string | null; data_pagamento: string | null; descrizione: string | null;
    importo: number; verso: 'entrata' | 'uscita' | null; conto: string | null; controparte: string | null; unita: string | null;
    anagrafica: string | null; risorsa: string | null; risorsa_destinazione: string | null;
}

/** La risposta dell'anteprima (e, dentro `resoconto`, della conferma). */
export interface Resoconto {
    salvabile: boolean;
    nessuna_riga: boolean;
    motivi: Record<string, string>;
    avvisi: string[];
    tipo: TipoRiga | null;
    tipo_nome: string | null;
    esercizio: { etichetta: string | null; dal: string | null; al: string | null; esercizio_id: number | null };
    sorgente: string | null;
    modello: { chiave: string; nome: string; verificato: boolean } | null;
    condominio_del_file: { nome: string; codice_fiscale: string | null; corrisponde: boolean } | null;
    file: { nome: string | null; fogli: { nome: string; righe: number }[]; foglio: string | null; riga_intestazione: number | null; colonne: ColonnaFile[]; prime_righe: { riga: number; celle: (string | null)[] }[] } | null;
    mappa: Mappa | null;
    mappa_proposta: boolean;
    conteggi: { lette: number; saltate: number; vuote: number; illeggibili: number; senza_data_competenza: number; fuori_esercizio: number };
    totali: Totali;
    dichiarati: { righe: number | null; righe_ok: boolean | null; totale: number | null; totale_ok: boolean | null } | null;
    saltate: { riga: number; motivo: string; testo: string }[];
    illeggibili: { riga: number; campo: string; valore: string; motivo: string }[];
    fuori_esercizio: { riga: number; data: string }[];
    colonne_non_mappate: string[];
    prime: RigaLetta[];
    ultime: RigaLetta[];
    collegamenti: { persone: number; unita: number; fornitori: number };
    doppione: { lotto: Lotto; frase: string } | null;
}

/** Quello che la persona ha scelto nella finestra del caricamento. */
export interface SceltaCaricamento {
    tipo: string;
    esercizio: string;
    esercizio_dal: string;
    esercizio_al: string;
    sorgente: string;
    foglio: string;
    /** Un campo numerico della pagina: Vue lo restituisce come numero. */
    riga_intestazione: string | number;
    /** campo => lettera della colonna del file (vuoto = non usato) */
    colonne: Record<string, string>;
    salta_righe: string;
    salta_se_contiene: string;
    salta_senza_importo: boolean;
    dichiarate_righe: string | number;
    dichiarato_totale: string;
    sostituisci_lotto: number | null;
}

export const sceltaVuota = (): SceltaCaricamento => ({
    tipo: '', esercizio: '', esercizio_dal: '', esercizio_al: '', sorgente: '', foglio: '', riga_intestazione: '', colonne: {},
    salta_righe: '', salta_se_contiene: '', salta_senza_importo: false, dichiarate_righe: '', dichiarato_totale: '', sostituisci_lotto: null,
});

/** Un importo in centesimi come lo legge una persona: «1.250,50». Il meno è quello tipografico, che non va a capo. */
export const euro = (centesimi: number | null | undefined): string => {
    if (centesimi === null || centesimi === undefined) {
        return '—';
    }
    // `useGrouping: true`: in italiano il punto delle migliaia altrimenti non compare sotto le cinque cifre («1250,50»).
    const testo = new Intl.NumberFormat('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: true }).format(Math.abs(centesimi) / 100);

    return (centesimi < 0 ? '−' : '') + testo;
};

/** «2024-03-15» → «15/03/2024». */
export const giorno = (data: string | null | undefined): string => {
    const pezzi = (data ?? '').slice(0, 10).split('-');

    return pezzi.length === 3 ? `${pezzi[2]}/${pezzi[1]}/${pezzi[0]}` : '—';
};

/** «12, 15-18, 40» → [12, 15, 16, 17, 18, 40]. Quello che non è un numero si ignora. */
export const numeriDiRiga = (testo: string): number[] => {
    const numeri = new Set<number>();
    for (const pezzo of testo.split(/[,;\s]+/)) {
        const intervallo = pezzo.match(/^(\d+)-(\d+)$/);
        if (intervallo) {
            const [da, a] = [Number(intervallo[1]), Number(intervallo[2])];
            for (let n = Math.min(da, a); n <= Math.max(da, a) && numeri.size < 5000; n++) {
                numeri.add(n);
            }
        } else if (/^\d+$/.test(pezzo)) {
            numeri.add(Number(pezzo));
        }
    }

    return [...numeri].filter((n) => n > 0).sort((a, b) => a - b);
};

/**
 * Dalle scelte della finestra alla mappa da mandare. Finché la persona non ha toccato niente (`toccata` falso) la mappa
 * non si manda: la propone Kondo dalle intestazioni del file.
 */
export const mappaDaScelta = (scelta: SceltaCaricamento, toccata: boolean): Mappa | null => {
    if (! toccata) {
        return null;
    }
    const colonne = Object.fromEntries(Object.entries(scelta.colonne).filter(([, lettera]) => lettera !== ''));
    const righe = numeriDiRiga(scelta.salta_righe);
    const contiene = scelta.salta_se_contiene.split(',').map((t) => t.trim()).filter((t) => t !== '');

    return {
        ...(scelta.foglio !== '' ? { foglio: scelta.foglio } : {}),
        ...(String(scelta.riga_intestazione ?? '').trim() !== '' ? { riga_intestazione: Number(scelta.riga_intestazione) } : {}),
        colonne,
        salta: { ...(righe.length ? { righe } : {}), ...(contiene.length ? { se_contiene: contiene } : {}), ...(scelta.salta_senza_importo ? { senza_importo: true } : {}) },
    };
};

/**
 * Il modulo da mandare all'anteprima e alla conferma: il file, e il resto solo se la persona l'ha scritto. La mappa e i
 * totali dichiarati viaggiano come testo JSON accanto al file.
 */
export const moduloCaricamento = (file: File, scelta: SceltaCaricamento, mappaToccata: boolean): FormData => {
    const modulo = new FormData();
    modulo.append('file', file);

    for (const campo of ['tipo', 'esercizio', 'esercizio_dal', 'esercizio_al', 'sorgente'] as const) {
        if (scelta[campo] !== '') {
            modulo.append(campo, scelta[campo]);
        }
    }

    const mappa = mappaDaScelta(scelta, mappaToccata);
    if (mappa) {
        modulo.append('mappa', JSON.stringify(mappa));
    }

    // Un campo numerico della pagina dà un numero, non un testo: si leggono tutti e due.
    const righeDette = String(scelta.dichiarate_righe ?? '').trim();
    const totaleDetto = String(scelta.dichiarato_totale ?? '').trim();
    const dichiarati = {
        ...(righeDette !== '' ? { righe: Number(righeDette) } : {}),
        ...(totaleDetto !== '' ? { totale: totaleDetto } : {}),
    };
    if (Object.keys(dichiarati).length) {
        modulo.append('dichiarati', JSON.stringify(dichiarati));
    }
    if (scelta.sostituisci_lotto) {
        modulo.append('sostituisci_lotto', String(scelta.sostituisci_lotto));
    }

    return modulo;
};

/**
 * Dopo un'anteprima le scelte prendono quello che Kondo ha trovato: il tipo, l'esercizio, il foglio, la riga delle
 * intestazioni e le colonne. Quello che la persona ha già scritto resta com'è.
 */
export const sceltaDaResoconto = (scelta: SceltaCaricamento, r: Resoconto): SceltaCaricamento => {
    const colonne: Record<string, string> = {};
    for (const colonna of r.file?.colonne ?? []) {
        if (colonna.campo && ! colonne[colonna.campo]) {
            colonne[colonna.campo] = colonna.lettera;
        }
    }
    // Un campo può leggere la stessa colonna di un altro (la data di pagamento dalla colonna «Data»): si rilegge dalla mappa.
    for (const [campo, riferimento] of Object.entries(r.mappa?.colonne ?? {})) {
        const colonna = (r.file?.colonne ?? []).find((c) => c.nome === riferimento || c.lettera === riferimento);
        if (colonna && ! colonne[campo]) {
            colonne[campo] = colonna.lettera;
        }
    }

    return {
        ...scelta,
        tipo: scelta.tipo || (r.tipo ?? ''),
        esercizio: scelta.esercizio || (r.esercizio.etichetta ?? ''),
        esercizio_dal: scelta.esercizio_dal || (r.esercizio.dal ?? ''),
        esercizio_al: scelta.esercizio_al || (r.esercizio.al ?? ''),
        sorgente: scelta.sorgente || (r.sorgente ?? ''),
        foglio: r.file?.foglio ?? scelta.foglio,
        riga_intestazione: r.file?.riga_intestazione !== null && r.file?.riga_intestazione !== undefined ? String(r.file.riga_intestazione) : scelta.riga_intestazione,
        colonne: Object.keys(colonne).length ? colonne : scelta.colonne,
    };
};

/** L'indirizzo dell'Excel con gli stessi filtri dell'elenco. */
export const indirizzoExcel = (base: string, filtri: Filtri): string => {
    const domanda = new URLSearchParams();
    for (const [chiave, valore] of Object.entries(filtri)) {
        if (valore !== null && valore !== undefined && valore !== '') {
            domanda.append(chiave, String(valore));
        }
    }
    const coda = domanda.toString();

    return coda ? `${base}?${coda}` : base;
};
