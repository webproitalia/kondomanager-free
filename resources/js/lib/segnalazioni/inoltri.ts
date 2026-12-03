/**
 * «Invia al manutentore» (Web Pro Italia, 03/12/2026): quello che la scheda di una segnalazione dice e chiede, senza il
 * disegno. La finestra (`InviaAlManutentore.vue`) e la sezione «Inviata a» (`InviataA.vue`) leggono da qui.
 *
 * Un registro solo, nel gestionale: chi fa l'azione manda il messaggio al fornitore, l'altra parte (l'app dei condòmini)
 * riceve solo l'annotazione.
 */

/** Come il fornitore è stato avvisato. Solo `email` può far partire un messaggio dal gestionale. */
export type CanaleInoltro = 'email' | 'whatsapp' | 'telefono' | 'pec' | 'a_voce' | 'altro';

/** Un fornitore fra cui scegliere, come lo manda la pagina (`fornitori_per_inoltro`). */
export interface FornitorePerInoltro {
    id: number;
    nome: string;
    categoria: string | null;
    ha_email: boolean;
    ha_telefono: boolean;
}

/** Una riga del registro degli invii, come la manda la pagina (`inoltri`). */
export interface Inoltro {
    id: number;
    fornitore: { id: number; nome: string; categoria: string | null } | null;
    canale: CanaleInoltro | string;
    esito_invio: 'inviata' | 'non_inviata' | 'errore' | string;
    messaggio: string | null;
    quando: string | null;
    da: string | null;
    origine: string;
}

export const ORIGINE_GESTIONALE = 'gestionale';

/** Il gruppo dei fornitori che non hanno una categoria (un mestiere). */
export const SENZA_CATEGORIA = 'Senza categoria';

const NOMI_CANALE: Record<string, string> = {
    email: 'email',
    whatsapp: 'WhatsApp',
    telefono: 'telefono',
    pec: 'PEC',
    a_voce: 'a voce',
    altro: 'altro modo',
};

/** Il menu piccolo di «L'ho già avvisato io»: come. Con «Con una mia email» dal gestionale non parte niente. */
export const MODI_GIA_AVVISATO: Array<{ canale: CanaleInoltro; etichetta: string }> = [
    { canale: 'telefono', etichetta: 'Per telefono' },
    { canale: 'whatsapp', etichetta: 'Su WhatsApp' },
    { canale: 'a_voce', etichetta: 'A voce' },
    { canale: 'email', etichetta: 'Con una mia email' },
    { canale: 'pec', etichetta: 'Per PEC' },
    { canale: 'altro', etichetta: 'In un altro modo' },
];

export const nomeCanale = (canale: string): string => NOMI_CANALE[canale] ?? canale;

/** È arrivato dall'app dei condòmini (o da un altro sistema collegato), e non è nato nel gestionale? */
export const dallApp = (inoltro: Pick<Inoltro, 'origine'>): boolean => inoltro.origine !== ORIGINE_GESTIONALE;

/** «03/12/2026 10:30», nell'ora di chi guarda. Una data che non si legge resta com'è. */
export function quandoLeggibile(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    const due = (n: number) => String(n).padStart(2, '0');

    return `${due(d.getDate())}/${due(d.getMonth() + 1)}/${d.getFullYear()} ${due(d.getHours())}:${due(d.getMinutes())}`;
}

/** «Termoidraulica Bianchi (Idraulico)»: il fornitore con il suo mestiere. */
export function nomeFornitore(inoltro: Pick<Inoltro, 'fornitore'>): string {
    const f = inoltro.fornitore;
    if (!f) return 'Fornitore non più in elenco';

    return f.categoria ? `${f.nome} (${f.categoria})` : f.nome;
}

/**
 * Com'è andata la posta, quando c'è da dirlo. Un'email che il gestionale non è riuscito a mandare: «non riuscita». Una
 * riga «email» del gestionale da cui non è partito niente (la posta era spenta, oppure l'amministratore ha scritto dalla
 * sua casella): lo si dice, perché chi legge «email» non creda che l'abbia mandata il gestionale. Per un'email partita,
 * per gli altri modi e per le righe dell'app non c'è niente da aggiungere.
 */
export function notaEsito(inoltro: Pick<Inoltro, 'canale' | 'esito_invio' | 'origine'>): { testo: string; tono: 'giallo' | 'rosso' } | null {
    if (inoltro.esito_invio === 'errore') {
        return { testo: 'email non riuscita', tono: 'rosso' };
    }
    if (inoltro.canale === 'email' && inoltro.esito_invio === 'non_inviata' && !dallApp(inoltro)) {
        return { testo: 'non partita dal gestionale: solo annotazione', tono: 'giallo' };
    }

    return null;
}

/** I pezzi della riga, nell'ordine in cui si leggono: «email · 03/12/2026 10:30 · da Giulia». */
export function dettagliInoltro(inoltro: Inoltro): string[] {
    return [nomeCanale(inoltro.canale), quandoLeggibile(inoltro.quando), inoltro.da ? `da ${inoltro.da}` : ''].filter((p) => p !== '');
}

/** La riga intera: «Termoidraulica Bianchi (Idraulico) · email · 03/12/2026 10:30 · da Giulia». */
export const rigaInoltro = (inoltro: Inoltro): string => [nomeFornitore(inoltro), ...dettagliInoltro(inoltro)].join(' · ');

const semplice = (testo: string): string => testo.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();

/**
 * I fornitori per mestiere, nell'ordine in cui arrivano (già per categoria e nome; quelli senza categoria in fondo),
 * filtrati dalla ricerca: tutte le parole cercate devono stare nel nome o nel mestiere, senza badare a maiuscole e accenti.
 */
export function fornitoriPerMestiere(fornitori: FornitorePerInoltro[], ricerca = ''): Array<{ categoria: string; fornitori: FornitorePerInoltro[] }> {
    const parole = semplice(ricerca).split(/\s+/).filter((p) => p !== '');
    const gruppi: Array<{ categoria: string; fornitori: FornitorePerInoltro[] }> = [];

    for (const f of fornitori) {
        const dove = semplice(`${f.nome} ${f.categoria ?? ''}`);
        if (!parole.every((p) => dove.includes(p))) continue;

        const categoria = f.categoria ?? SENZA_CATEGORIA;
        const gruppo = gruppi.find((g) => g.categoria === categoria);
        if (gruppo) gruppo.fornitori.push(f);
        else gruppi.push({ categoria, fornitori: [f] });
    }

    return gruppi;
}

/**
 * Quello che la finestra manda al gestionale. Con «Email» il gestionale manda il messaggio; con «L'ho già avvisato io»
 * resta la sola annotazione, anche quando il modo è «Con una mia email».
 */
export function corpoInoltro(scelta: { fornitoreId: number; modo: 'email' | 'avvisato'; come: CanaleInoltro; testoEmail: string; nota: string }) {
    if (scelta.modo === 'email') {
        return { fornitore_id: scelta.fornitoreId, canale: 'email' as CanaleInoltro, messaggio: scelta.testoEmail.trim() || null, invia_email: true };
    }

    return { fornitore_id: scelta.fornitoreId, canale: scelta.come, messaggio: scelta.nota.trim() || null, invia_email: false };
}
