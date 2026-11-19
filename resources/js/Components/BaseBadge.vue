<script setup>
import Badge from '@cscro8/ui/Components/UI/Badge.vue';

/**
 * PROCTAD's badge, rendered by the shared kit's Badge so statuses read the
 * same here as in IMIS (one tone palette, light and dark). PROCTAD's badges
 * are statuses, so they stay pills. Variants map onto the kit's tones:
 * brand → info, accent → danger, success, warning, neutral.
 *
 * `xs` is the tight, solid pill for printed and space-constrained contexts
 * (ID cards) — kept as it was, since print output must not change.
 */
defineProps({
    variant: {
        type: String,
        default: 'brand',
        validator: (v) => ['brand', 'accent', 'success', 'warning', 'neutral'].includes(v),
    },
    size: {
        type: String,
        default: 'sm',
        validator: (v) => ['sm', 'xs'].includes(v),
    },
});

const tone = { brand: 'info', accent: 'danger', success: 'success', warning: 'warning', neutral: 'neutral' };

const solid = {
    brand: 'bg-info-bg text-link',
    accent: 'bg-danger-bg text-danger-fg',
    success: 'bg-success-bg text-success-fg',
    warning: 'bg-warning-bg text-warning-fg',
    neutral: 'bg-border text-text',
};
</script>

<template>
    <span
        v-if="size === 'xs'"
        class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.6rem] font-bold uppercase tracking-wide"
        :class="solid[variant]"
    >
        <slot />
    </span>
    <Badge v-else :tone="tone[variant]" pill>
        <slot />
    </Badge>
</template>
