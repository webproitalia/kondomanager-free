<script setup lang="ts">
/**
 * Le righe dello storico (Web Pro Italia, 23/11/2026): i filtri, la tabella, i totali di quello che si vede e la
 * paginazione. I filtri, la pagina e l'ordinamento stanno nell'indirizzo (`useTabellaServer`): i valori mostrati sono
 * quelli che il server ha applicato davvero, non uno stato tenuto qui. Un clic su una riga apre tutte le sue colonne
 * com'erano nel file del vecchio gestionale.
 */
import { computed, ref, watch } from 'vue';
import { watchDebounced } from '@vueuse/core';
import { FlexRender, getCoreRowModel, useVueTable, type Column } from '@tanstack/vue-table';
import { Search, X } from 'lucide-vue-next';
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import DataTablePagination from '@/components/DataTablePagination.vue';
import { useTabellaServer } from '@/composables/useTabellaServer';
import { colonne } from './colonne';
import { euro, giorno, type Filtri, type Riga, type Totali } from '@/lib/gestionale/storico';

const props = defineProps<{
    indirizzo: string;
    righe: Riga[];
    meta: { current_page: number; per_page: number; last_page: number; total: number };
    totali: Totali;
    filtri: Filtri;
    opzioni: { tipi: { valore: string; nome: string }[]; esercizi: string[]; persone: string[]; unita: string[]; fornitori: string[]; risorse: string[] };
    collegato: { che_cosa: string; parametro: string; nome: string } | null;
    lottoScelto: string | null;
    haStorico: boolean;
}>();

const { ordinamento, filtra, suPaginazione, suOrdinamento } = useTabellaServer(() => props.indirizzo);

const tabella = useVueTable({
    get data() { return props.righe ?? []; },
    columns: colonne(),
    get pageCount() { return props.meta.last_page; },
    state: {
        get pagination() { return { pageIndex: props.meta.current_page - 1, pageSize: props.meta.per_page }; },
        get sorting() { return ordinamento.value; },
    },
    manualPagination: true,
    // Senza questo la libreria ordinerebbe le sole righe della pagina.
    manualSorting: true,
    onPaginationChange: (aggiorna) => {
        const stato = tabella.getState().pagination;
        const p = typeof aggiorna === 'function' ? aggiorna(stato) : aggiorna;
        suPaginazione(p.pageIndex + 1, p.pageSize, stato.pageSize);
    },
    onSortingChange: suOrdinamento,
    getCoreRowModel: getCoreRowModel(),
});

// La ricerca libera si scrive qui e parte dopo una pausa; quando cambia da fuori (un filtro azzerato) torna quella del server.
const cerca = ref(props.filtri.search ?? '');
watch(() => props.filtri.search, (v) => { if ((v ?? '') !== cerca.value) cerca.value = v ?? ''; });
watchDebounced(cerca, (v) => { if ((props.filtri.search ?? '') !== v) filtra({ search: v || null }); }, { debounce: 350 });

/** Un filtro a scelta: `null` lo toglie. Ogni cambio riparte da pagina 1 e lascia gli altri filtri dove sono. */
const scegli = (chiave: keyof Filtri, valore: string) => filtra({ [chiave]: valore === '' ? null : valore });

const FILTRI: (keyof Filtri)[] = ['search', 'tipo', 'verso', 'esercizio', 'lotto', 'data_da', 'data_a', 'persona', 'unita', 'fornitore', 'risorsa', 'anagrafica_id', 'immobile_id', 'fornitore_id'];
const filtrato = computed(() => FILTRI.some((f) => props.filtri[f] !== undefined && props.filtri[f] !== null && props.filtri[f] !== ''));
/**
 * La somma degli importi si mostra solo quando le righe sono di un tipo solo (si è scelto un tipo, o un lotto): tutte
 * insieme, i giroconti (soldi che passano da una risorsa all'altra) si sommerebbero a spese e incassi in un numero che
 * non dice niente. Entrate e uscite valgono sempre: i giroconti non hanno verso e ne restano fuori.
 */
const unTipoSolo = computed(() => !! (props.filtri.tipo || props.filtri.lotto));
const azzera = () => {
    cerca.value = '';
    filtra(Object.fromEntries(FILTRI.map((f) => [f, null])));
};

