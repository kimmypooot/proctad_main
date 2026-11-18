<script setup>
import KitEmptyState from '@cscro8/ui/Components/UI/EmptyState.vue';

/**
 * The shared kit's empty state (@cscro8/ui) — the brand-tinted icon that pops
 * in, the title and the muted description — on a card surface, because
 * PROCTAD places it directly on the page where a list would be, while IMIS
 * puts it inside a card or table. The `action` slot is passed through.
 */
defineProps({
    icon: { type: String, default: 'newspaper' },
    title: { type: String, required: true },
    description: { type: String, default: null },
});
</script>

<template>
    <div class="rounded-lg border border-border bg-surface">
        <KitEmptyState :icon="icon" :title="title" :description="description">
            <template v-if="$slots.action" #action>
                <slot name="action" />
            </template>
        </KitEmptyState>
    </div>
</template>
