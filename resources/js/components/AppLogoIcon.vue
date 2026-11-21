<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

interface Props {
    className?: HTMLAttributes['class'];
}

defineProps<Props>();
</script>

<template>
    <!--
        Il marchio (Web Pro Italia, 21/11/2026): tre colonne vicine, media · alta · bassa. Dentro ci sono due idee: i palazzi
        di un condominio e le colonne di un grafico. Prende il colore del testo (`currentColor`): bianco nella barra e nelle
        tessere colorate, scuro sul chiaro. La versione con la tessera turchese è la classe `km-marchio-tessera`
        (`menu-laterale.css`) e, per il browser, `public/favicon-*.png`.
    -->
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="3 4 26 24" :class="className" v-bind="$attrs" fill="currentColor" aria-hidden="true">
        <rect x="5" y="12" width="6" height="14" rx="0.75" />
        <rect x="13" y="6" width="6" height="20" rx="0.75" />
        <rect x="21" y="17" width="6" height="9" rx="0.75" />
    </svg>
</template>
