/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): i tipi dei dati della pagina e le piccole funzioni che li mettono in
 * parole. Le date arrivano dal server in ISO (UTC) e si mostrano sempre nell'ora italiana: lo studio lavora in Italia.
 */

export interface Registro {
    /** Da quando si contano le scritture: la nota precedente dello stesso assistente, o le 24 ore prima. */
    dal: string;
    dalla_nota_precedente: boolean;
    scritture: number;
    rifiutate: number;
    funzioni: { rotta: string | null; nome: string; riuscite: number; rifiutate: number }[];
    rifiuti: { rotta: string | null; nome: string; motivo: string; campi: string | null; volte: number }[];
    parziale?: boolean;
}

export interface Nota {
    id: number;
    quando: string | null;
    corretta: string | null;
    chi: { nome: string | null; assistente: boolean };
    condominio: { id: number | null; nome: string | null; eliminato: boolean } | null;
    fatto: string | null;
    da_fare: string | null;
    da_sapere: string | null;
    /** La nota l'ha scritta chi guarda: solo allora si corregge. */
    propria: boolean;
    registro: Registro | null;
}

export interface Filtri {
    condominio?: string;
    chi?: string;
    page?: number | string;
}

export const FUSO = 'Europe/Rome';

const ORA = new Intl.DateTimeFormat('it-IT', { timeZone: FUSO, hour: '2-digit', minute: '2-digit' });
const GIORNO = new Intl.DateTimeFormat('it-IT', { timeZone: FUSO, weekday: 'short', day: '2-digit', month: '2-digit' });
const GIORNO_SOLO = new Intl.DateTimeFormat('en-CA', { timeZone: FUSO, year: 'numeric', month: '2-digit', day: '2-digit' });

/** Il giorno (AAAA-MM-GG) di un istante, nell'ora italiana. */
export const giornoDi = (iso: string | Date): string => GIORNO_SOLO.format(typeof iso === 'string' ? new Date(iso) : iso);

/** Quando, in parole brevi: «oggi alle 10:12», «ieri alle 18:03», «lun 30/11 alle 10:12». `adesso` serve ai test. */
export function quando(iso: string | null | undefined, adesso: Date = new Date()): string {
    if (! iso) {
        return '—';
    }
    const data = new Date(iso);
    const giorno = giornoDi(data);
    const ora = ORA.format(data);

    if (giorno === giornoDi(adesso)) {
        return `oggi alle ${ora}`;
    }
    if (giorno === giornoDi(new Date(adesso.getTime() - 86400000))) {
        return `ieri alle ${ora}`;
    }

    return `${GIORNO.format(data).replace(',', '')} alle ${ora}`;
}

/** «1 scrittura», «3 scritture». */
export const quanti = (n: number, uno: string, tanti: string): string => `${n.toLocaleString('it-IT')} ${n === 1 ? uno : tanti}`;

/**
 * I numeri del registro in una riga: «12 scritture riuscite · 3 rifiutate, dalla nota precedente». Vuota se l'assistente
 * non ha scritto niente.
 */
export function riassuntoRegistro(r: Registro | null | undefined, adesso: Date = new Date()): string {
    if (! r || r.scritture + r.rifiutate === 0) {
        return '';
    }
    const numeri = [
        r.scritture ? quanti(r.scritture, 'scrittura riuscita', 'scritture riuscite') : null,
        r.rifiutate ? quanti(r.rifiutate, 'rifiutata', 'rifiutate') : null,
    ].filter(Boolean).join(' · ');

    return `${numeri}, ${r.dalla_nota_precedente ? `dalla nota precedente (${quando(r.dal, adesso)})` : 'nelle 24 ore prima'}`;
}

/** Il condominio di una nota, in parole. */
export function nomeCondominio(c: Nota['condominio']): string {
    if (! c) {
        return 'Tutto lo studio';
    }

    return c.eliminato ? `${c.nome ?? 'Condominio'} (eliminato)` : (c.nome ?? `Condominio n. ${c.id}`);
}

/** I filtri come parametri dell'indirizzo, senza quelli vuoti. Un cambio di filtro riparte dalla prima pagina. */
export function parametri(filtri: Filtri, cambio: Partial<Record<keyof Filtri, string | number | null>> = {}): Record<string, string> {
    const tutti: Record<string, unknown> = { ...filtri, ...cambio };
    if (! ('page' in cambio)) {
        delete tutti.page;
    }

    return Object.fromEntries(Object.entries(tutti).filter(([, v]) => v !== null && v !== undefined && v !== '').map(([k, v]) => [k, String(v)]));
}

/** I campi del modulo «Scrivi una nota», nuovi o presi da una nota da correggere. */
export interface Modulo {
    condominio_id: string;
    fatto: string;
    da_fare: string;
    da_sapere: string;
}

export const moduloDa = (n: Nota | null): Modulo => ({
    condominio_id: n?.condominio?.id ? String(n.condominio.id) : '',
    fatto: n?.fatto ?? '',
    da_fare: n?.da_fare ?? '',
    da_sapere: n?.da_sapere ?? '',
});

/** Quello che parte verso il server: il condominio vuoto è «tutto lo studio» (null), i testi vuoti sono null. */
export const datiModulo = (m: Modulo): Record<string, string | number | null> => ({
    condominio_id: m.condominio_id ? Number(m.condominio_id) : null,
    fatto: m.fatto.trim() || null,
    da_fare: m.da_fare.trim() || null,
    da_sapere: m.da_sapere.trim() || null,
});

/** La nota ha almeno un testo? Senza, il server la rifiuta: il tasto resta spento. */
export const moduloPieno = (m: Modulo): boolean => [m.fatto, m.da_fare, m.da_sapere].some((t) => t.trim() !== '');
