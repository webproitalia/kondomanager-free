<script setup lang="ts">
/**
 * La finestra «Scrivi una nota» del quaderno di lavoro (Web Pro Italia, 01/12/2026): una persona dello studio lascia una
 * nota per chi viene dopo (persona o assistente: «domani ricomincia dalla Residenza Le Ginestre»), o corregge una voce che c'è già.
 * La finestra sta sopra la pagina: chi la chiude ritrova l'elenco dov'era.
 *
 * Una nota nuova nasce «da riprendere» (in attesa di qualcuno). «Ci sto lavorando» la mette in corso: una persona ne ha
 * una sola alla volta, e quella di prima passa in attesa (il messaggio lo dice). Rimettere in corso la voce di un altro
 * non si può: lo dice il gestionale, e qui la scelta è spenta.
 */
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { datiNota, notaDa, type Voce } from '@/lib/quaderno';

const props = defineProps<{
    open: boolean;
    /** La voce da correggere; `null` per una nota nuova. */
    voce: Voce | null;
    condomini: { id: number; nome: string }[];
    /** Chi sta scrivendo: rimettere «in corso» si può solo su una voce propria. */
    utenteId: number | null;
}>();
const emit = defineEmits<{ 'update:open': [aperta: boolean] }>();

const modulo = useForm(notaDa(null));

watch(() => [props.open, props.voce] as const, ([aperta]) => {
    if (aperta) {
        modulo.defaults(notaDa(props.voce));
        modulo.reset();
        modulo.clearErrors();
    }
}, { immediate: true });

const propria = computed(() => ! props.voce || (! props.voce.chi.agente && props.voce.chi.utente?.id === props.utenteId));
const condominioEliminato = computed(() => !! props.voce?.condominio?.eliminato);

const salva = () => {
    const opzioni = { preserveScroll: true, onSuccess: () => emit('update:open', false) };
    const trasforma = () => {
        const dati = datiNota(modulo.data());
        // Il condominio di una voce che lo aveva e che è stato eliminato non si tocca: resta il nome di allora.
        if (condominioEliminato.value && ! modulo.condominio_id) {
            delete dati.condominio_id;
        }

        return dati;
    };

    if (props.voce) {
        modulo.transform(trasforma).patch(`/admin/quaderno/${props.voce.id}`, opzioni);
    } else {
        modulo.transform(trasforma).post('/admin/quaderno', opzioni);
    }
};

const classeCampo = 'w-full rounded-md border bg-transparent px-2 text-sm';
</script>

<template>
    <Dialog :open="open" @update:open="(v: boolean) => emit('update:open', v)">
        <DialogContent class="max-h-[92vh] grid-cols-[minmax(0,1fr)] overflow-y-auto p-4 sm:max-w-2xl sm:p-6" data-testid="scrivi-nota">
            <DialogHeader>
                <DialogTitle>{{ voce ? `Modifica la voce n. ${voce.id}` : 'Scrivi una nota' }}</DialogTitle>
                <DialogDescription>
                    {{ voce ? 'I testi che salvi prendono il posto di quelli di prima.' : 'Per chi viene dopo, persona o assistente: che cosa è stato fatto, da dove ripartire, che cosa sapere.' }}
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-3" @submit.prevent="salva">
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Titolo</span>
                    <Input v-model="modulo.titolo" maxlength="150" placeholder="Es. Domani ricomincia dalla Residenza Le Ginestre" data-testid="nota-titolo" required />
                    <span v-if="modulo.errors.titolo" class="text-xs text-rose-700">{{ modulo.errors.titolo }}</span>
                </label>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block space-y-1">
                        <span class="text-xs font-medium text-slate-600">Condominio</span>
                        <select v-model="modulo.condominio_id" :class="[classeCampo, 'h-9']" data-testid="nota-condominio">
                            <option value="">{{ condominioEliminato ? `${voce?.condominio?.nome} (eliminato)` : 'Tutto lo studio' }}</option>
                            <option v-for="c in condomini" :key="c.id" :value="String(c.id)">{{ c.nome }}</option>
                        </select>
                    </label>
                    <label class="block space-y-1">
                        <span class="text-xs font-medium text-slate-600">Stato</span>
                        <select v-model="modulo.stato" :class="[classeCampo, 'h-9']" data-testid="nota-stato">
                            <option value="in_attesa">Da riprendere (in attesa)</option>
                            <option value="in_corso" :disabled="! propria && voce?.stato !== 'in_corso'">Ci sto lavorando (in corso)</option>
                            <option value="finito">Finito</option>
                        </select>
                        <span v-if="modulo.errors.stato" class="text-xs text-rose-700">{{ modulo.errors.stato }}</span>
                    </label>
                </div>

                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Che cosa è stato fatto</span>
                    <Textarea v-model="modulo.fatto" rows="3" class="text-sm" data-testid="nota-fatto" />
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Da dove ripartire, che cosa resta</span>
                    <Textarea v-model="modulo.da_fare" rows="3" class="text-sm" placeholder="Es. Ricomincia dagli incassi di ottobre di Residenza Le Ginestre." data-testid="nota-da-fare" />
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Da sapere</span>
                    <Textarea v-model="modulo.da_sapere" rows="2" class="text-sm" placeholder="Problemi aperti, cose da non riprovare e perché." data-testid="nota-da-sapere" />
                </label>
                <p v-for="(e, campo) in modulo.errors" v-show="! ['titolo', 'stato'].includes(String(campo))" :key="campo" class="text-xs text-rose-700">{{ e }}</p>

                <DialogFooter class="gap-2">
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Annulla</Button>
                    <Button type="submit" :disabled="modulo.processing || ! modulo.titolo.trim()" data-testid="nota-salva">Salva</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
