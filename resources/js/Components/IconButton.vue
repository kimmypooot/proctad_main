<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import Tooltip from '@cscro8/ui/Components/UI/Tooltip.vue';

/**
 * Row/card action (Edit, Remove, Download, …) in the shared kit's look — the
 * bordered, toned square of IMIS's ActionButton, with its hover lift and
 * press — keeping PROCTAD's one deliberate difference: below `md` it shows
 * its label as text beside the icon. A tooltip fires on hover and focus, and
 * a touchscreen has neither; a phone user should not have to tap a bare
 * pencil to learn what it does. `aria-label` covers screen readers.
 */
const props = defineProps({
    icon: { type: String, required: true },
    /** Tooltip text, accessible name, and the visible label below `md`. */
    label: { type: String, required: true },
    variant: { type: String, default: 'default', validator: (v) => ['default', 'danger'].includes(v) },
    /** Kept for existing callers; the kit's tooltip places itself. */
    tooltipPosition: { type: String, default: 'top', validator: (v) => ['top', 'bottom'].includes(v) },
    href: { type: String, default: null },
    external: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    /** Stay a square glyph at every width (a tight inline row whose copy already says what it does). */
    iconOnly: { type: Boolean, default: false },
});

const tones = {
    default: 'border-primary/30 text-link hover:bg-primary hover:text-white',
    danger: 'border-danger/30 text-danger-fg hover:bg-danger hover:text-white',
};

// 40px on touch, the kit's compact 28px square from `md` up: three small
// targets in a row are hard to hit with a thumb, and the destructive one sits
// beside the benign ones.
const classes = computed(() => [
    'inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-md border bg-surface transition duration-150 ease-standard',
    'hover:-translate-y-px active:translate-y-0 active:scale-95 motion-reduce:transition-none motion-reduce:hover:translate-y-0',
    'focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring disabled:pointer-events-none disabled:opacity-40',
    'md:h-7 md:w-7 md:gap-0 md:px-0',
    props.iconOnly ? 'w-10' : 'px-3 text-sm font-medium',
    tones[props.variant],
]);

const tag = computed(() => {
    if (!props.href) return 'button';
    return props.external ? 'a' : Link;
});
</script>

<template>
    <Tooltip :label="label">
        <component
            :is="tag"
            :href="href ?? undefined"
            :type="href ? undefined : 'button'"
            :disabled="href ? undefined : disabled"
            :aria-label="label"
            :class="classes"
        >
            <Icon :name="icon" size="sm" />
            <span v-if="!iconOnly" class="md:hidden">{{ label }}</span>
        </component>
    </Tooltip>
</template>
