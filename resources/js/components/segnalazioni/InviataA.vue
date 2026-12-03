<script setup lang="ts">
/**
 * La sezione «Inviata a» della scheda di una segnalazione (Web Pro Italia, 03/12/2026): il registro degli invii al
 * manutentore. Una riga per invio: «Termoidraulica Bianchi (Idraulico) · email · 03/12/2026 10:30 · da Giulia».
 *
 * Il registro è uno solo, nel gestionale: ci sono gli invii fatti qui e quelli fatti nell'app dei condòmini, che portano
 * la dicitura «dall'app dei condòmini». Il cestino toglie un'annotazione sbagliata (non «ritira» un'email già partita) e
 * c'è solo sulle righe nate qui: quelle dell'app si tolgono dall'app.
 */
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { ChevronDown, ChevronUp, Send, Smartphone, Trash2, Wrench } from 'lucide-vue-next';
import { usePermission } from '@/composables/permissions';
import { dallApp, dettagliInoltro, nomeFornitore, notaEsito, type Inoltro } from '@/lib/segnalazioni/inoltri';

const props = defineProps<{
    segnalazioneId: number;
    inoltri: Inoltro[];
    /** Chi può girare la segnalazione (lo stesso permesso della modifica): vede il pulsante e il cestino. */
    puoInoltrare: boolean;
}>();

const emit = defineEmits<{ (e: 'invia'): void }>();

const { generateRoute } = usePermission();

const daTogliere = ref<Inoltro | null>(null);
const chiediConferma = ref(false);
const togliendo = ref(false);
const aperti = ref<number[]>([]);

const mostraTesto = (id: number) => aperti.value.includes(id);
function alternaTesto(id: number) {
    aperti.value = mostraTesto(id) ? aperti.value.filter((x) => x !== id) : [...aperti.value, id];
}

function chiediDiTogliere(inoltro: Inoltro) {
    daTogliere.value = inoltro;
    chiediConferma.value = true;
}

function togli() {
    if (!daTogliere.value) return;

    router.delete(route(generateRoute('segnalazioni.inoltri.destroy'), { segnalazione: props.segnalazioneId, inoltro: daTogliere.value.id }), {
        preserveScroll: true,
        onStart: () => { togliendo.value = true; },
        onFinish: () => {
            togliendo.value = false;
            chiediConferma.value = false;
            daTogliere.value = null;
        },
    });
}
</script>

<template>
    <Card class="shadow-none" data-testid="inviata-a">
        <CardHeader class="pb-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <CardTitle class="text-base font-semibold flex items-center gap-2">
                    <Wrench class="h-4 w-4 text-muted-foreground" />
                    <span>Inviata a</span>
                    <Badge v-if="inoltri.length" variant="secondary" class="tabular-nums">{{ inoltri.length }}</Badge>
                </CardTitle>

                <Button v-if="puoInoltrare" type="button" variant="outline" size="sm" class="h-7 px-2.5 text-xs gap-1.5" data-testid="invia-dal-riquadro" @click="emit('invia')">
                    <Send class="h-3.5 w-3.5 text-muted-foreground" />
                    Invia al manutentore
                </Button>
            </div>
        </CardHeader>

        <CardContent>
            <p v-if="inoltri.length === 0" class="rounded-lg border border-dashed p-4 text-sm text-muted-foreground" data-testid="nessun-invio">
                Questa segnalazione non è ancora stata girata a un manutentore.
            </p>

            <ul v-else class="divide-y rounded-lg border">
                <li v-for="inoltro in inoltri" :key="inoltro.id" class="p-3.5" :data-testid="`invio-${inoltro.id}`">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0 space-y-1">
                            <p class="text-sm font-medium text-slate-900 dark:text-slate-100 break-words">{{ nomeFornitore(inoltro) }}</p>
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground tabular-nums" data-testid="dettagli-invio">
                                <template v-for="(pezzo, i) in dettagliInoltro(inoltro)" :key="i">
                                    <span v-if="i > 0" aria-hidden="true">·</span>
                                    <span>{{ pezzo }}</span>
                                </template>
                                <Badge v-if="dallApp(inoltro)" variant="outline" class="text-xs font-normal gap-1" data-testid="dall-app">
                                    <Smartphone class="h-3 w-3" />
                                    dall'app dei condòmini
                                </Badge>
                                <Badge
                                    v-if="notaEsito(inoltro)"
                                    variant="secondary"
                                    class="text-xs font-normal"
                                    :class="notaEsito(inoltro)?.tono === 'rosso'
                                        ? 'bg-red-500/15 text-red-700 dark:text-red-300 border-red-500/30'
                                        : 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-500/30'"
                                    data-testid="nota-esito"
                                >
                                    {{ notaEsito(inoltro)?.testo }}
                                </Badge>
                            </div>
                        </div>

                        <div class="flex shrink-0 items-center gap-1">
                            <Button
                                v-if="inoltro.messaggio"
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="h-7 px-2 text-xs gap-1"
                                :aria-expanded="mostraTesto(inoltro.id)"
                                data-testid="mostra-testo"
                                @click="alternaTesto(inoltro.id)"
                            >
                                Testo
                                <component :is="mostraTesto(inoltro.id) ? ChevronUp : ChevronDown" class="h-3.5 w-3.5" />
                            </Button>
                            <Button
                                v-if="puoInoltrare && !dallApp(inoltro)"
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="h-7 w-7 p-0 text-slate-400 hover:text-red-600"
                                aria-label="Togli l'annotazione"
                                title="Togli l'annotazione"
                                data-testid="togli-invio"
                                @click="chiediDiTogliere(inoltro)"
                            >
                                <Trash2 class="h-3.5 w-3.5" />
                            </Button>
                        </div>
                    </div>

                    <p v-if="inoltro.messaggio && mostraTesto(inoltro.id)" class="mt-2 rounded-md bg-slate-50 dark:bg-slate-900/40 p-3 text-xs text-slate-700 dark:text-slate-300 whitespace-pre-line" data-testid="testo-invio">{{ inoltro.messaggio }}</p>
                </li>
            </ul>
        </CardContent>

        <ConfirmDialog
            v-model="chiediConferma"
            title="Togliere l'annotazione?"
            :description="daTogliere ? `Tolgo dal registro l'invio a ${nomeFornitore(daTogliere)}. Se l'email è già partita non si può ritirare: avvisa tu il manutentore.` : ''"
            confirm-text="Togli"
            :loading="togliendo"
            variant="destructive"
            @confirm="togli"
        />
    </Card>
</template>
