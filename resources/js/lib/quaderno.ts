/**
 * Il quaderno di lavoro (Web Pro Italia, 01/12/2026): i tipi dei dati della pagina e le piccole funzioni che li mettono in
 * parole. Le date arrivano dal server in ISO (UTC) e si mostrano nell'ora italiana, sempre: lo studio lavora in Italia, e
 * una voce scritta alle 10 deve dire «10» anche a chi apre la pagina da un computer con un altro fuso.
 */

export type StatoVoce = 'in_corso' | 'in_attesa' | 'finito';

export interface FunzioneRegistro {
    rotta: string | null;
    nome: string;
    metodo: string;
    riuscite: number;
    rifiutate: number;
    prove: number;
}

export interface RifiutoRegistro {
    rotta: string | null;
    nome: string;
    stato: number;
    motivo: string;
    campi: string | null;
    volte: number;
    ultima: string | null;
}

export interface Registro {
    scritture: number;
    rifiutate: number;
    prove: number;
    funzioni: FunzioneRegistro[];
    rifiuti: RifiutoRegistro[];
    rifiuti_diversi: number;
    condomini: { id: number; nome: string | null }[];
    prima: string | null;
    ultima: string | null;
    parziale?: boolean;
}

export interface Riferimento {
    tipo: string;
    id: string | null;
    nota: string | null;
}

export interface Voce {
    id: number;
    titolo: string;
    stato: StatoVoce;
    stato_nome: string;
    condominio: { id: number | null; nome: string | null; eliminato: boolean } | null;
    chi: {
        nome: string | null;
        autore: string | null;
        agente: boolean;
        chiave: { id: number; nome: string | null } | null;
        utente: { id: number; nome: string | null } | null;
    };
    inizio: string | null;
    fine: string | null;
    aggiornata: string | null;
    aggiornata_da: string | null;
    fatto: string | null;
    da_fare: string | null;
    da_sapere: string | null;
    riferimenti: Riferimento[];
    messa_in_attesa_da: { id: number; titolo: string | null } | null;
    registro: Registro | null;
}

export interface GruppoSenzaVoce extends Registro {
    chiave: { id: number; nome: string | null; utente: string | null };
    giorno: string;
}

export interface Filtri {
    condominio?: string;
    stato?: StatoVoce | 'aperte';
    chi?: string;
    search?: string;
    dal?: string;
    page?: number | string;
}

export const FUSO = 'Europe/Rome';

const ORA = new Intl.DateTimeFormat('it-IT', { timeZone: FUSO, hour: '2-digit', minute: '2-digit' });
const GIORNO = new Intl.DateTimeFormat('it-IT', { timeZone: FUSO, weekday: 'short', day: '2-digit', month: '2-digit' });
const GIORNO_SOLO = new Intl.DateTimeFormat('en-CA', { timeZone: FUSO, year: 'numeric', month: '2-digit', day: '2-digit' });

/** Il giorno (AAAA-MM-GG) di un istante, nell'ora italiana. */
export const giornoDi = (iso: string | Date): string => GIORNO_SOLO.format(typeof iso === 'string' ? new Date(iso) : iso);

/**
 * Quando, in parole brevi: «oggi alle 10:12», «ieri alle 18:03», «lun 30/11 alle 10:12». `adesso` serve ai test.
 */
export function quando(iso: string | null | undefined, adesso: Date = new Date()): string {
    if (! iso) {
        return '—';
    }
    const data = new Date(iso);
    const giorno = giornoDi(data);
    const oggi = giornoDi(adesso);
    const ieri = giornoDi(new Date(adesso.getTime() - 86400000));
    const ora = ORA.format(data);

    if (giorno === oggi) {
        return `oggi alle ${ora}`;
    }
    if (giorno === ieri) {
        return `ieri alle ${ora}`;
    }

    return `${GIORNO.format(data).replace(',', '')} alle ${ora}`;
}

/** Un giorno (AAAA-MM-GG) in parole: «oggi», «ieri», «lun 30/11». */
export function nomeGiorno(giorno: string, adesso: Date = new Date()): string {
    if (giorno === giornoDi(adesso)) {
        return 'oggi';
    }
    if (giorno === giornoDi(new Date(adesso.getTime() - 86400000))) {
        return 'ieri';
    }

    return GIORNO.format(new Date(`${giorno}T12:00:00Z`)).replace(',', '');
}

