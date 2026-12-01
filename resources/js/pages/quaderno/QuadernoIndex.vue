<script setup lang="ts">
/**
 * Il quaderno di lavoro dello studio (Web Pro Italia, 01/12/2026): chi ha lavorato per ultimo nel gestionale, che cosa ha
 * fatto e da dove ripartire. Lo scrivono gli assistenti AI (Claude, Maeve…) con la loro chiave, e le persone dello studio
 * da qui, con «Scrivi una nota». Lo leggono tutti: chi riprende un lavoro parte da qui.
 *
 * In alto i filtri (stato, condominio, chi, testo: stanno nell'indirizzo), poi le voci dalla più recente, ognuna con i
 * numeri veri del registro delle azioni dell'agente; in fondo il lavoro degli assistenti fatto senza una voce, perché
 * anche quello si veda.
 */
import { computed, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { Bot, NotebookPen, PenLine, Search, X } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import PageHeaderGuide from '@/components/PageHeaderGuide.vue';
import Alert from '@/components/Alert.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import VoceQuaderno from '@/components/quaderno/VoceQuaderno.vue';
import ScriviNota from '@/components/quaderno/ScriviNota.vue';
import { nomeGiorno, ora, parametri, quanti, riassuntoRegistro, type Filtri, type GruppoSenzaVoce, type StatoVoce, type Voce } from '@/lib/quaderno';

const props = defineProps<{
    voci: { data: Voce[]; meta: { current_page: number; last_page: number; per_page: number; total: number } };
    conteggi: Record<StatoVoce, number>;
    senza_voce: { dal: string; gruppi: GruppoSenzaVoce[] };
    filtri: Filtri;
    opzioni: {
        stati: { valore: StatoVoce; nome: string }[];
        condomini: { id: number; nome: string }[];
        chi: { valore: string; nome: string; dettaglio: string | null; agente: boolean }[];
    };
}>();

const INDIRIZZO = '/admin/quaderno';
const page = usePage();
const utenteId = computed(() => ((page.props.auth as { user?: { id: number } } | undefined)?.user?.id ?? null));
const avviso = computed(() => (page.props.flash as { message?: { message: string; type: 'success' | 'error' | 'warning' | 'info' } } | undefined)?.message ?? null);

// ─── I filtri: nell'indirizzo, uno alla volta; ogni cambio riparte dalla prima pagina ────────────────────────────────────
const vai = (cambio: Partial<Record<keyof Filtri, string | number | null>>) =>
    router.get(INDIRIZZO, parametri(props.filtri, cambio), { preserveState: true, preserveScroll: true, replace: true });

const cerca = ref(props.filtri.search ?? '');
watchDebounced(cerca, (testo) => {
    if ((testo ?? '') !== (props.filtri.search ?? '')) {
        vai({ search: testo || null });
    }
}, { debounce: 400 });
watch(() => props.filtri.search, (t) => { cerca.value = t ?? ''; });

const filtrato = computed(() => ['condominio', 'stato', 'chi', 'search', 'dal'].some((f) => (props.filtri as Record<string, unknown>)[f]));
const azzera = () => {
    cerca.value = '';
    router.get(INDIRIZZO, {}, { preserveState: true, preserveScroll: true, replace: true });
};

const tutte = computed(() => props.conteggi.in_corso + props.conteggi.in_attesa + props.conteggi.finito);
const schede = computed(() => [
    { valore: null, nome: 'Tutte', numero: tutte.value },
    { valore: 'in_corso', nome: 'In corso', numero: props.conteggi.in_corso },
    { valore: 'in_attesa', nome: 'In attesa', numero: props.conteggi.in_attesa },
    { valore: 'finito', nome: 'Finite', numero: props.conteggi.finito },
] as const);

// ─── Scrivere e chiudere ─────────────────────────────────────────────────────────────────────────────────────────────────
const finestra = ref(false);
const inModifica = ref<Voce | null>(null);
const scrivi = (voce: Voce | null = null) => {
    inModifica.value = voce;
    finestra.value = true;
};
const chiudi = (voce: Voce) => router.post(`${INDIRIZZO}/${voce.id}/chiudi`, { stato: 'finito' }, { preserveScroll: true });

// ─── Il lavoro degli assistenti senza voce ───────────────────────────────────────────────────────────────────────────────
const giorni = computed(() => Math.max(1, Math.round((Date.now() - new Date(props.senza_voce.dal).getTime()) / 86400000)));
const funzioniDi = (g: GruppoSenzaVoce) => g.funzioni.filter((f) => f.riuscite + f.rifiutate + f.prove > 0).slice(0, 4).map((f) => f.nome).join(', ');

const pageGuides = [
    { title: 'Che cos\'è', description: 'Il passaggio di consegne fra chi lavora nel gestionale: assistenti AI e persone dello studio. Una voce è un lavoro: chi, quando, su quale condominio.', icon: NotebookPen, colorVariant: 'blue' as const },
    { title: 'Gli assistenti', description: 'Leggono il quaderno prima di cominciare, aprono una voce quando scrivono e la chiudono con che cosa resta. I numeri del registro li aggiunge il gestionale.', icon: Bot, colorVariant: 'emerald' as const },
    { title: 'Scrivi anche tu', description: 'Con «Scrivi una nota» lasci un\'indicazione a chi viene dopo, persona o assistente: «domani ricomincia dalla Residenza Le Ginestre».', icon: PenLine, colorVariant: 'amber' as const },
];
const breadcrumbs = [{ title: 'Quaderno di lavoro', href: INDIRIZZO }];
const classeScelta = 'h-8 max-w-[13rem] rounded-md border bg-transparent px-2 text-xs';
</script>

<template>
    <Head title="Quaderno di lavoro" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-3 px-4 py-6 sm:px-6 sm:py-8">
            <PageHeaderGuide
                page-title="Quaderno di lavoro"
                page-subtitle="Chi ha lavorato per ultimo nel gestionale, che cosa ha fatto e da dove ripartire."
                :guides="pageGuides"
                :breadcrumbs="breadcrumbs"
            >
                <template #actions>
                    <Button class="h-8 gap-2 px-3 text-xs" data-testid="scrivi-nota-apri" @click="scrivi()"><PenLine class="h-3.5 w-3.5" /> Scrivi una nota</Button>
                </template>
            </PageHeaderGuide>

            <div v-if="avviso" data-testid="messaggio-quaderno"><Alert :message="avviso.message" :type="avviso.type" /></div>

            <!-- Gli stati, come schede; sotto, gli altri filtri -->
            <nav class="flex flex-wrap gap-1 border-b" aria-label="Stato delle voci" data-testid="schede-stato">
                <button
                    v-for="s in schede" :key="s.nome" type="button"
                    class="-mb-px border-b-2 px-3 py-1.5 text-xs font-medium transition-colors"
                    :class="(filtri.stato ?? null) === s.valore ? 'border-primary text-slate-900 dark:text-white' : 'border-transparent text-slate-500 hover:text-slate-800'"
                    :data-testid="`scheda-${s.valore ?? 'tutte'}`"
                    @click="vai({ stato: s.valore })"
                >
                    {{ s.nome }} <span class="ml-0.5 tabular-nums text-slate-400">{{ s.numero }}</span>
                </button>
            </nav>

            <div class="flex flex-wrap items-center gap-2" data-testid="filtri-quaderno">
                <div class="relative">
                    <Search class="pointer-events-none absolute left-2.5 top-2 h-4 w-4 text-slate-400" />
                    <Input v-model="cerca" placeholder="Cerca nel testo…" class="h-8 w-[200px] pl-8 text-xs" aria-label="Cerca nel testo" data-testid="filtro-cerca" />
                </div>
                <select :value="filtri.condominio ?? ''" :class="classeScelta" aria-label="Condominio" data-testid="filtro-condominio" @change="vai({ condominio: ($event.target as HTMLSelectElement).value || null })">
                    <option value="">Tutti i condomìni</option>
                    <option value="studio">Solo tutto lo studio</option>
                    <option v-for="c in opzioni.condomini" :key="c.id" :value="String(c.id)">{{ c.nome }}</option>
                </select>
                <select :value="filtri.chi ?? ''" :class="classeScelta" aria-label="Chi" data-testid="filtro-chi" @change="vai({ chi: ($event.target as HTMLSelectElement).value || null })">
                    <option value="">Tutti</option>
                    <option value="agenti">Gli assistenti AI</option>
                    <option value="persone">Le persone dello studio</option>
                    <option v-for="c in opzioni.chi" :key="c.valore" :value="c.valore">{{ c.nome }}{{ c.dettaglio ? ` (${c.dettaglio})` : '' }}</option>
                </select>
                <Button v-if="filtrato" variant="ghost" class="h-8 px-2 text-xs text-slate-500 hover:text-slate-700" data-testid="azzera-filtri" @click="azzera">
                    <X class="mr-1 h-4 w-4" /> Azzera i filtri
                </Button>
            </div>

            <!-- Le voci, dalla più recente -->
            <section class="space-y-2" data-testid="voci-quaderno">
                <VoceQuaderno v-for="v in voci.data" :key="v.id" :voce="v" @modifica="scrivi" @chiudi="chiudi" />
                <div v-if="! voci.data.length" class="rounded-md border border-dashed bg-white px-4 py-8 text-center text-sm text-slate-500 dark:bg-slate-900" data-testid="quaderno-vuoto">
                    <template v-if="filtrato">Nessuna voce con questi filtri.</template>
                    <template v-else>Il quaderno è ancora vuoto. Gli assistenti lo riempiono lavorando; tu puoi cominciare con «Scrivi una nota».</template>
                </div>
                <div v-if="voci.meta.last_page > 1" class="flex items-center justify-between gap-2 pt-1 text-xs text-slate-500" data-testid="pagine-quaderno">
                    <span>Pagina {{ voci.meta.current_page }} di {{ voci.meta.last_page }} · {{ quanti(voci.meta.total, 'voce', 'voci') }}</span>
                    <span class="flex gap-1">
                        <Button variant="outline" size="sm" class="h-7 px-2 text-xs" :disabled="voci.meta.current_page <= 1" @click="vai({ page: voci.meta.current_page - 1 })">Più recenti</Button>
                        <Button variant="outline" size="sm" class="h-7 px-2 text-xs" :disabled="voci.meta.current_page >= voci.meta.last_page" @click="vai({ page: voci.meta.current_page + 1 })">Meno recenti</Button>
                    </span>
                </div>
            </section>

            <!-- Il lavoro degli assistenti senza una voce nel quaderno -->
            <section v-if="senza_voce.gruppi.length" class="space-y-2 pt-3" data-testid="senza-voce">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Lavoro degli assistenti senza una voce nel quaderno</h2>
                <p class="text-xs text-slate-500">Negli ultimi {{ giorni === 1 ? 'giorno' : `${giorni} giorni` }}: quello che il registro delle azioni ha visto fare a una chiave mentre non aveva una voce aperta.</p>
                <ul class="divide-y rounded-md border bg-white dark:bg-slate-900">
                    <li v-for="g in senza_voce.gruppi" :key="`${g.chiave.id}-${g.giorno}`" class="space-y-0.5 px-3 py-2 text-xs" data-testid="gruppo-senza-voce">
                        <p class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <span class="inline-flex items-center gap-1 font-medium text-slate-800 dark:text-slate-200">
                                <Bot class="h-3.5 w-3.5 text-violet-600" /> {{ g.chiave.nome ?? 'Chiave' }}<span v-if="g.chiave.utente" class="font-normal text-slate-500">(chiave di {{ g.chiave.utente }})</span>
                            </span>
                            <span class="text-slate-500">{{ nomeGiorno(g.giorno) }}, {{ ora(g.prima) }}–{{ ora(g.ultima) }}</span>
                        </p>
                        <p class="text-slate-700 dark:text-slate-300">{{ riassuntoRegistro(g) }}<template v-if="g.condomini.length"> · {{ g.condomini.map((c) => c.nome ?? `n. ${c.id}`).join(', ') }}</template></p>
                        <p v-if="funzioniDi(g)" class="truncate text-slate-500" :title="funzioniDi(g)">{{ funzioniDi(g) }}</p>
                        <p v-for="(r, i) in g.rifiuti.slice(0, 2)" :key="i" class="text-rose-700 dark:text-rose-300">Rifiutata{{ r.volte > 1 ? ` ${r.volte} volte` : '' }}: {{ r.motivo }}</p>
                    </li>
                </ul>
            </section>
        </div>

        <ScriviNota v-model:open="finestra" :voce="inModifica" :condomini="opzioni.condomini" :utente-id="utenteId" />
    </AppLayout>
</template>
