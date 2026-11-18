<script setup>
import KitTooltip from '@cscro8/ui/Components/UI/Tooltip.vue';

/**
 * The shared kit's tooltip (@cscro8/ui): dark, compact, placed above or below
 * the control by itself, clear of the screen edge. `position` and `wrap` are
 * kept for existing callers — the kit places and wraps on its own.
 */
defineProps({
    text: { type: String, required: true },
    position: { type: String, default: 'top' },
    wrap: { type: Boolean, default: false },
});
</script>

<template>
    <KitTooltip :label="text">
        <slot />
    </KitTooltip>
</template>
