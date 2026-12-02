<script setup lang="ts">

import { ref, computed } from 'vue';
import { watchDebounced } from '@vueuse/core';
import { Link, usePage } from '@inertiajs/vue3';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Plus, AlertTriangle } from 'lucide-vue-next';
import { usePermission } from "@/composables/permissions";
import { useTabellaServer } from '@/composables/useTabellaServer';
import { filtroIniziale } from '@/composables/filtroIniziale';
import { Permission } from "@/enums/Permission";
import { trans } from 'laravel-vue-i18n';
import DataTableFacetedFilter from '@/components/documenti/DataTableFacetedFilter.vue';
import { useCondomini } from '@/composables/useCondomini';
import type { Table } from '@tanstack/vue-table';
import type { Anagrafica } from '@/types/anagrafiche';

const props = defineProps<{
  table: Table<Anagrafica>
}>()

const { hasPermission, generateRoute } = usePermission();

// LOGICA DROPDOWN CONDOMINI
const { condomini, isLoading, loadCondomini } = useCondomini()
const condominioColumn = props.table.getColumn('condomini')

const handleOpenDropdown = () => {
  loadCondomini()
}

// LOGICA FILTRI ATTIVI
// Il campo nasce con la ricerca che l'elenco ha già (dopo una scheda laterale, «Indietro», un indirizzo già filtrato).
const nomeFilter = ref(filtroIniziale('nome'))

// «Da verificare» (Web Pro Italia, 02/12/2026): solo le schede con il segno, quelle nate dall'app dei condòmini senza essere
// riconosciute. Nasce acceso se l'indirizzo lo chiede già; il numero è su tutta la rubrica (`da_verificare_count`).
const soloDaVerificare = ref(['1', 'true'].includes(filtroIniziale('da_verificare')))
const pagina = usePage<{ da_verificare_count?: number }>()
const quanteDaVerificare = computed(() => pagina.props.da_verificare_count ?? 0)

const condominioFilter = computed(() => {
  const val = condominioColumn?.getFilterValue()
  return Array.isArray(val) ? val : []
})

// DEBOUNCE E ROUTING SERVER-SIDE
const { filtra } = useTabellaServer(() => route(generateRoute('anagrafiche.index')))

watchDebounced(
  [nomeFilter, condominioFilter, soloDaVerificare],
  ([nome, condominio_id, daVerificare]) => {
    // Ogni filtro che può essere vuoto viaggia come `null`, mai omesso: la richiesta riparte da ciò
    // che c'è nell'URL, e un filtro omesso resterebbe quello di prima. Per il filtro sfaccettato
    // dei condomìni il «vuoto» è la lista senza elementi.
    const filtri: Record<string, any> = {
      nome: nome || null,
      condominio_id: condominio_id.length > 0 ? condominio_id : null,
      da_verificare: daVerificare ? 1 : null,
    }

    filtra(filtri, () => {
      if (!nome && condominio_id.length === 0 && !daVerificare) {
        props.table.reset()
      }
    })
  },
  { debounce: 300 }
)
</script>

<template>
  <div class="flex items-center justify-between w-full mb-3">
    <div class="flex items-center space-x-2">
        <Input
          :placeholder="trans('anagrafiche.table.filter')"
          v-model="nomeFilter"
          class="h-8 w-[150px] lg:w-[250px]"
        />

        <DataTableFacetedFilter
          v-if="condominioColumn"
          :column="condominioColumn"
          title="Condominio"
          :options="condomini"
          :isLoading="isLoading"
          @open="handleOpenDropdown"
          @update:filter="() => {}"
        />

        <Button
          type="button"
          variant="outline"
          size="sm"
          class="h-8 border-dashed"
          :class="soloDaVerificare ? 'border-solid border-amber-400 bg-amber-50 text-amber-900 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-900/30 dark:text-amber-200' : ''"
          :aria-pressed="soloDaVerificare"
          title="Solo le schede nate dall'app dei condòmini che possono essere doppioni"
          data-testid="filtro-da-verificare"
          @click="soloDaVerificare = !soloDaVerificare"
        >
          <AlertTriangle class="h-4 w-4 text-amber-500" />
          Da verificare
          <Badge v-if="quanteDaVerificare > 0" variant="secondary" class="rounded-sm px-1 font-normal" data-testid="conteggio-da-verificare">
            {{ quanteDaVerificare }}
          </Badge>
        </Button>
    </div>

    <!-- Il permesso del modulo nuovo e del salvataggio (`AnagraficaPolicy::create`), non quello degli account. -->
    <Link
      as="button"
      v-if="hasPermission([Permission.CREATE_ANAGRAFICHE])"
      :href="route(generateRoute('anagrafiche.create'))"
      class="inline-flex items-center gap-2 px-3 py-2 rounded-lg bg-slate-900 dark:bg-slate-700 border border-slate-800 shadow-sm text-xs font-medium text-white hover:bg-slate-800 dark:hover:bg-slate-600 transition-colors"
    >
      <Plus class="w-3.5 h-3.5 text-green-500" />
      <span>{{ trans('anagrafiche.actions.new_resident') }}</span>
    </Link>
  </div>
</template>
