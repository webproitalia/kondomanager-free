<script setup lang="ts">
/**
 * Lo storico del condominio (Web Pro Italia, 23/11/2026): i movimenti e i versamenti del gestionale di prima, tenuti per
 * consultarli. In alto i lotti caricati (uno per tipo ed esercizio), sotto le righe con i filtri e i totali di quello
 * che si vede. Niente di ciò che sta qui entra nei conti, nei saldi o nelle rate di Kondo.
 */
import { computed, ref } from 'vue';
import axios from 'axios';
import { Head, router } from '@inertiajs/vue3';
import { Archive, FileSpreadsheet, Scale, Trash2, Upload } from 'lucide-vue-next';
import GestionaleLayout from '@/layouts/GestionaleLayout.vue';
import MovimentiLayout from '@/layouts/gestionale/MovimentiLayout.vue';
import PageHeaderGuide from '@/components/PageHeaderGuide.vue';
import Alert from '@/components/Alert.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { Button } from '@/components/ui/button';
import TabellaRighe from '@/components/gestionale/storico/TabellaRighe.vue';
import CaricaStorico from '@/components/gestionale/storico/CaricaStorico.vue';
import { usePermission } from '@/composables/permissions';
import { useConfermaEliminazione } from '@/composables/useConfermaEliminazione';
import { euro, giorno, indirizzoExcel, type Campo, type Filtri, type Lotto, type Riga, type Totali } from '@/lib/gestionale/storico';

const props = defineProps<{
    condominio: { id: number; nome: string };
    condomini: any;
    esercizio: any;
    lotti: Lotto[];
    righe: { data: Riga[]; meta: { current_page: number; per_page: number; last_page: number; total: number } };
    totali: Totali;
    filters: Filtri;
    collegato: { che_cosa: string; parametro: string; nome: string } | null;
    opzioni: { tipi: { valore: string; nome: string }[]; esercizi: string[]; persone: string[]; unita: string[]; fornitori: string[]; risorse: string[] };
    caricamento: { campi: Campo[] };
    esportazione_massima: number;
}>();

const { generatePath } = usePermission();
const indirizzo = computed(() => generatePath('gestionale/:condominio/storico', { condominio: props.condominio.id }));

const messaggio = ref<{ type: 'success' | 'error' | 'warning' | 'info'; message: string } | null>(null);
const finestraCaricamento = ref(false);

/** Dopo un caricamento o un'eliminazione la pagina rilegge i suoi dati, senza perdere il messaggio. */
const rileggi = (parametri: Record<string, string | number> = {}) => router.get(indirizzo.value, parametri, { preserveState: true, preserveScroll: true, replace: true });

const caricato = (esito: { messaggio: string; lotto: number | null }) => {
    messaggio.value = { type: esito.lotto ? 'success' : 'info', message: esito.messaggio };
    rileggi(esito.lotto ? { lotto: esito.lotto } : {});
};

// Eliminare un lotto: toglie le sue righe e basta.
const { daEliminare, confermaAperta, inCorso, chiedi, conferma, conclusa } = useConfermaEliminazione<Lotto>();
const elimina = () => conferma(async (lotto) => {
    try {
        const r = (await axios.delete(`${indirizzo.value}/lotti/${lotto.id}`, { headers: { Accept: 'application/json' } })).data;
        messaggio.value = { type: 'success', message: r.messaggio };
        rileggi();
    } catch (e: any) {
        messaggio.value = { type: 'error', message: e?.response?.data?.message ?? 'Il lotto non è stato eliminato. Riprova.' };
    } finally {
        conclusa();
    }
});

const lottoScelto = computed(() => {
    const lotto = props.lotti.find((l) => l.id === Number(props.filters.lotto));

    return lotto ? `${lotto.tipo_nome} ${lotto.esercizio}` : null;
});
const vediRighe = (lotto: Lotto) => router.get(indirizzo.value, { lotto: lotto.id }, { preserveState: true, preserveScroll: true, replace: true });

const troppeRighe = computed(() => props.totali.righe > props.esportazione_massima);
const excel = computed(() => indirizzoExcel(`${indirizzo.value}/scarica`, props.filters));
const periodo = (l: Lotto) => (l.esercizio_dal && l.esercizio_al ? `${giorno(l.esercizio_dal)} – ${giorno(l.esercizio_al)}` : '');

