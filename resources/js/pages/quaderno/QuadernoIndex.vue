<script setup lang="ts">
/**
 * Il quaderno di lavoro dello studio (Web Pro Italia, 01/12/2026): le note lasciate alla fine di un lavoro dagli
 * assistenti AI (Claude, Maeve…) e dalle persone dello studio, dalla più recente. Chi riprende un lavoro parte da qui.
 * Filtri per condominio e per chi (nell'indirizzo); «Scrivi una nota»; «Modifica» solo sulle note proprie.
 */
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Bot, NotebookPen, PenLine } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import PageHeaderGuide from '@/components/PageHeaderGuide.vue';
import Alert from '@/components/Alert.vue';
import { Button } from '@/components/ui/button';
import NotaQuaderno from '@/components/quaderno/NotaQuaderno.vue';
import ScriviNota from '@/components/quaderno/ScriviNota.vue';
import { parametri, quanti, type Filtri, type Nota } from '@/lib/quaderno';

const props = defineProps<{
    note: { data: Nota[]; meta: { current_page: number; last_page: number; total: number } };
    filtri: Filtri;
    opzioni: { condomini: { id: number; nome: string }[]; chi: { valore: string; nome: string; assistente: boolean }[] };
}>();

const INDIRIZZO = '/admin/quaderno';
const page = usePage();
const avviso = computed(() => (page.props.flash as { message?: { message: string; type: 'success' | 'error' | 'warning' | 'info' } } | undefined)?.message ?? null);

const vai = (cambio: Partial<Record<keyof Filtri, string | number | null>>) =>
    router.get(INDIRIZZO, parametri(props.filtri, cambio), { preserveState: true, preserveScroll: true, replace: true });
const filtrato = computed(() => !! (props.filtri.condominio || props.filtri.chi));

const finestra = ref(false);
const inModifica = ref<Nota | null>(null);
const scrivi = (nota: Nota | null = null) => {
    inModifica.value = nota;
    finestra.value = true;
};

const pageGuides = [
    { title: 'Che cos\'è', description: 'Le note di chi ha lavorato nel gestionale, assistenti AI e persone dello studio: che cosa ha fatto, da dove ripartire, che cosa sapere.', icon: NotebookPen, colorVariant: 'blue' as const },
    { title: 'Gli assistenti', description: 'Lo leggono prima di cominciare e scrivono la nota alla fine. Sotto la loro nota il gestionale aggiunge da solo le scritture fatte, riuscite e rifiutate.', icon: Bot, colorVariant: 'emerald' as const },
    { title: 'Scrivi anche tu', description: 'Con «Scrivi una nota» lasci un\'indicazione a chi viene dopo: «domani ricomincia dalla Residenza Le Ginestre».', icon: PenLine, colorVariant: 'amber' as const },
];
const breadcrumbs = [{ title: 'Quaderno di lavoro', href: INDIRIZZO }];
const classeScelta = 'h-8 max-w-[14rem] rounded-md border bg-transparent px-2 text-xs';
</script>

<template>
    <Head title="Quaderno di lavoro" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-3 px-4 py-6 sm:px-6 sm:py-8">
            <PageHeaderGuide
                page-title="Quaderno di lavoro"
                page-subtitle="Chi ha lavorato nel gestionale, che cosa ha fatto e da dove ripartire."
                :guides="pageGuides"
                :breadcrumbs="breadcrumbs"
            >
                <template #actions>
                    <Button class="h-8 gap-2 px-3 text-xs" data-testid="scrivi-nota-apri" @click="scrivi()"><PenLine class="h-3.5 w-3.5" /> Scrivi una nota</Button>
                </template>
            </PageHeaderGuide>

            <div v-if="avviso" data-testid="messaggio-quaderno"><Alert :message="avviso.message" :type="avviso.type" /></div>

            <div class="flex flex-wrap items-center gap-2" data-testid="filtri-quaderno">
                <select :value="filtri.condominio ?? ''" :class="classeScelta" aria-label="Condominio" data-testid="filtro-condominio" @change="vai({ condominio: ($event.target as HTMLSelectElement).value || null })">
                    <option value="">Tutti i condomìni</option>
                    <option value="studio">Solo tutto lo studio</option>
                    <option v-for="c in opzioni.condomini" :key="c.id" :value="String(c.id)">{{ c.nome }}</option>
                </select>
                <select :value="filtri.chi ?? ''" :class="classeScelta" aria-label="Chi" data-testid="filtro-chi" @change="vai({ chi: ($event.target as HTMLSelectElement).value || null })">
                    <option value="">Tutti</option>
                    <option v-for="c in opzioni.chi" :key="c.valore" :value="c.valore">{{ c.nome }}</option>
                </select>
                <span class="text-xs text-slate-500">{{ quanti(note.meta.total, 'nota', 'note') }}</span>
            </div>

            <section class="space-y-2" data-testid="note-quaderno">
                <NotaQuaderno v-for="n in note.data" :key="n.id" :nota="n" @modifica="scrivi" />
                <div v-if="! note.data.length" class="rounded-md border border-dashed bg-white px-4 py-8 text-center text-sm text-slate-500 dark:bg-slate-900" data-testid="quaderno-vuoto">
                    <template v-if="filtrato">Nessuna nota con questi filtri.</template>
                    <template v-else>Il quaderno è ancora vuoto. Gli assistenti lo riempiono lavorando; tu puoi cominciare con «Scrivi una nota».</template>
                </div>
                <div v-if="note.meta.last_page > 1" class="flex items-center justify-between gap-2 pt-1 text-xs text-slate-500" data-testid="pagine-quaderno">
                    <span>Pagina {{ note.meta.current_page }} di {{ note.meta.last_page }}</span>
                    <span class="flex gap-1">
                        <Button variant="outline" size="sm" class="h-7 px-2 text-xs" :disabled="note.meta.current_page <= 1" @click="vai({ page: note.meta.current_page - 1 })">Più recenti</Button>
                        <Button variant="outline" size="sm" class="h-7 px-2 text-xs" :disabled="note.meta.current_page >= note.meta.last_page" @click="vai({ page: note.meta.current_page + 1 })">Meno recenti</Button>
                    </span>
                </div>
            </section>
        </div>

        <ScriviNota v-model:open="finestra" :nota="inModifica" :condomini="opzioni.condomini" />
    </AppLayout>
</template>