/** Solo l'ora, nell'ora italiana: «10:12». */
export const ora = (iso: string | null | undefined): string => (iso ? ORA.format(new Date(iso)) : '—');

/** «1 scrittura», «3 scritture». */
export const quanti = (n: number, uno: string, tanti: string): string => `${n.toLocaleString('it-IT')} ${n === 1 ? uno : tanti}`;

/** I numeri del registro in una riga: «12 scritture riuscite · 3 rifiutate · 5 prove». Vuota se non c'è niente. */
export function riassuntoRegistro(r: Pick<Registro, 'scritture' | 'rifiutate' | 'prove'> | null | undefined): string {
    if (! r) {
        return '';
    }

    return [
        r.scritture ? quanti(r.scritture, 'scrittura riuscita', 'scritture riuscite') : null,
        r.rifiutate ? quanti(r.rifiutate, 'rifiutata', 'rifiutate') : null,
        r.prove ? quanti(r.prove, 'prova', 'prove') : null,
    ].filter(Boolean).join(' · ');
}

/** I colori dell'etichetta di stato: in corso (si sta lavorando), in attesa (aspetta qualcuno), finito. */
export const CLASSI_STATO: Record<StatoVoce, string> = {
    in_corso: 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200',
    in_attesa: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200',
    finito: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
};

/** Il condominio di una voce, in parole. */
export function nomeCondominio(c: Voce['condominio']): string {
    if (! c) {
        return 'Tutto lo studio';
    }

    return c.eliminato ? `${c.nome ?? 'Condominio'} (eliminato)` : (c.nome ?? `Condominio n. ${c.id}`);
}

/** Un riferimento in parole: «fattura 12», «assemblea 9 — seconda convocazione». */
export const nomeRiferimento = (r: Riferimento): string => [r.tipo, r.id].filter(Boolean).join(' ') + (r.nota ? ` — ${r.nota}` : '');

/** Chi, in parole: «Claude (chiave di Studio Prova)» o «Segreteria». */
export function nomeChi(v: Voce): string {
    if (v.chi.agente) {
        const di = v.chi.utente?.nome ? ` (chiave di ${v.chi.utente.nome})` : '';

        return `${v.chi.chiave?.nome ?? v.chi.nome ?? 'Assistente'}${di}`;
    }

    return v.chi.utente?.nome ?? v.chi.autore ?? '—';
}

/** I filtri come parametri dell'indirizzo, senza quelli vuoti. Un cambio di filtro riparte dalla prima pagina. */
export function parametri(filtri: Filtri, cambio: Partial<Record<keyof Filtri, string | number | null>> = {}): Record<string, string> {
    const tutti: Record<string, unknown> = { ...filtri, ...cambio };
    if (! ('page' in cambio)) {
        delete tutti.page;
    }

    return Object.fromEntries(
        Object.entries(tutti).filter(([, v]) => v !== null && v !== undefined && v !== '').map(([k, v]) => [k, String(v)]),
    );
}

/** I campi del modulo «Scrivi una nota», nuovi o presi da una voce da correggere. */
export interface Nota {
    titolo: string;
    condominio_id: string;
    fatto: string;
    da_fare: string;
    da_sapere: string;
    stato: StatoVoce;
}

export function notaDa(v: Voce | null): Nota {
    return {
        titolo: v?.titolo ?? '',
        condominio_id: v?.condominio?.id ? String(v.condominio.id) : '',
        fatto: v?.fatto ?? '',
        da_fare: v?.da_fare ?? '',
        da_sapere: v?.da_sapere ?? '',
        // Una nota nuova di una persona di solito è per chi viene dopo: «da riprendere».
        stato: v?.stato ?? 'in_attesa',
    };
}

/** Quello che parte verso il server: il condominio vuoto è «tutto lo studio» (null). */
export function datiNota(n: Nota): Record<string, string | number | null> {
    return {
        titolo: n.titolo.trim(),
        condominio_id: n.condominio_id ? Number(n.condominio_id) : null,
        fatto: n.fatto.trim() || null,
        da_fare: n.da_fare.trim() || null,
        da_sapere: n.da_sapere.trim() || null,
        stato: n.stato,
    };
}
