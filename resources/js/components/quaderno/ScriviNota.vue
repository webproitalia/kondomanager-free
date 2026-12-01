<script setup lang="ts">
/**
 * La finestra «Scrivi una nota» del quaderno di lavoro (Web Pro Italia, 01/12/2026): una persona dello studio lascia una
 * nota per chi viene dopo, persona o assistente («domani ricomincia dalla Residenza Le Ginestre»), o corregge una nota sua. La finestra
 * sta sopra la pagina: chi la chiude ritrova l'elenco dov'era.
 */
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { datiModulo, moduloDa, moduloPieno, type Nota } from '@/lib/quaderno';

const props = defineProps<{
    open: boolean;
    /** La nota da correggere; `null` per una nota nuova. */
    nota: Nota | null;
    condomini: { id: number; nome: string }[];
}>();
const emit = defineEmits<{ 'update:open': [aperta: boolean] }>();

const modulo = useForm(moduloDa(null));

watch(() => [props.open, props.nota] as const, ([aperta]) => {
    if (aperta) {
        modulo.defaults(moduloDa(props.nota));
        modulo.reset();
        modulo.clearErrors();
    }
}, { immediate: true });

const eliminato = computed(() => !! props.nota?.condominio?.eliminato);
const pieno = computed(() => moduloPieno(modulo));

const salva = () => {
    const opzioni = { preserveScroll: true, onSuccess: () => emit('update:open', false) };
    const trasforma = () => {
        const dati = datiModulo(modulo.data());
        // Il condominio eliminato di una nota resta com'era (con il suo nome), se non se ne sceglie un altro.
        if (eliminato.value && ! modulo.condominio_id) {
            delete dati.condominio_id;
        }

        return dati;
    };

    if (props.nota) {
        modulo.transform(trasforma).patch(`/admin/quaderno/${props.nota.id}`, opzioni);
    } else {
        modulo.transform(trasforma).post('/admin/quaderno', opzioni);
    }
};
</script>

<template>
    <Dialog :open="open" @update:open="(v: boolean) => emit('update:open', v)">
        <DialogContent class="max-h-[92vh] grid-cols-[minmax(0,1fr)] overflow-y-auto p-4 sm:max-w-2xl sm:p-6" data-testid="scrivi-nota">
            <DialogHeader>
                <DialogTitle>{{ nota ? 'Correggi la nota' : 'Scrivi una nota' }}</DialogTitle>
                <DialogDescription>Per chi viene dopo, persona o assistente: basta una delle tre cose.</DialogDescription>
            </DialogHeader>

            <form class="space-y-3" @submit.prevent="salva">
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Condominio</span>
                    <select v-model="modulo.condominio_id" class="h-9 w-full rounded-md border bg-transparent px-2 text-sm" data-testid="nota-condominio">
                        <option value="">{{ eliminato ? `${nota?.condominio?.nome} (eliminato)` : 'Tutto lo studio' }}</option>
                        <option v-for="c in condomini" :key="c.id" :value="String(c.id)">{{ c.nome }}</option>
                    </select>
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Che cosa ho fatto</span>
                    <Textarea v-model="modulo.fatto" rows="3" class="text-sm" data-testid="nota-fatto" />
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Da dove ripartire</span>
                    <Textarea v-model="modulo.da_fare" rows="3" class="text-sm" placeholder="Es. Domani ricomincia dalla Residenza Le Ginestre: prima le fatture di ottobre." data-testid="nota-da-fare" />
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-slate-600">Da sapere</span>
                    <Textarea v-model="modulo.da_sapere" rows="2" class="text-sm" placeholder="Problemi aperti, cose da non riprovare e perché." data-testid="nota-da-sapere" />
                </label>
                <p v-for="(e, campo) in modulo.errors" :key="campo" class="text-xs text-rose-700">{{ e }}</p>

                <DialogFooter class="gap-2">
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Annulla</Button>
                    <Button type="submit" :disabled="modulo.processing || ! pieno" data-testid="nota-salva">Salva</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
