<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

/**
 * PROCTAD's card in the shared kit's look (@cscro8/ui Card): flat — a
 * hairline border on the surface, no shadow — and, when it opens something,
 * the kit's `card-interactive` lift. Kept as PROCTAD's own component because
 * pages rely on what the kit's Card does not offer: a padding choice
 * (including none, for a card that only wraps a table) and the whole card as
 * a link. The header and footer slots follow the kit's spacing.
 */
const props = defineProps({
    padding: {
        type: String,
        default: 'md',
        validator: (v) => ['none', 'sm', 'md', 'lg'].includes(v),
    },
    /** Adds the interactive hover treatment. Implied when `href` is set. */
    hover: { type: Boolean, default: false },
    /** When set, the whole card becomes an Inertia link. */
    href: { type: String, default: null },
    /** Use a plain <a> for external/download links instead of an Inertia visit. */
    external: { type: Boolean, default: false },
});

const paddings = { none: '', sm: 'p-4', md: 'p-5', lg: 'p-6' };

const tag = computed(() => {
    if (!props.href) return 'div';
    return props.external ? 'a' : Link;
});

const classes = computed(() => [
    'rounded-lg border border-border bg-surface',
    paddings[props.padding],
    props.hover || props.href !== null ? 'card-interactive' : '',
    props.href ? 'block' : '',
]);
</script>

<template>
    <component :is="tag" :href="href ?? undefined" :class="classes">
        <div v-if="$slots.header" class="mb-4">
            <slot name="header" />
        </div>

        <slot />

        <div v-if="$slots.footer" class="mt-4 border-t border-border pt-4">
            <slot name="footer" />
        </div>
    </component>
</template>