const aperta = ref<Riga | null>(null);
const dettagli = computed(() => {
    const r = aperta.value;
    if (! r) {
        return [];
    }

    return ([
        ['Tipo', r.tipo_nome], ['Esercizio', r.esercizio], ['Numero', r.numero], ['Data di competenza', r.data_competenza ? giorno(r.data_competenza) : null],
        ['Data di pagamento', r.data_pagamento ? giorno(r.data_pagamento) : null], ['Descrizione', r.descrizione], ['Importo', `${euro(r.importo)} €`],
        ['Entrata o uscita', r.verso], ['Conto', r.conto], ['Fornitore', r.controparte], ['Unità', r.unita], ['Persona', r.anagrafica], ['Risorsa', r.risorsa],
        ['Risorsa di arrivo', r.risorsa_destinazione], ['Documento', r.documento], ['Riferimento di pagamento', r.riferimento_pagamento],
    ] as [string, string | null][]).filter(([, v]) => v !== null && v !== '');
});

/** La larghezza di una colonna: fissa, oppure nessuna per le colonne elastiche, che si dividono lo spazio che resta. */
const larghezza = (colonna: Column<Riga, unknown>) => ((colonna.columnDef.meta as { elastica?: boolean } | undefined)?.elastica ? {} : { width: colonna.getSize() + 'px' });

/** Un valore com'era nel file: i numeri si scrivono all'italiana (84,62), il resto resta com'è. */
const comEra = (valore: string | number | null) => (typeof valore === 'number' ? valore.toLocaleString('it-IT', { maximumFractionDigits: 6, useGrouping: false }) : valore);

const classeScelta = 'h-8 max-w-[11rem] rounded-md border bg-transparent px-2 text-xs';
</script>