const pageGuides = [
    { title: 'Che cos\'è', description: 'L\'archivio dei movimenti e dei versamenti del gestionale di prima: resta qui, da consultare e da cercare, esercizio per esercizio.', icon: Archive, colorVariant: 'blue' as const },
    { title: 'Non entra nei conti', description: 'Le righe dello storico non sono registrazioni: non toccano saldi, rate, casse né rendiconti. Si possono togliere e ricaricare senza conseguenze.', icon: Scale, colorVariant: 'amber' as const },
    { title: 'Come si carica', description: 'Con «Carica storico»: un file Excel per ogni scheda e per ogni esercizio. Kondo mostra l\'anteprima con i totali, e salva solo dopo la conferma.', icon: Upload, colorVariant: 'emerald' as const },
];

const breadcrumbs = computed(() => [
    { title: 'Gestionale', href: generatePath('gestionale/:condominio', { condominio: props.condominio.id }) },
    { title: 'Movimenti' },
    { title: 'Storico' },
]);
</script>

<template>
    <Head title="Storico" />
    <GestionaleLayout>
        <div class="px-6 py-8 space-y-3">
            <PageHeaderGuide
                page-title="Storico"
                page-subtitle="I movimenti e i versamenti del gestionale di prima: si consultano qui, senza entrare nei conti."
                :guides="pageGuides"
                :breadcrumbs="(breadcrumbs as any)"
                :condominio="(props.condominio as any)"
                :condomini="(props.condomini as any)"
            >
                <template #actions>
                    <a
                        v-if="totali.righe > 0 && !troppeRighe" :href="excel" data-testid="esporta-excel"
                        class="inline-flex h-8 items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3 text-xs font-medium text-slate-700 shadow-xs transition-colors hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800"
                    >
                        <FileSpreadsheet class="h-3.5 w-3.5 text-emerald-600" /> Esporta in Excel
                    </a>
                    <span v-else-if="troppeRighe" class="text-xs text-slate-500" data-testid="excel-troppe-righe">Per l'Excel restringi i filtri (più di {{ esportazione_massima.toLocaleString('it-IT') }} righe)</span>
                    <Button class="h-8 gap-2 px-3 text-xs" data-testid="carica-storico-apri" @click="finestraCaricamento = true"><Upload class="h-3.5 w-3.5" /> Carica storico</Button>
                </template>
            </PageHeaderGuide>

            <div class="w-full">
                <MovimentiLayout>
                    <div class="space-y-6">
                        <div v-if="messaggio" data-testid="messaggio-storico"><Alert :message="messaggio.message" :type="messaggio.type" /></div>

                        <!-- I lotti caricati -->
                        <section v-if="lotti.length" class="space-y-2" data-testid="lotti-storico">
                            <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Lotti caricati</h2>
                            <!-- Da telefono: un riquadro per lotto, con i suoi due comandi in vista -->
                            <ul class="divide-y rounded-md border bg-white md:hidden dark:bg-slate-900" data-testid="lotti-telefono">
                                <li v-for="l in lotti" :key="l.id" class="space-y-1 px-3 py-2.5 text-xs" :class="{ 'bg-primary/5': Number(filters.lotto) === l.id }">
                                    <p class="flex items-baseline justify-between gap-3">
                                        <span class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ l.tipo_nome }} · {{ l.esercizio }}</span>
                                        <span class="shrink-0 whitespace-nowrap text-sm font-semibold tabular-nums">{{ euro(l.totale) }}</span>
                                    </p>
                                    <p class="text-slate-600 dark:text-slate-300">{{ l.righe.toLocaleString('it-IT') }} {{ l.righe === 1 ? 'riga' : 'righe' }}<template v-if="periodo(l)"> · {{ periodo(l) }}</template></p>
                                    <p class="truncate text-slate-500">{{ [l.sorgente, giorno(l.caricato_il), l.caricato_da, l.agente ? `con l'agente «${l.agente}»` : null].filter(Boolean).join(' · ') }}</p>
                                    <p class="flex gap-2 pt-1">
                                        <Button variant="outline" size="sm" class="h-7 px-2 text-xs" @click="vediRighe(l)">Vedi le righe</Button>
                                        <Button variant="ghost" size="sm" class="h-7 px-2 text-xs text-rose-700 hover:bg-rose-50 hover:text-rose-800" @click="chiedi(l)"><Trash2 class="mr-1 h-3.5 w-3.5" /> Elimina</Button>
                                    </p>
                                </li>
                            </ul>
                            <div class="hidden overflow-x-auto rounded-md border bg-white md:block dark:bg-slate-900">
                                <table class="w-full min-w-[820px] text-xs">
                                    <thead>
                                        <tr class="border-b bg-gray-50/50 text-left">
                                            <th class="px-3 py-2 font-bold">Tipo</th>
                                            <th class="px-3 py-2 font-bold">Esercizio</th>
                                            <th class="px-3 py-2 text-right font-bold">Righe</th>
                                            <th class="px-3 py-2 text-right font-bold">Totale</th>
                                            <th class="px-3 py-2 font-bold">Da dove viene</th>
                                            <th class="px-3 py-2 font-bold">Caricato</th>
                                            <th class="px-3 py-2"><span class="sr-only">Comandi</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="l in lotti" :key="l.id" class="border-b last:border-b-0" :class="{ 'bg-primary/5': Number(filters.lotto) === l.id }" data-testid="lotto">
                                            <td class="px-3 py-2 font-medium text-slate-900 dark:text-slate-100">{{ l.tipo_nome }}</td>
                                            <td class="px-3 py-2">{{ l.esercizio }}<span v-if="periodo(l)" class="block text-[11px] text-slate-500">{{ periodo(l) }}</span></td>
                                            <td class="px-3 py-2 text-right tabular-nums">{{ l.righe.toLocaleString('it-IT') }}</td>
                                            <td class="whitespace-nowrap px-3 py-2 text-right font-semibold tabular-nums">{{ euro(l.totale) }}</td>
                                            <td class="max-w-[15rem] px-3 py-2">
                                                <span class="block truncate" :title="l.sorgente ?? ''">{{ l.sorgente ?? '—' }}</span>
                                                <span v-if="l.nome_file" class="block truncate text-[11px] text-slate-500" :title="l.nome_file">{{ l.nome_file }}</span>
                                            </td>
                                            <td class="px-3 py-2">
                                                {{ giorno(l.caricato_il) }}
                                                <span class="block text-[11px] text-slate-500">{{ l.caricato_da ?? '—' }}<template v-if="l.agente"> · con l'agente «{{ l.agente }}»</template></span>
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2 text-right">
                                                <Button variant="outline" size="sm" class="h-7 px-2 text-xs" data-testid="vedi-righe" @click="vediRighe(l)">Vedi le righe</Button>
                                                <Button variant="ghost" size="sm" class="ml-1 h-7 px-2 text-xs text-rose-700 hover:bg-rose-50 hover:text-rose-800" :aria-label="`Elimina il lotto ${l.tipo_nome} ${l.esercizio}`" data-testid="elimina-lotto" @click="chiedi(l)">
                                                    <Trash2 class="h-3.5 w-3.5" />
                                                </Button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </section>

                        <!-- Le righe -->
                        <section class="space-y-2">
                            <h2 v-if="lotti.length" class="text-sm font-semibold text-slate-900 dark:text-white">Righe</h2>
                            <TabellaRighe
                                :indirizzo="indirizzo" :righe="righe.data" :meta="righe.meta" :totali="totali" :filtri="filters" :opzioni="opzioni"
                                :collegato="collegato" :lotto-scelto="lottoScelto" :ha-storico="lotti.length > 0"
                            />
                        </section>
                    </div>
                </MovimentiLayout>
            </div>
        </div>

        <CaricaStorico v-model:open="finestraCaricamento" :indirizzo="indirizzo" :campi="caricamento.campi" :tipi="opzioni.tipi" @caricato="caricato" />

        <ConfirmDialog
            v-model="confermaAperta"
            title="Eliminare questo lotto dallo storico?"
            :description="daEliminare ? `«${daEliminare.tipo_nome} ${daEliminare.esercizio}»: si tolgono le sue ${daEliminare.righe.toLocaleString('it-IT')} righe dallo storico e nient'altro. Conti, saldi e rate non cambiano. Se serve, il file si ricarica.` : ''"
            confirm-text="Elimina il lotto"
            variant="destructive"
            :loading="inCorso"
            @confirm="elimina"
        />
    </GestionaleLayout>
</template>
