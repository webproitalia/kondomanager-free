<script setup lang="ts">
/**
 * Una voce del quaderno di lavoro (Web Pro Italia, 01/12/2026): chi, quando, su quale condominio, che cosa è stato fatto,
 * da dove ripartire e che cosa sapere. Sotto, i numeri veri del registro delle azioni dell'agente (riuscite, rifiutate,
 * prove), con il dettaglio per funzione e le frasi dei rifiuti a richiesta.
 *
 * Da telefono le tre parti stanno una sotto l'altra; da computer affiancate.
 */
import { computed, ref } from 'vue';
import { Bot, Building2, ChevronDown, CircleCheck, Pencil, UserRound } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { CLASSI_STATO, nomeChi, nomeCondominio, nomeRiferimento, quando, riassuntoRegistro, type Voce } from '@/lib/quaderno';

const props = defineProps<{ voce: Voce }>();
defineEmits<{ modifica: [voce: Voce]; chiudi: [voce: Voce] }>();

const dettagli = ref(false);
const registro = computed(() => props.voce.registro);
const numeri = computed(() => riassuntoRegistro(registro.value));

/** Quando, in una riga: aperta, poi finita o messa in attesa, oppure l'ultimo aggiornamento se è ancora in corso. */
const tempi = computed(() => {
    const v = props.voce;
    const parti = [`aperta ${quando(v.inizio)}`];
    // Una nota nata già «in attesa» o «finita» non ha un tempo di lavoro: basta quando è stata scritta.
    if (v.fine && v.stato !== 'in_corso' && v.fine !== v.inizio) {
        parti.push(`${v.stato === 'finito' ? 'finita' : 'ferma'} ${quando(v.fine)}`);
    }
    if (v.aggiornata && v.aggiornata !== v.inizio && (v.stato === 'in_corso' || ! v.fine || v.aggiornata > v.fine)) {
        parti.push(`aggiornata ${quando(v.aggiornata)}`);
    }

    return parti.join(' · ');
});

const parti = computed(() => ([
    { chiave: 'fatto', titolo: 'Fatto', testo: props.voce.fatto, classe: '' },
    { chiave: 'da_fare', titolo: 'Da dove ripartire', testo: props.voce.da_fare, classe: '' },
    { chiave: 'da_sapere', titolo: 'Da sapere', testo: props.voce.da_sapere, classe: 'bg-amber-50 border-amber-200 dark:bg-amber-950/30 dark:border-amber-900' },
]).filter((p) => p.testo));
</script>