<template>
    <div class="space-y-3" data-testid="righe-storico">
        <!-- I filtri: ci sono quando c'è qualcosa da filtrare -->
        <div v-if="haStorico" class="flex flex-wrap items-center gap-2" data-testid="filtri-storico">
            <div class="relative">
                <Search class="pointer-events-none absolute left-2.5 top-2 h-4 w-4 text-slate-400" />
                <Input v-model="cerca" placeholder="Cerca nel testo…" class="h-8 w-[200px] pl-8 text-xs" aria-label="Cerca nel testo" data-testid="filtro-cerca" />
            </div>
            <select :value="filtri.esercizio ?? ''" :class="classeScelta" aria-label="Esercizio" data-testid="filtro-esercizio" @change="scegli('esercizio', ($event.target as HTMLSelectElement).value)">
                <option value="">Tutti gli esercizi</option>
                <option v-for="e in opzioni.esercizi" :key="e" :value="e">{{ e }}</option>
            </select>
            <select :value="filtri.tipo ?? ''" :class="classeScelta" aria-label="Tipo" data-testid="filtro-tipo" @change="scegli('tipo', ($event.target as HTMLSelectElement).value)">
                <option value="">Tutti i tipi</option>
                <option v-for="t in opzioni.tipi" :key="t.valore" :value="t.valore">{{ t.nome }}</option>
            </select>
            <select :value="filtri.verso ?? ''" :class="classeScelta" aria-label="Entrate o uscite" data-testid="filtro-verso" @change="scegli('verso', ($event.target as HTMLSelectElement).value)">
                <option value="">Entrate e uscite</option>
                <option value="entrata">Solo entrate</option>
                <option value="uscita">Solo uscite</option>
            </select>
            <Input type="date" :model-value="filtri.data_da ?? ''" class="h-8 w-[136px] text-xs" title="Dal giorno" aria-label="Dal giorno" data-testid="filtro-dal" @update:model-value="(v) => scegli('data_da', String(v ?? ''))" />
            <Input type="date" :model-value="filtri.data_a ?? ''" class="h-8 w-[136px] text-xs" title="Al giorno" aria-label="Al giorno" data-testid="filtro-al" @update:model-value="(v) => scegli('data_a', String(v ?? ''))" />
            <select v-if="opzioni.persone.length" :value="filtri.persona ?? ''" :class="classeScelta" aria-label="Persona" data-testid="filtro-persona" @change="scegli('persona', ($event.target as HTMLSelectElement).value)">
                <option value="">Tutte le persone</option>
                <option v-for="p in opzioni.persone" :key="p" :value="p">{{ p }}</option>
            </select>
            <select v-if="opzioni.unita.length" :value="filtri.unita ?? ''" :class="classeScelta" aria-label="Unità" data-testid="filtro-unita" @change="scegli('unita', ($event.target as HTMLSelectElement).value)">
                <option value="">Tutte le unità</option>
                <option v-for="u in opzioni.unita" :key="u" :value="u">{{ u }}</option>
            </select>
            <select v-if="opzioni.fornitori.length" :value="filtri.fornitore ?? ''" :class="classeScelta" aria-label="Fornitore" data-testid="filtro-fornitore" @change="scegli('fornitore', ($event.target as HTMLSelectElement).value)">
                <option value="">Tutti i fornitori</option>
                <option v-for="f in opzioni.fornitori" :key="f" :value="f">{{ f }}</option>
            </select>
            <select v-if="opzioni.risorse.length" :value="filtri.risorsa ?? ''" :class="classeScelta" aria-label="Risorsa" data-testid="filtro-risorsa" @change="scegli('risorsa', ($event.target as HTMLSelectElement).value)">
                <option value="">Tutte le risorse</option>
                <option v-for="r in opzioni.risorse" :key="r" :value="r">{{ r }}</option>
            </select>
            <Button v-if="filtrato" variant="ghost" class="h-8 px-2 text-xs text-slate-500 hover:text-slate-700" data-testid="azzera-filtri" @click="azzera">
                <X class="mr-1 h-4 w-4" /> Azzera i filtri
            </Button>
        </div>

        <!-- Da dove si arriva: un lotto scelto dall'elenco, o la scheda di una persona, di un'unità, di un fornitore -->
        <div v-if="lottoScelto || collegato" class="flex flex-wrap items-center gap-2 text-xs">
            <span v-if="lottoScelto" class="inline-flex items-center gap-1 rounded-full border border-slate-300 bg-slate-50 px-2.5 py-1 dark:border-slate-700 dark:bg-slate-800" data-testid="pastiglia-lotto">
                Solo il lotto: <strong>{{ lottoScelto }}</strong>
                <button type="button" class="ml-1 text-slate-500 hover:text-slate-900 dark:hover:text-white" aria-label="Mostra tutti i lotti" @click="filtra({ lotto: null })"><X class="h-3.5 w-3.5" /></button>
            </span>
            <span v-if="collegato" class="inline-flex items-center gap-1 rounded-full border border-slate-300 bg-slate-50 px-2.5 py-1 dark:border-slate-700 dark:bg-slate-800" data-testid="pastiglia-collegato">
                Solo le righe collegate {{ collegato.che_cosa === 'unità' ? 'all\'unità' : collegato.che_cosa === 'persona' ? 'alla persona' : 'al fornitore' }}: <strong>{{ collegato.nome }}</strong>
                <button type="button" class="ml-1 text-slate-500 hover:text-slate-900 dark:hover:text-white" aria-label="Togli questo filtro" @click="filtra({ [collegato.parametro]: null })"><X class="h-3.5 w-3.5" /></button>
            </span>
        </div>

        <!-- Da telefono: un elenco, con l'importo sempre in vista (nella tabella sarebbe l'ultima colonna, fuori dallo schermo) -->
        <ul v-if="righe.length" class="divide-y rounded-md border bg-white md:hidden dark:bg-slate-900" data-testid="righe-telefono">
            <li v-for="r in righe" :key="r.id" class="flex cursor-pointer items-start gap-3 px-3 py-2.5" tabindex="0" data-testid="riga-telefono" @click="aperta = r" @keydown.enter="aperta = r">
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-slate-900 dark:text-slate-100">{{ r.descrizione || r.numero || '—' }}</p>
                    <p class="truncate text-xs text-slate-600 dark:text-slate-300">{{ [giorno(r.data_competenza ?? r.data_pagamento), r.numero, r.anagrafica ?? r.controparte, r.unita].filter(Boolean).join(' · ') }}</p>
                    <p class="truncate text-[11px] text-slate-500">{{ r.tipo_nome }} · {{ r.esercizio }}</p>
                </div>
                <span class="shrink-0 whitespace-nowrap text-sm font-semibold tabular-nums" :class="r.verso === 'entrata' ? 'text-emerald-700 dark:text-emerald-400' : r.verso === 'uscita' ? 'text-rose-700 dark:text-rose-400' : 'text-slate-700 dark:text-slate-200'">{{ euro(r.importo) }}</span>
            </li>
            <li class="space-y-0.5 bg-slate-50 px-3 py-2.5 text-xs dark:bg-slate-800" data-testid="totali-telefono">
                <p><strong>{{ totali.righe.toLocaleString('it-IT') }}</strong> {{ totali.righe === 1 ? 'riga' : 'righe' }}{{ filtrato ? ' con questi filtri' : ' in tutto' }}<template v-if="unTipoSolo"> · somma <strong class="tabular-nums">{{ euro(totali.totale) }}</strong></template></p>
                <p class="text-slate-600 dark:text-slate-300">Entrate <strong class="tabular-nums text-emerald-700 dark:text-emerald-400">{{ euro(totali.entrate) }}</strong> · Uscite <strong class="tabular-nums text-rose-700 dark:text-rose-400">{{ euro(totali.uscite) }}</strong></p>
            </li>
        </ul>

        <!-- La tabella (da tablet in su) -->
        <div class="overflow-x-auto rounded-md border bg-white dark:bg-slate-900" :class="{ 'hidden md:block': righe.length }">
            <Table v-if="righe.length" class="w-full min-w-[900px] table-fixed">
                <TableHeader>
                    <TableRow v-for="gruppo in tabella.getHeaderGroups()" :key="gruppo.id" class="bg-gray-50/50">
                        <TableHead v-for="testa in gruppo.headers" :key="testa.id" class="px-3" :style="larghezza(testa.column)">
                            <FlexRender v-if="!testa.isPlaceholder" :render="testa.column.columnDef.header" :props="testa.getContext()" />
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow
                        v-for="riga in tabella.getRowModel().rows" :key="riga.id"
                        class="cursor-pointer transition-colors hover:bg-gray-50/50" tabindex="0" data-testid="riga-storico"
                        @click="aperta = riga.original" @keydown.enter="aperta = riga.original"
                    >
                        <TableCell v-for="cella in riga.getVisibleCells()" :key="cella.id" class="px-3 py-2" :style="larghezza(cella.column)">
                            <FlexRender :render="cella.column.columnDef.cell" :props="cella.getContext()" />
                        </TableCell>
                    </TableRow>
                </TableBody>
                <TableFooter>
                    <TableRow data-testid="totali-storico">
                        <TableCell colspan="4" class="px-3 py-2 text-xs">
                            <strong>{{ totali.righe.toLocaleString('it-IT') }}</strong> {{ totali.righe === 1 ? 'riga' : 'righe' }}{{ filtrato ? ' con questi filtri' : ' in tutto' }}
                        </TableCell>
                        <TableCell colspan="2" class="px-3 py-2 text-right text-xs text-slate-600 dark:text-slate-300">
                            Entrate <strong class="tabular-nums text-emerald-700 dark:text-emerald-400">{{ euro(totali.entrate) }}</strong>
                            <span class="mx-1.5 text-slate-300">·</span>
                            Uscite <strong class="tabular-nums text-rose-700 dark:text-rose-400">{{ euro(totali.uscite) }}</strong>
                        </TableCell>
                        <TableCell class="px-3 py-2 text-right text-xs font-bold tabular-nums whitespace-nowrap" :title="unTipoSolo ? 'La somma degli importi, con il loro segno' : undefined" data-testid="somma-storico">{{ unTipoSolo ? euro(totali.totale) : '' }}</TableCell>
                    </TableRow>
                </TableFooter>
            </Table>
            <p v-else class="p-6 text-sm text-slate-500" data-testid="nessuna-riga">
                <template v-if="!haStorico">Lo storico di questo condominio è vuoto. Si riempie con «Carica storico»: un file alla volta, per esempio l'Excel di una scheda dei Movimenti del vecchio gestionale.</template>
                <template v-else>Nessuna riga con questi filtri.</template>
            </p>
        </div>

        <div v-if="righe.length && (meta.last_page > 1 || meta.total > 10)" class="flex items-center justify-end">
            <DataTablePagination :table="tabella" :meta="meta" />
        </div>

        <!-- Una riga per intero: i campi comuni e tutte le colonne com'erano nel file -->
        <Dialog :open="aperta !== null" @update:open="(v) => { if (!v) aperta = null; }">
            <DialogContent class="max-h-[85vh] grid-cols-[minmax(0,1fr)] overflow-y-auto sm:max-w-2xl" data-testid="dettaglio-riga">
                <DialogHeader>
                    <DialogTitle>{{ aperta?.descrizione || aperta?.numero || 'Riga dello storico' }}</DialogTitle>
                    <DialogDescription>
                        Una riga dello storico: si consulta e basta, non entra nei conti.<template v-if="aperta?.riga_file"> Nel file era la riga {{ aperta.riga_file }}.</template>
                    </DialogDescription>
                </DialogHeader>
                <dl class="grid grid-cols-[minmax(8rem,auto)_1fr] gap-x-4 gap-y-1.5 text-sm">
                    <template v-for="[nome, valore] in dettagli" :key="nome">
                        <dt class="text-slate-500">{{ nome }}</dt>
                        <dd class="break-words text-slate-900 dark:text-slate-100">{{ valore }}</dd>
                    </template>
                </dl>
                <div v-if="aperta?.originali && Object.keys(aperta.originali).length" class="border-t pt-3">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Com'era nel file</p>
                    <dl class="grid grid-cols-[minmax(8rem,auto)_1fr] gap-x-4 gap-y-1.5 text-sm" data-testid="originali-riga">
                        <template v-for="(valore, nome) in aperta.originali" :key="nome">
                            <dt class="text-slate-500">{{ nome }}</dt>
                            <dd class="break-words text-slate-900 dark:text-slate-100">{{ comEra(valore) }}</dd>
                        </template>
                    </dl>
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
