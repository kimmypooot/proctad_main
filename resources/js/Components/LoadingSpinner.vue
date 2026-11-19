<script setup>
import { computed, useAttrs } from 'vue';
import Spinner from '@cscro8/ui/Components/UI/Spinner.vue';

/**
 * The shared kit's spinner (@cscro8/ui) — a faint track with an arc that turns
 * and stretches. Callers size it by class (`h-8 w-8 text-border-strong`); the size
 * is read from that and the rest of the class (the colour) passes through.
 */
defineOptions({ inheritAttrs: false });

const attrs = useAttrs();

const size = computed(() => {
    const match = /(?:^|\s)h-(\d+(?:\.\d+)?)/.exec(String(attrs.class ?? ''));
    const rem = match ? parseFloat(match[1]) : 5;

    return rem <= 4 ? 'sm' : rem <= 6 ? 'md' : 'lg';
});
</script>

<template>
    <Spinner :size="size" label="Loading" :class="attrs.class" />
</template>
