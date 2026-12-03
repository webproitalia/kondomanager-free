<script setup lang="ts">
/**
 * La finestra «Invia al manutentore» della scheda di una segnalazione (Web Pro Italia, 03/12/2026).
 *
 * L'amministratore cerca e sceglie un fornitore dell'elenco, raggruppato per mestiere, e dice come lo avvisa:
 *  - «Email» (solo se il fornitore ha un'email in scheda): l'email la manda il gestionale, con il testo proposto che qui
 *    si può correggere;
 *  - «L'ho già avvisato io» (telefono, WhatsApp, a voce…): resta la sola annotazione, e dal gestionale non parte niente.
 *
 * Un registro solo, nel gestionale: chi fa l'azione manda il messaggio al fornitore; l'altra parte (l'app dei condòmini)
 * riceve solo l'annotazione. Il testo proposto e i recapiti del fornitore li dà il server (`…inoltri.proposta`), così
 * la finestra e gli assistenti partono dalla stessa frase.
 */
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { AlertTriangle, Check, LoaderCircle, Mail, Phone, Search, Send, StickyNote } from 'lucide-vue-next';
import { usePermission } from '@/composables/permissions';
import { MODI_GIA_AVVISATO, corpoInoltro, fornitoriPerMestiere, type CanaleInoltro, type FornitorePerInoltro } from '@/lib/segnalazioni/inoltri';

const props = defineProps<{
    segnalazioneId: number;
    fornitori: FornitorePerInoltro[];
}>();

const aperta = defineModel<boolean>('open', { default: false });

const { generateRoute } = usePermission();

const ricerca = ref('');
const sceltoId = ref<number | null>(null);
const modo = ref<'email' | 'avvisato'>('email');
const come = ref<CanaleInoltro>('telefono');
const testoEmail = ref('');
const testoToccato = ref(false);
const nota = ref('');
const postaAccesa = ref(true);
const recapiti = ref<{ email: string | null; telefono: string | null; cellulare: string | null } | null>(null);
const errori = ref<Record<string, string>>({});
const inviando = ref(false);

const gruppi = computed(() => fornitoriPerMestiere(props.fornitori, ricerca.value));
const scelto = computed(() => props.fornitori.find((f) => f.id === sceltoId.value) ?? null);
const primoErrore = computed(() => errori.value.canale ?? errori.value.fornitore_id ?? errori.value.messaggio ?? Object.values(errori.value)[0] ?? null);

// Quale lettura è l'ultima chiesta: una più vecchia che arriva dopo non la sostituisce.
let letturaChiesta = 0;

/** Il testo proposto e se la posta è accesa; con un fornitore, anche i suoi recapiti. Se non arriva, la finestra funziona lo stesso. */
async function leggiProposta(fornitoreId: number | null) {
    const questa = ++letturaChiesta;
    try {
        const risposta = await axios.get(route(generateRoute('segnalazioni.inoltri.proposta'), { segnalazione: props.segnalazioneId }), {
            params: fornitoreId ? { fornitore_id: fornitoreId } : {},
        });
        if (questa !== letturaChiesta || !aperta.value) return;

        postaAccesa.value = risposta.data.posta_accesa !== false;
        // Il testo proposto non scavalca quello che l'amministratore ha già corretto.
        if (!testoToccato.value) testoEmail.value = risposta.data.messaggio ?? '';
        if (fornitoreId && risposta.data.fornitore?.id === sceltoId.value) {
            recapiti.value = { email: risposta.data.fornitore.email ?? null, telefono: risposta.data.fornitore.telefono ?? null, cellulare: risposta.data.fornitore.cellulare ?? null };
        }
    } catch {
        // Senza la proposta il campo resta com'è: con il testo vuoto il gestionale manda comunque quello proposto.
    }
}

watch(aperta, (v) => {
    if (!v) return;
    ricerca.value = '';
    sceltoId.value = null;
    modo.value = 'email';
    come.value = 'telefono';
    testoEmail.value = '';
    testoToccato.value = false;
    nota.value = '';
    recapiti.value = null;
    errori.value = {};
    leggiProposta(null);
}, { immediate: true });

