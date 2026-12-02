<script setup lang="ts">
/**
 * Il riquadro giallo «Da verificare» in cima alla scheda e al modulo di modifica di un'anagrafica (Web Pro Italia, 02/12/2026).
 *
 * L'app dei condòmini crea una scheda nuova per chi si iscrive e viene approvato senza essere riconosciuto, e la segna con
 * il motivo in una frase: può essere il doppione di una persona già in rubrica (la moglie, un'email diversa…). Il riquadro
 * dice il motivo e, a chi può modificare le anagrafiche (lo stesso permesso della rotta, `AnagraficaPolicy::update`), offre
 * «Segna come verificata», che toglie il segno e torna a questa pagina.
 *
 * `preserveState`: sul modulo di modifica le modifiche non ancora salvate restano dove sono.
 */
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { AlertTriangle, CheckCircle2, LoaderCircle } from 'lucide-vue-next';
import { usePermission } from '@/composables/permissions';
import { Permission } from '@/enums/Permission';

const props = defineProps<{
  anagraficaId: number | string;
  motivo: string;
}>();

const { generateRoute, hasPermission } = usePermission();

const inCorso = ref(false);

function segnaVerificata() {
  router.patch(route(generateRoute('anagrafiche.verificata'), { anagrafica: props.anagraficaId }), {}, {
    preserveScroll: true,
    preserveState: true,
    onStart: () => { inCorso.value = true; },
    onFinish: () => { inCorso.value = false; },
  });
}
</script>

<template>
  <div
    class="flex flex-col sm:flex-row sm:items-start gap-3 rounded-xl border border-amber-200 dark:border-amber-900/60 bg-amber-50 dark:bg-amber-900/20 p-4"
    data-testid="riquadro-da-verificare"
  >
    <AlertTriangle class="w-5 h-5 text-amber-500 shrink-0 mt-0.5" aria-hidden="true" />

    <div class="min-w-0 flex-1 space-y-1">
      <p class="text-sm font-semibold text-amber-900 dark:text-amber-200">Da verificare</p>
      <p class="text-sm text-amber-900 dark:text-amber-200 whitespace-pre-line" data-testid="motivo-da-verificare">{{ motivo }}</p>
      <p class="text-xs text-amber-800/80 dark:text-amber-300/80">
        Controlla che non sia il doppione di una persona già in rubrica. Quando è a posto, togli il segno.
      </p>
    </div>

    <Button
      v-if="hasPermission([Permission.EDIT_ANAGRAFICHE])"
      type="button"
      size="sm"
      variant="outline"
      class="shrink-0 border-amber-300 dark:border-amber-800 bg-white dark:bg-slate-900 text-amber-900 dark:text-amber-200 hover:bg-amber-100 dark:hover:bg-amber-900/40"
      :disabled="inCorso"
      data-testid="segna-verificata"
      @click="segnaVerificata"
    >
      <LoaderCircle v-if="inCorso" class="w-4 h-4 animate-spin" />
      <CheckCircle2 v-else class="w-4 h-4" />
      Segna come verificata
    </Button>
  </div>
</template>
