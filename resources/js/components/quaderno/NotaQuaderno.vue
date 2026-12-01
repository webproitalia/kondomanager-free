<script setup lang="ts">
/**
 * Una nota del quaderno di lavoro (Web Pro Italia, 01/12/2026): chi, quando, su quale condominio, e i tre testi (solo
 * quelli scritti). Sotto la nota di un assistente, i numeri che il gestionale aggiunge da solo dal registro delle azioni:
 * le scritture riuscite e rifiutate dalla sua nota precedente, con le frasi dei rifiuti.
 *
 * Da telefono i tre testi stanno uno sotto l'altro; da computer affiancati.
 */
import { computed } from 'vue';
import { Bot, Building2, Pencil, UserRound } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { nomeCondominio, quando, riassuntoRegistro, type Nota } from '@/lib/quaderno';

const props = defineProps<{ nota: Nota }>();
defineEmits<{ modifica: [nota: Nota] }>();

const numeri = computed(() => riassuntoRegistro(props.nota.registro));
const testi = computed(() => ([
    { chiave: 'fatto', titolo: 'Fatto', testo: props.nota.fatto, classe: '' },
    { chiave: 'da_fare', titolo: 'Da dove ripartire', testo: props.nota.da_fare, classe: '' },
    { chiave: 'da_sapere', titolo: 'Da sapere', testo: props.nota.da_sapere, classe: 'bg-amber-50 border-amber-200 dark:bg-amber-950/30 dark:border-amber-900' },
]).filter((t) => t.testo));
</script>

<template>
    <article class="rounded-md border bg-white px-3 py-3 sm:px-4 dark:bg-slate-900" data-testid="nota-quaderno" :data-nota="nota.id">
        <header class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
            <p class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-500">
                <span class="inline-flex items-center gap-1 text-sm font-semibold text-slate-900 dark:text-slate-100" data-testid="chi-nota">
                    <Bot v-if="nota.chi.assistente" class="h-4 w-4 text-violet-600" aria-label="Assistente AI" />
                    <UserRound v-else class="h-4 w-4 text-slate-500" aria-label="Persona dello studio" />
                    {{ nota.chi.nome }}
                </span>
                <span class="inline-flex items-center gap-1" data-testid="condominio-nota"><Building2 class="h-3.5 w-3.5" />{{ nomeCondominio(nota.condominio) }}</span>
                <span data-testid="quando-nota">{{ quando(nota.quando) }}<template v-if="nota.corretta"> · corretta {{ quando(nota.corretta) }}</template></span>
            </p>
            <Button v-if="nota.propria" variant="outline" size="sm" class="h-7 px-2 text-xs" data-testid="modifica-nota" @click="$emit('modifica', nota)"><Pencil class="mr-1 h-3.5 w-3.5" /> Modifica</Button>
        </header>

        <div class="mt-2 grid gap-2 md:grid-cols-3">
            <section v-for="t in testi" :key="t.chiave" class="rounded border px-2.5 py-2" :class="t.classe" :data-testid="`testo-${t.chiave}`">
                <h4 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ t.titolo }}</h4>
                <p class="mt-0.5 whitespace-pre-line break-words text-xs text-slate-800 dark:text-slate-200">{{ t.testo }}</p>
            </section>
        </div>

        <!-- I numeri che il gestionale aggiunge da solo -->
        <div v-if="numeri" class="mt-2 space-y-1 border-t pt-2 text-xs" data-testid="registro-nota">
            <p class="text-slate-600 dark:text-slate-400"><span class="font-medium">Dal registro:</span> {{ numeri }}</p>
            <p v-if="nota.registro?.funzioni.length" class="truncate text-slate-500" :title="nota.registro.funzioni.map((f) => f.nome).join(', ')">
                {{ nota.registro.funzioni.slice(0, 4).map((f) => f.nome).join(', ') }}<template v-if="nota.registro.funzioni.length > 4">, …</template>
            </p>
            <p v-for="(r, i) in nota.registro?.rifiuti.slice(0, 3)" :key="i" class="text-rose-700 dark:text-rose-300" data-testid="rifiuto-nota">
                Rifiutata{{ r.volte > 1 ? ` ${r.volte} volte` : '' }} ({{ r.nome }}): {{ r.motivo }}
            </p>
        </div>
    </article>
</template>