function scegli(f: FornitorePerInoltro) {
    sceltoId.value = f.id;
    recapiti.value = null;
    errori.value = {};
    // «Email» c'è solo per chi ha un'email in scheda.
    modo.value = f.ha_email ? 'email' : 'avvisato';
    leggiProposta(f.id);
}

function invia() {
    if (!scelto.value || inviando.value) return;

    router.post(
        route(generateRoute('segnalazioni.inoltri.store'), { segnalazione: props.segnalazioneId }),
        corpoInoltro({ fornitoreId: scelto.value.id, modo: modo.value, come: come.value, testoEmail: testoEmail.value, nota: nota.value }),
        {
            preserveScroll: true,
            onStart: () => { inviando.value = true; errori.value = {}; },
            onSuccess: () => { aperta.value = false; },
            onError: (e: Record<string, string>) => { errori.value = e; },
            onFinish: () => { inviando.value = false; },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="aperta">
        <DialogContent class="sm:max-w-[640px] max-h-[90vh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>Invia al manutentore</DialogTitle>
                <DialogDescription>
                    Scegli il fornitore a cui girare la segnalazione. Con «Email» gli scrive il gestionale; se lo hai già avvisato tu, resta solo l'annotazione.
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-5 text-sm">
                <!-- 1. A chi -->
                <div class="space-y-2">
                    <div class="relative">
                        <Search class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                        <Input v-model="ricerca" type="search" class="pl-8" placeholder="Cerca per nome o per mestiere…" aria-label="Cerca un fornitore" data-testid="cerca-fornitore" />
                    </div>

                    <div class="max-h-56 overflow-y-auto rounded-lg border" data-testid="elenco-fornitori">
                        <p v-if="fornitori.length === 0" class="p-4 text-muted-foreground">
                            Nell'elenco dei fornitori non c'è ancora nessuno. Aggiungi il manutentore dalla pagina «Fornitori», poi torna qui.
                        </p>
                        <p v-else-if="gruppi.length === 0" class="p-4 text-muted-foreground" data-testid="nessun-fornitore">
                            Nessun fornitore con questo nome o mestiere.
                        </p>

                        <div v-for="gruppo in gruppi" :key="gruppo.categoria">
                            <p class="sticky top-0 bg-slate-50 dark:bg-slate-900 px-3 py-1.5 text-[10px] font-bold uppercase tracking-widest text-slate-500" data-testid="mestiere">
                                {{ gruppo.categoria }}
                            </p>
                            <button
                                v-for="f in gruppo.fornitori"
                                :key="f.id"
                                type="button"
                                class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-slate-50 dark:hover:bg-slate-800/60 cursor-pointer"
                                :class="{ 'bg-slate-100 dark:bg-slate-800': f.id === sceltoId }"
                                :aria-pressed="f.id === sceltoId"
                                :data-testid="`fornitore-${f.id}`"
                                @click="scegli(f)"
                            >
                                <span class="min-w-0 truncate font-medium text-slate-900 dark:text-slate-100">{{ f.nome }}</span>
                                <span class="flex shrink-0 items-center gap-2 text-slate-400">
                                    <Mail v-if="f.ha_email" class="h-3.5 w-3.5" aria-label="Ha un'email" />
                                    <Phone v-if="f.ha_telefono" class="h-3.5 w-3.5" aria-label="Ha un telefono" />
                                    <Check v-if="f.id === sceltoId" class="h-4 w-4 text-emerald-600" />
                                </span>
                            </button>
                        </div>
                    </div>
                </div>

                <template v-if="scelto">
                    <!-- I recapiti del fornitore scelto: servono anche a chi lo chiama. -->
                    <p v-if="recapiti && (recapiti.email || recapiti.telefono || recapiti.cellulare)" class="text-xs text-muted-foreground" data-testid="recapiti">
                        <span class="font-semibold text-slate-700 dark:text-slate-300">{{ scelto.nome }}</span>
                        <template v-if="recapiti.email"> · {{ recapiti.email }}</template>
                        <template v-if="recapiti.telefono"> · tel. {{ recapiti.telefono }}</template>
                        <template v-if="recapiti.cellulare"> · cell. {{ recapiti.cellulare }}</template>
                    </p>

                    <!-- 2. Come -->
                    <div class="space-y-2">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <button
                                type="button"
                                class="flex items-center gap-2 rounded-lg border px-3 py-2 text-left cursor-pointer disabled:cursor-not-allowed disabled:opacity-50"
                                :class="modo === 'email' ? 'border-slate-900 dark:border-slate-200 bg-slate-50 dark:bg-slate-800' : 'hover:bg-slate-50 dark:hover:bg-slate-800/60'"
                                :aria-pressed="modo === 'email'"
                                :disabled="!scelto.ha_email"
                                data-testid="modo-email"
                                @click="modo = 'email'"
                            >
                                <Mail class="h-4 w-4 shrink-0" />
                                <span>
                                    <span class="block font-medium">Email</span>
                                    <span class="block text-xs text-muted-foreground">{{ scelto.ha_email ? 'Gli scrive il gestionale' : 'Non ha un\'email in scheda' }}</span>
                                </span>
                            </button>
                            <button
                                type="button"
                                class="flex items-center gap-2 rounded-lg border px-3 py-2 text-left cursor-pointer"
                                :class="modo === 'avvisato' ? 'border-slate-900 dark:border-slate-200 bg-slate-50 dark:bg-slate-800' : 'hover:bg-slate-50 dark:hover:bg-slate-800/60'"
                                :aria-pressed="modo === 'avvisato'"
                                data-testid="modo-avvisato"
                                @click="modo = 'avvisato'"
                            >
                                <StickyNote class="h-4 w-4 shrink-0" />
                                <span>
                                    <span class="block font-medium">L'ho già avvisato io</span>
                                    <span class="block text-xs text-muted-foreground">Resta solo l'annotazione</span>
                                </span>
                            </button>
                        </div>

                        <div v-if="modo === 'avvisato'" class="flex items-center gap-2">
                            <Label for="come-avvisato" class="shrink-0">Come?</Label>
                            <select id="come-avvisato" v-model="come" class="h-8 rounded-md border px-2 bg-transparent" data-testid="come-avvisato">
                                <option v-for="m in MODI_GIA_AVVISATO" :key="m.canale" :value="m.canale">{{ m.etichetta }}</option>
                            </select>
                        </div>
                    </div>

                    <!-- 3. Il testo -->
                    <div v-if="modo === 'email'" class="space-y-2">
                        <p v-if="!postaAccesa" class="flex items-start gap-2 rounded-md border border-amber-200 dark:border-amber-900/60 bg-amber-50 dark:bg-amber-900/20 p-3 text-amber-900 dark:text-amber-200" data-testid="posta-spenta">
                            <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
                            <span>La posta del gestionale è spenta: l'email non partirà e resterà solo l'annotazione. Avvisa il manutentore in un altro modo.</span>
                        </p>
                        <Label for="testo-email">Testo dell'email</Label>
                        <Textarea id="testo-email" v-model="testoEmail" class="min-h-48" maxlength="5000" data-testid="testo-email" @input="testoToccato = true" />
                        <p class="text-xs text-muted-foreground">È il testo proposto: correggilo come vuoi prima di inviare.</p>
                    </div>
                    <div v-else class="space-y-2">
                        <Label for="nota-avviso">Nota (facoltativa)</Label>
                        <Textarea id="nota-avviso" v-model="nota" class="min-h-20" maxlength="5000" placeholder="Che cosa vi siete detti, quando passa…" data-testid="nota-avviso" />
                    </div>

                    <p v-if="primoErrore" class="text-sm text-destructive" role="alert" data-testid="errore-inoltro">{{ primoErrore }}</p>
                </template>
            </div>

            <DialogFooter class="gap-2">
                <Button type="button" variant="outline" :disabled="inviando" @click="aperta = false">Annulla</Button>
                <Button type="button" :disabled="!scelto || inviando" data-testid="conferma-inoltro" @click="invia">
                    <LoaderCircle v-if="inviando" class="h-4 w-4 animate-spin" />
                    <Send v-else-if="modo === 'email'" class="h-4 w-4" />
                    <StickyNote v-else class="h-4 w-4" />
                    {{ modo === 'email' ? 'Invia' : 'Annota' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
