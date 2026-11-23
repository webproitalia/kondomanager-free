<script setup lang="ts">
/**
 * La finestra «Carica storico» (Web Pro Italia, 23/11/2026): una persona sceglie un file del vecchio gestionale, Kondo
 * propone la mappa delle colonne (quella pronta di Danea, o una indovinata dalle intestazioni), mostra l'anteprima, e
 * solo dopo la conferma salva. Usa la stessa porta degli agenti AI: `storico/anteprima` (non salva mai) e
 * `storico/lotti` (salva tutto o niente).
 *
 * Ogni volta che la persona cambia qualcosa l'anteprima è da rifare, e la conferma resta spenta finché non è aggiornata:
 * si conferma sempre quello che si è appena visto.
 */
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import { AlertTriangle, CheckCircle2, ChevronDown, Loader2, RefreshCw, XCircle } from 'lucide-vue-next';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import CampoFile from '@/components/CampoFile.vue';
import { euro, giorno, moduloCaricamento, sceltaDaResoconto, sceltaVuota, type Campo, type Resoconto, type SceltaCaricamento } from '@/lib/gestionale/storico';

const props = defineProps<{
    open: boolean;
    /** L'indirizzo dello storico del condominio (`/admin/gestionale/1/storico`). */
    indirizzo: string;
    campi: Campo[];
    tipi: { valore: string; nome: string }[];
}>();
const emit = defineEmits<{ 'update:open': [aperta: boolean]; caricato: [esito: { messaggio: string; lotto: number | null }] }>();

const file = ref<File | null>(null);
const scelta = reactive<SceltaCaricamento>(sceltaVuota());
const resoconto = ref<Resoconto | null>(null);
const mappaToccata = ref(false);
const daAggiornare = ref(false);
const inCorso = ref<'anteprima' | 'conferma' | null>(null);
const errore = ref<string | null>(null);
const mostraMappa = ref(false);
const mostraSaltate = ref(false);

const azzera = () => {
    Object.assign(scelta, sceltaVuota());
    resoconto.value = null;
    mappaToccata.value = false;
    daAggiornare.value = false;
    errore.value = null;
    mostraMappa.value = false;
    mostraSaltate.value = false;
};

watch(() => props.open, (aperta) => {
    if (! aperta) {
        file.value = null;
        azzera();
    }
});

/** Il motivo di un rifiuto, dalla risposta del server: la frase, e sotto gli errori campo per campo. */
const fraseDi = (e: any): string => {
    const dati = e?.response?.data;
    const errori = Object.values(dati?.errors ?? {}).flat().filter((f) => typeof f === 'string') as string[];

    return [dati?.message, ...errori.filter((f) => f !== dati?.message)].filter(Boolean).slice(0, 8).join(' ') || 'Il caricamento non è riuscito. Riprova.';
};

const anteprima = async () => {
    if (! file.value || inCorso.value) {
        return;
    }
    inCorso.value = 'anteprima';
    errore.value = null;
    try {
        const r = (await axios.post(`${props.indirizzo}/anteprima`, moduloCaricamento(file.value, scelta, mappaToccata.value), { headers: { Accept: 'application/json' } })).data as Resoconto;
        resoconto.value = r;
        Object.assign(scelta, sceltaDaResoconto(scelta, r));
        daAggiornare.value = false;
        // La mappa si apre da sola quando c'è qualcosa da correggere, o quando Kondo non ha riconosciuto il file.
        if (Object.keys(r.motivi).some((m) => m.startsWith('mappa')) || (r.mappa_proposta && ! r.modello)) {
            mostraMappa.value = true;
        }
    } catch (e) {
        errore.value = fraseDi(e);
    } finally {
        inCorso.value = null;
    }
};

// Scelto un file, l'anteprima parte da sola con la mappa proposta da Kondo.
watch(file, (nuovo) => {
    azzera();
    if (nuovo) {
        anteprima();
    }
});

/** Una scelta cambiata: l'anteprima è da rifare. `mappa` dice che la persona ha messo mano alla mappa delle colonne. */
const toccato = (mappa = false) => {
    daAggiornare.value = true;
    if (mappa) {
        mappaToccata.value = true;
    }
};

/** Una colonna scelta a mano per un campo (vuoto = «non c'è»): la mappa è stata toccata. */
const scegliColonna = (campo: string, lettera: string) => {
    scelta.colonne = { ...scelta.colonne, [campo]: lettera };
    toccato(true);
};

