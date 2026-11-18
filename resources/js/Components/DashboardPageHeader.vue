<script setup>
defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: null },
});
</script>

<!-- The page title in the shared kit's look (@cscro8/ui PageHeader, IMIS's
     ".pagetitle"): a navy semibold title, muted description, actions aligned
     to it. PROCTAD's slots (back, eyebrow, badges) are kept. -->
<template>
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <div v-if="$slots.back" class="mb-1">
                <slot name="back" />
            </div>
            <p v-if="$slots.eyebrow" class="font-mono text-sm font-semibold text-text-muted">
                <slot name="eyebrow" />
            </p>
            <h1 class="text-xl font-semibold text-link sm:text-2xl" :class="$slots.eyebrow && 'mt-1'">
                {{ title }}
            </h1>
            <p v-if="subtitle || $slots.subtitle" class="mt-1 max-w-3xl text-sm text-text-muted">
                <slot name="subtitle">{{ subtitle }}</slot>
            </p>
            <div v-if="$slots.badges" class="mt-2 flex flex-wrap items-center gap-2">
                <slot name="badges" />
            </div>
        </div>
        <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2 sm:shrink-0">
            <slot name="actions" />
        </div>
    </div>
</template>
