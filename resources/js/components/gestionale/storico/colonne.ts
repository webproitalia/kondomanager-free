import { h } from 'vue';
import DataTableColumnHeader from '@/components/gestionale/movimenti/fatture/DataTableColumnHeader.vue';
import { euro, giorno, type Riga } from '@/lib/gestionale/storico';
import type { ColumnDef } from '@tanstack/vue-table';

/**
 * Le colonne dell'elenco dello storico (Web Pro Italia, 23/11/2026). Si ordinano sul server la data, il numero, la
 * descrizione e l'importo; le altre no. L'importo ha il segno del file: verde un'entrata, rosso un'uscita, neutro un giroconto.
 *
 * Data, numero, risorsa e importo hanno una larghezza fissa (`size`); descrizione, persona e conto sono «elastiche»
 * (`meta.elastica`): si dividono lo spazio che resta. Con tutte le larghezze fisse la tabella usciva dal foglio e
 * l'importo, che è l'ultima colonna, restava tagliato (visto provando la pagina a 1440).
 */
const testo = (valore: string | null, classe = '') => h('span', { class: `block truncate text-xs ${classe}`, title: valore ?? '' }, valore || '—');

export const colonne = (): ColumnDef<Riga>[] => [
    {
        id: 'data',
        accessorKey: 'data_competenza',
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Data' }),
        size: 104,
        cell: ({ row }) => {
            const r = row.original;

            // Senza data di competenza si mostra quella di pagamento, detta; senza nessuna delle due, un trattino.
            return h('div', { class: 'text-xs whitespace-nowrap' }, [
                h('span', { class: 'font-medium text-slate-800 dark:text-slate-100' }, r.data_competenza ? giorno(r.data_competenza) : (r.data_pagamento ? giorno(r.data_pagamento) : '—')),
                ! r.data_competenza && r.data_pagamento ? h('span', { class: 'block text-[11px] text-slate-500' }, 'pagamento') : null,
            ]);
        },
    },
    {
        id: 'numero',
        accessorKey: 'numero',
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Num.' }),
        size: 76,
        cell: ({ row }) => testo(row.original.numero, 'font-medium text-slate-700 dark:text-slate-200'),
    },
    {
        id: 'descrizione',
        meta: { elastica: true },
        accessorKey: 'descrizione',
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Descrizione' }),
        cell: ({ row }) => {
            const r = row.original;

            return h('div', { class: 'min-w-0' }, [
                testo(r.descrizione, 'text-slate-800 dark:text-slate-100'),
                h('span', { class: 'block truncate text-[11px] text-slate-500', title: `${r.tipo_nome} · ${r.esercizio ?? ''}` }, `${r.tipo_nome} · ${r.esercizio ?? ''}`),
            ]);
        },
    },
    {
        id: 'chi',
        meta: { elastica: true },
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Persona, unità o fornitore' }),
        enableSorting: false,
        cell: ({ row }) => {
            const r = row.original;
            const primo = r.anagrafica ?? r.controparte;
            const secondo = [r.unita, r.anagrafica && r.controparte ? r.controparte : null].filter(Boolean).join(' · ');

            return h('div', { class: 'min-w-0' }, [testo(primo, 'text-slate-700 dark:text-slate-200'), secondo ? h('span', { class: 'block truncate text-[11px] text-slate-500', title: secondo }, secondo) : null]);
        },
    },
    {
        id: 'conto',
        meta: { elastica: true },
        accessorKey: 'conto',
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Conto' }),
        enableSorting: false,
        cell: ({ row }) => testo(row.original.conto, 'text-slate-600 dark:text-slate-300'),
    },
    {
        id: 'risorsa',
        accessorKey: 'risorsa',
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Risorsa' }),
        size: 180,
        enableSorting: false,
        cell: ({ row }) => {
            const r = row.original;

            return testo(r.risorsa_destinazione ? `${r.risorsa ?? '—'} → ${r.risorsa_destinazione}` : r.risorsa, 'text-slate-600 dark:text-slate-300');
        },
    },
    {
        id: 'importo',
        accessorKey: 'importo',
        header: ({ column }) => h(DataTableColumnHeader, { column: column as any, title: 'Importo', class: 'justify-end' }),
        size: 116,
        cell: ({ row }) => {
            const r = row.original;
            const colore = r.verso === 'entrata' ? 'text-emerald-700 dark:text-emerald-400' : r.verso === 'uscita' ? 'text-rose-700 dark:text-rose-400' : 'text-slate-700 dark:text-slate-200';

            return h('span', { class: `block text-right text-xs font-semibold tabular-nums whitespace-nowrap ${colore}`, 'data-testid': 'importo-riga' }, euro(r.importo));
        },
    },
];