const sostituisci = (lotto: number) => {
    scelta.sostituisci_lotto = lotto;
    anteprima();
};

const conferma = async () => {
    if (! file.value || inCorso.value || ! resoconto.value?.salvabile || daAggiornare.value) {
        return;
    }
    inCorso.value = 'conferma';
    errore.value = null;
    try {
        const r = (await axios.post(`${props.indirizzo}/lotti`, moduloCaricamento(file.value, scelta, mappaToccata.value), { headers: { Accept: 'application/json' } })).data;
        emit('caricato', { messaggio: r.messaggio, lotto: r.lotto?.id ?? null });
        emit('update:open', false);
    } catch (e: any) {
        errore.value = fraseDi(e);
        if (e?.response?.data?.resoconto) {
            resoconto.value = e.response.data.resoconto;
        }
    } finally {
        inCorso.value = null;
    }
};

/**
 * Che cosa impedisce di salvare, con le frasi del gestionale. Due si riscrivono per chi sta davanti alla finestra: quelle del tipo e
 * dell'esercizio parlano a un agente (dicono il nome del campo e i valori ammessi), e qui i due campi sono a un dito di distanza.
 */
const PER_LA_PERSONA: Record<string, string> = {
    tipo: 'Scegli il tipo di righe, qui sopra: Kondo non l\'ha riconosciuto dal file.',
    esercizio: 'Scrivi di quale esercizio sono le righe, qui sopra: il nome che aveva nel vecchio gestionale (per esempio «2024»).',
};
const motivi = computed(() => Object.entries(resoconto.value?.motivi ?? {}).filter(([chiave]) => chiave !== 'doppione').map(([chiave, frase]) => PER_LA_PERSONA[chiave] ?? frase));
const righeMostrate = computed(() => [...(resoconto.value?.prime ?? []), ...(resoconto.value?.ultime ?? [])]);
const puoConfermare = computed(() => !! resoconto.value?.salvabile && ! daAggiornare.value && ! inCorso.value);
const classeScelta = 'h-8 w-full rounded-md border bg-transparent px-2 text-xs';
const etichetta = 'mb-1 block text-xs font-medium text-slate-700 dark:text-slate-200';
</script>