<template>
    <article class="rounded-md border bg-white px-3 py-3 sm:px-4 dark:bg-slate-900" data-testid="voce-quaderno" :data-voce="voce.id">
        <header class="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span class="inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="CLASSI_STATO[voce.stato]" data-testid="stato-voce">{{ voce.stato_nome }}</span>
                    <h3 class="min-w-0 break-words text-sm font-semibold text-slate-900 dark:text-slate-100">{{ voce.titolo }}</h3>
                </div>
                <p class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-slate-500">
                    <span class="inline-flex items-center gap-1 font-medium text-slate-700 dark:text-slate-300" data-testid="chi-voce">
                        <Bot v-if="voce.chi.agente" class="h-3.5 w-3.5 text-violet-600" aria-label="Assistente AI" />
                        <UserRound v-else class="h-3.5 w-3.5 text-slate-500" aria-label="Persona" />
                        {{ nomeChi(voce) }}
                    </span>
                    <span class="inline-flex items-center gap-1" data-testid="condominio-voce"><Building2 class="h-3.5 w-3.5" />{{ nomeCondominio(voce.condominio) }}</span>
                    <span data-testid="tempi-voce">{{ tempi }}</span>
                    <span class="text-slate-400">n. {{ voce.id }}</span>
                </p>
            </div>
            <div class="flex shrink-0 gap-1">
                <Button variant="outline" size="sm" class="h-7 px-2 text-xs" data-testid="modifica-voce" @click="$emit('modifica', voce)"><Pencil class="mr-1 h-3.5 w-3.5" /> Modifica</Button>
                <Button v-if="voce.stato !== 'finito'" variant="outline" size="sm" class="h-7 px-2 text-xs" data-testid="chiudi-voce" @click="$emit('chiudi', voce)"><CircleCheck class="mr-1 h-3.5 w-3.5" /> Segna finita</Button>
            </div>
        </header>

        <p v-if="voce.stato === 'in_attesa' && voce.messa_in_attesa_da" class="mt-2 text-xs text-amber-800 dark:text-amber-300" data-testid="sospesa-voce">
            In attesa perché con la stessa chiave è stata aperta la voce n. {{ voce.messa_in_attesa_da.id }}<template v-if="voce.messa_in_attesa_da.titolo"> «{{ voce.messa_in_attesa_da.titolo }}»</template>.
        </p>

        <div v-if="parti.length" class="mt-2 grid gap-2 md:grid-cols-3">
            <section v-for="p in parti" :key="p.chiave" class="rounded border px-2.5 py-2" :class="p.classe" :data-testid="`parte-${p.chiave}`">
                <h4 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ p.titolo }}</h4>
                <p class="mt-0.5 whitespace-pre-line break-words text-xs text-slate-800 dark:text-slate-200">{{ p.testo }}</p>
            </section>
        </div>
        <p v-else class="mt-2 text-xs italic text-slate-400">Niente di scritto, per ora.</p>

        <p v-if="voce.riferimenti.length" class="mt-2 flex flex-wrap gap-1" data-testid="riferimenti-voce">
            <span v-for="(r, i) in voce.riferimenti" :key="i" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ nomeRiferimento(r) }}</span>
        </p>

        <!-- Il «fatto» che il gestionale scrive da solo: i numeri veri del registro delle azioni dell'agente -->
        <div v-if="registro && numeri" class="mt-2 border-t pt-2" data-testid="registro-voce">
            <button type="button" class="flex w-full items-center gap-1 text-left text-xs text-slate-600 hover:text-slate-900 dark:text-slate-400" :aria-expanded="dettagli" @click="dettagli = ! dettagli">
                <ChevronDown class="h-3.5 w-3.5 shrink-0 transition-transform" :class="{ '-rotate-90': ! dettagli }" />
                <span><span class="font-medium">Dal registro:</span> {{ numeri }}</span>
                <span v-if="registro.rifiutate && ! dettagli" class="ml-1 shrink-0 whitespace-nowrap rounded bg-rose-50 px-1 text-[11px] text-rose-700 dark:bg-rose-950/40 dark:text-rose-300">leggi il perché</span>
            </button>
            <div v-if="dettagli" class="mt-2 space-y-2 text-xs" data-testid="registro-dettagli">
                <ul class="space-y-0.5">
                    <li v-for="f in registro.funzioni" :key="(f.rotta ?? f.nome)" class="flex flex-wrap justify-between gap-x-3">
                        <span class="break-all text-slate-700 dark:text-slate-300" :title="f.rotta ?? ''">{{ f.nome }}</span>
                        <span class="tabular-nums text-slate-500">{{ riassuntoRegistro({ scritture: f.riuscite, rifiutate: f.rifiutate, prove: f.prove }) || 'solo letture' }}</span>
                    </li>
                </ul>
                <div v-if="registro.rifiuti.length" class="space-y-1">
                    <h5 class="text-[11px] font-semibold uppercase tracking-wide text-rose-700">Rifiuti del gestionale</h5>
                    <p v-for="(r, i) in registro.rifiuti" :key="i" class="rounded border border-rose-100 bg-rose-50/60 px-2 py-1 dark:border-rose-900 dark:bg-rose-950/30" data-testid="rifiuto-voce">
                        <span class="text-slate-500">{{ r.nome }} · {{ r.volte === 1 ? 'una volta' : `${r.volte} volte` }}<template v-if="r.campi"> · campi: {{ r.campi }}</template></span><br>
                        <span class="text-slate-800 dark:text-slate-200">{{ r.motivo }}</span>
                    </p>
                </div>
                <p v-if="registro.condomini.length" class="text-slate-500">Condomìni toccati: {{ registro.condomini.map((c) => c.nome ?? `n. ${c.id}`).join(', ') }}</p>
                <p v-if="registro.parziale" class="text-slate-500">I numeri sono parziali: il registro di questa voce è molto lungo.</p>
            </div>
        </div>
    </article>
</template>