<template>
    <Dialog :open="open" @update:open="(v) => emit('update:open', v)">
        <!-- `grid-cols-[minmax(0,1fr)]`: senza, la tabella dell'anteprima allarga la finestra oltre lo schermo del telefono. -->
        <DialogContent class="max-h-[92vh] grid-cols-[minmax(0,1fr)] overflow-y-auto p-4 sm:max-w-4xl sm:p-6" data-testid="carica-storico">
            <DialogHeader>
                <DialogTitle>Carica storico</DialogTitle>
                <DialogDescription>
                    Un file alla volta, di un tipo e di un esercizio: per esempio l'Excel di una scheda dei Movimenti del vecchio gestionale. Prima vedi l'anteprima, poi confermi.
                    Lo storico si consulta e basta: non entra nei conti.
                </DialogDescription>
            </DialogHeader>

            <div class="min-w-0 space-y-4">
                <div>
                    <span :class="etichetta">Il file (xls, xlsx o csv)</span>
                    <CampoFile v-model="file" accept=".xls,.xlsx,.csv" testid="file-storico" :disabled="inCorso !== null" />
                </div>

                <p v-if="inCorso === 'anteprima' && !resoconto" class="flex items-center gap-2 text-sm text-slate-500"><Loader2 class="h-4 w-4 animate-spin" /> Leggo il file…</p>

                <div v-if="errore" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200" role="alert" data-testid="errore-caricamento">
                    <XCircle class="mt-0.5 h-4 w-4 shrink-0" /> <span>{{ errore }}</span>
                </div>

                <template v-if="resoconto">
                    <!-- Che cosa Kondo ha capito del file -->
                    <p class="text-sm" data-testid="riconosciuto">
                        <template v-if="resoconto.modello"><CheckCircle2 class="mr-1 inline h-4 w-4 text-emerald-600" />Riconosciuto: <strong>{{ resoconto.modello.nome }}</strong>.</template>
                        <template v-else-if="resoconto.file">Non è un file che conosco: la mappa delle colonne è indovinata dalle intestazioni, controllala qui sotto.</template>
                    </p>

                    <!-- Tipo, esercizio, sorgente -->
                    <div class="grid grid-cols-2 gap-3 md:grid-cols-5">
                        <label class="col-span-2 md:col-span-1">
                            <span :class="etichetta">Tipo di righe</span>
                            <select v-model="scelta.tipo" :class="classeScelta" data-testid="scelta-tipo" @change="toccato()">
                                <option value="" disabled>Scegli…</option>
                                <option v-for="t in tipi" :key="t.valore" :value="t.valore">{{ t.nome }}</option>
                            </select>
                        </label>
                        <label class="col-span-2 md:col-span-1">
                            <span :class="etichetta">Esercizio (il nome di allora)</span>
                            <Input v-model="scelta.esercizio" class="h-8 text-xs" placeholder="es. 2024" data-testid="scelta-esercizio" @input="toccato()" />
                        </label>
                        <label>
                            <span :class="etichetta">Dal</span>
                            <Input v-model="scelta.esercizio_dal" type="date" class="h-8 text-xs" @change="toccato()" />
                        </label>
                        <label>
                            <span :class="etichetta">Al</span>
                            <Input v-model="scelta.esercizio_al" type="date" class="h-8 text-xs" @change="toccato()" />
                        </label>
                        <label class="col-span-2 md:col-span-1">
                            <span :class="etichetta">Da dove viene</span>
                            <Input v-model="scelta.sorgente" class="h-8 text-xs" placeholder="es. Danea Domustudio" @input="toccato()" />
                        </label>
                    </div>

                    <!-- La mappa delle colonne -->
                    <div v-if="resoconto.file" class="rounded-md border">
                        <button type="button" class="flex w-full items-center justify-between px-3 py-2 text-left text-sm font-medium" :aria-expanded="mostraMappa" data-testid="apri-mappa" @click="mostraMappa = !mostraMappa">
                            <span>Mappa delle colonne <span class="font-normal text-slate-500">· foglio «{{ resoconto.file.foglio }}», intestazioni alla riga {{ resoconto.file.riga_intestazione || '—' }}</span></span>
                            <ChevronDown class="h-4 w-4 transition-transform" :class="{ 'rotate-180': mostraMappa }" />
                        </button>
                        <div v-if="mostraMappa" class="space-y-3 border-t p-3">
                            <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                                <label v-if="resoconto.file.fogli.length > 1">
                                    <span :class="etichetta">Foglio</span>
                                    <select v-model="scelta.foglio" :class="classeScelta" @change="toccato(true)">
                                        <option v-for="f in resoconto.file.fogli" :key="f.nome" :value="f.nome">{{ f.nome }} ({{ f.righe }} righe)</option>
                                    </select>
                                </label>
                                <label>
                                    <span :class="etichetta">Riga delle intestazioni</span>
                                    <Input v-model="scelta.riga_intestazione" type="number" min="0" class="h-8 text-xs" title="Contata come in Excel. 0 se il file non ha intestazioni." data-testid="scelta-riga-intestazione" @input="toccato(true)" />
                                </label>
                            </div>
                            <!-- Quando l'intestazione non si trova, l'inizio del foglio così com'è: la persona dice qual è la riga giusta. -->
                            <div v-if="!resoconto.file.colonne.length && resoconto.file.prime_righe.length" class="overflow-x-auto rounded border" data-testid="prime-righe-del-foglio">
                                <table class="w-full text-xs">
                                    <tbody>
                                        <tr v-for="r in resoconto.file.prime_righe" :key="r.riga" class="border-b last:border-b-0">
                                            <td class="w-10 bg-slate-50 px-2 py-1 text-right font-medium text-slate-500 dark:bg-slate-800">{{ r.riga }}</td>
                                            <td v-for="(cella, i) in r.celle" :key="i" class="max-w-[10rem] truncate px-2 py-1">{{ cella }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
                                <label v-for="campo in campi" :key="campo.chiave">
                                    <span :class="etichetta">{{ campo.nome }}</span>
                                    <select :value="scelta.colonne[campo.chiave] ?? ''" :class="classeScelta" :data-testid="`colonna-${campo.chiave}`" @change="scegliColonna(campo.chiave, ($event.target as HTMLSelectElement).value)">
                                        <option value="">— non c'è —</option>
                                        <option v-for="c in resoconto.file.colonne" :key="c.lettera" :value="c.lettera">{{ c.lettera }} · {{ c.nome || 'senza nome' }}{{ c.esempio ? ` (${c.esempio})` : '' }}</option>
                                    </select>
                                </label>
                            </div>
                            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                                <label>
                                    <span :class="etichetta">Righe da saltare</span>
                                    <Input v-model="scelta.salta_righe" class="h-8 text-xs" placeholder="es. 60, 72-75" @input="toccato(true)" />
                                </label>
                                <label>
                                    <span :class="etichetta">Salta le righe che contengono</span>
                                    <Input v-model="scelta.salta_se_contiene" class="h-8 text-xs" placeholder="es. Totale, Riporto" @input="toccato(true)" />
                                </label>
                                <label class="flex items-end gap-2 pb-1.5 text-xs">
                                    <input v-model="scelta.salta_senza_importo" type="checkbox" @change="toccato(true)" /> Salta le righe senza importo
                                </label>
                            </div>
                            <p v-if="resoconto.colonne_non_mappate.length" class="text-xs text-slate-500">
                                Colonne non usate dalla mappa: {{ resoconto.colonne_non_mappate.join(', ') }}. Non si perdono: restano in ogni riga, fra le colonne «com'era nel file».
                            </p>
                        </div>
                    </div>

                    <!-- I totali che la persona legge nel vecchio gestionale -->
                    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                        <label>
                            <span :class="etichetta">Righe che ti aspetti</span>
                            <Input v-model="scelta.dichiarate_righe" type="number" min="0" class="h-8 text-xs" placeholder="facoltativo" data-testid="dichiarate-righe" @input="toccato()" />
                        </label>
                        <label>
                            <span :class="etichetta">Totale che ti aspetti (€)</span>
                            <Input v-model="scelta.dichiarato_totale" class="h-8 text-xs" placeholder="facoltativo, es. -1.250,50" data-testid="dichiarato-totale" @input="toccato()" />
                        </label>
                        <p class="col-span-2 self-end pb-1 text-xs text-slate-500">Se li scrivi (li leggi nel vecchio gestionale, in fondo all'elenco), Kondo carica solo se tornano alla riga e al centesimo.</p>
                    </div>

                    <!-- L'anteprima -->
                    <div class="rounded-md border" :class="{ 'opacity-50': daAggiornare }" data-testid="anteprima-storico">
                        <div class="flex flex-wrap items-center gap-x-6 gap-y-1 border-b px-3 py-2 text-sm">
                            <span><strong data-testid="righe-lette">{{ resoconto.conteggi.lette.toLocaleString('it-IT') }}</strong> {{ resoconto.conteggi.lette === 1 ? 'riga letta' : 'righe lette' }}</span>
                            <span>Totale <strong class="tabular-nums" data-testid="totale-letto">{{ euro(resoconto.totali.totale) }} €</strong></span>
                            <span class="text-slate-500">entrate {{ euro(resoconto.totali.entrate) }} · uscite {{ euro(resoconto.totali.uscite) }}</span>
                            <span v-if="resoconto.conteggi.senza_data_competenza" class="text-slate-500">senza data di competenza: {{ resoconto.conteggi.senza_data_competenza }}</span>
                            <span v-if="resoconto.conteggi.saltate" class="text-slate-500">saltate: {{ resoconto.conteggi.saltate }}</span>
                        </div>

                        <ul v-if="motivi.length || resoconto.doppione" class="space-y-1 border-b bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:bg-rose-950/40 dark:text-rose-200" data-testid="motivi">
                            <li v-for="(frase, i) in motivi" :key="i" class="flex items-start gap-2"><XCircle class="mt-0.5 h-4 w-4 shrink-0" /> {{ frase }}</li>
                            <li v-if="resoconto.doppione" class="flex flex-wrap items-start gap-2">
                                <XCircle class="mt-0.5 h-4 w-4 shrink-0" />
                                <span class="min-w-0 flex-1">C'è già il lotto «{{ resoconto.doppione.lotto.tipo_nome }} {{ resoconto.doppione.lotto.esercizio }}» ({{ resoconto.doppione.lotto.righe }} righe, caricato il {{ giorno(resoconto.doppione.lotto.caricato_il) }}): lo stesso tipo per lo stesso esercizio non si carica due volte.</span>
                                <Button size="sm" variant="outline" class="h-7 bg-white text-xs dark:bg-slate-900" data-testid="sostituisci-lotto" @click="sostituisci(resoconto.doppione.lotto.id)">Sostituiscilo con questo file</Button>
                            </li>
                        </ul>
                        <ul v-if="resoconto.illeggibili.length" class="max-h-32 space-y-0.5 overflow-y-auto border-b px-3 py-2 text-xs text-rose-800 dark:text-rose-200" data-testid="illeggibili">
                            <li v-for="(r, i) in resoconto.illeggibili" :key="i">Riga {{ r.riga }}: {{ r.motivo }}<template v-if="r.valore"> («{{ r.valore }}»)</template></li>
                        </ul>
                        <ul v-if="resoconto.avvisi.length" class="space-y-1 border-b bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200" data-testid="avvisi">
                            <li v-for="(frase, i) in resoconto.avvisi" :key="i" class="flex items-start gap-2"><AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> {{ frase }}</li>
                        </ul>

                        <div v-if="righeMostrate.length" class="overflow-x-auto">
                            <table class="w-full min-w-[640px] text-xs">
                                <thead>
                                    <tr class="border-b text-left text-slate-500">
                                        <th class="px-3 py-1.5 font-medium">Riga</th><th class="px-2 py-1.5 font-medium">Numero</th><th class="px-2 py-1.5 font-medium">Data</th>
                                        <th class="px-2 py-1.5 font-medium">Descrizione</th><th class="px-2 py-1.5 font-medium">Persona, unità o fornitore</th><th class="px-3 py-1.5 text-right font-medium">Importo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template v-for="(r, i) in righeMostrate" :key="r.riga_file">
                                        <tr v-if="i === resoconto.prime.length && resoconto.ultime.length" class="border-b text-center text-slate-400"><td colspan="6" class="py-0.5">⋯</td></tr>
                                        <tr class="border-b last:border-b-0" data-testid="riga-anteprima">
                                            <td class="px-3 py-1 text-slate-500">{{ r.riga_file }}</td>
                                            <td class="px-2 py-1">{{ r.numero ?? '—' }}</td>
                                            <td class="whitespace-nowrap px-2 py-1">{{ giorno(r.data_competenza ?? r.data_pagamento) }}</td>
                                            <td class="max-w-[16rem] truncate px-2 py-1" :title="r.descrizione ?? ''">{{ r.descrizione ?? '—' }}</td>
                                            <td class="max-w-[14rem] truncate px-2 py-1">{{ [r.anagrafica ?? r.controparte, r.unita].filter(Boolean).join(' · ') || '—' }}</td>
                                            <td class="whitespace-nowrap px-3 py-1 text-right tabular-nums" :class="r.verso === 'entrata' ? 'text-emerald-700' : r.verso === 'uscita' ? 'text-rose-700' : ''">{{ euro(r.importo) }}</td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <div v-if="resoconto.saltate.length" class="border-t px-3 py-2 text-xs">
                            <button type="button" class="font-medium text-slate-600 underline-offset-2 hover:underline dark:text-slate-300" data-testid="apri-saltate" @click="mostraSaltate = !mostraSaltate">
                                {{ mostraSaltate ? 'Nascondi' : 'Mostra' }} {{ resoconto.conteggi.saltate === 1 ? 'la riga saltata' : `le ${resoconto.conteggi.saltate} righe saltate` }}
                            </button>
                            <ul v-if="mostraSaltate" class="mt-1 max-h-32 space-y-0.5 overflow-y-auto text-slate-600 dark:text-slate-300">
                                <li v-for="s in resoconto.saltate" :key="s.riga">Riga {{ s.riga }} — {{ s.motivo }}: <span class="text-slate-400">{{ s.testo }}</span></li>
                            </ul>
                        </div>
                    </div>
                </template>
            </div>

            <DialogFooter class="gap-2">
                <Button variant="outline" :disabled="inCorso !== null" @click="emit('update:open', false)">Annulla</Button>
                <Button v-if="resoconto" variant="outline" :disabled="inCorso !== null || !file" :class="{ 'ring-2 ring-primary': daAggiornare }" data-testid="aggiorna-anteprima" @click="anteprima">
                    <Loader2 v-if="inCorso === 'anteprima'" class="mr-2 h-4 w-4 animate-spin" /><RefreshCw v-else class="mr-2 h-4 w-4" /> Aggiorna l'anteprima
                </Button>
                <Button :disabled="!puoConfermare" data-testid="conferma-caricamento" @click="conferma">
                    <Loader2 v-if="inCorso === 'conferma'" class="mr-2 h-4 w-4 animate-spin" />
                    {{ resoconto?.salvabile && !daAggiornare ? `Conferma e carica ${resoconto.conteggi.lette.toLocaleString('it-IT')} ${resoconto.conteggi.lette === 1 ? 'riga' : 'righe'}` : 'Conferma e carica' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
