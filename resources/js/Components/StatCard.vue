<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import { useCountUp } from '@cscro8/ui/Composables/useCountUp.js';

/**
 * A stat in the shared kit's look (@cscro8/ui StatTile): a flat bordered
 * card, a small uppercase label, one big number that counts up on arrival,
 * and a tinted icon chip with a hairline ring that grows a little on hover.
 * PROCTAD's options are kept — the compact single row, the borderless cell,
 * the hint line, the whole card as a link (with the kit's interactive lift).
 */
const props = defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], default: null },
    icon: { type: String, default: null },
    hint: { type: String, default: null },
    /** Set false for a stat rendered as a plain grid cell inside a shared bordered container. */
    bordered: { type: Boolean, default: true },
    /** Single-row layout: icon on the left, label + value stacked to its right. */
    compact: { type: Boolean, default: false },
    /** Tints the icon chip. Decorative — doesn't change meaning. */
    accent: {
        type: String,
        default: 'brand',
        validator: (v) => ['brand', 'emerald', 'amber', 'accent', 'slate'].includes(v),
    },
    /** When set, the whole card becomes a link to the relevant module. */
    href: { type: String, default: null },
});

const rootTag = props.href ? Link : 'div';

const chip = {
    brand: 'bg-info-bg text-link',
    emerald: 'bg-success-bg text-success-fg',
    amber: 'bg-warning-bg text-warning-fg',
    accent: 'bg-danger-bg text-danger-fg',
    slate: 'bg-surface-muted text-text-muted',
};

// Numbers count up; anything else ("2.50 days", "—") shows as given.
const counted = useCountUp(() => (typeof props.value === 'number' ? props.value : 0));
const shown = computed(() => (typeof props.value === 'number' ? counted.value : props.value));

const surface = computed(() => (props.bordered
    ? ['rounded-lg border border-border bg-surface', props.href ? 'card-interactive' : '']
    : ''));
</script>

<template>
    <component
        :is="rootTag"
        v-if="compact"
        :href="href ?? undefined"
        class="group/tile flex items-center gap-3"
        :class="[surface, bordered ? 'p-4' : '']"
    >
        <span v-if="icon" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ring-1 ring-inset ring-current/15 transition-transform duration-200 ease-standard group-hover/tile:scale-110 motion-reduce:transition-none" :class="chip[accent]" aria-hidden="true">
            <Icon :name="icon" />
        </span>
        <div class="min-w-0">
            <p class="truncate text-xs font-semibold uppercase tracking-wide text-text-muted">{{ label }}</p>
            <p class="text-lg font-bold tabular-nums text-text">
                <slot>{{ shown }}</slot>
            </p>
        </div>
    </component>

    <component
        :is="rootTag"
        v-else
        :href="href ?? undefined"
        class="group/tile block h-full"
        :class="[surface, bordered ? 'p-4' : '']"
    >
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wide text-text-muted">{{ label }}</p>
                <p class="mt-1 text-3xl font-bold tabular-nums text-text">
                    <slot>{{ shown }}</slot>
                </p>
                <p v-if="hint" class="mt-1 text-xs text-text-muted">{{ hint }}</p>
            </div>
            <span v-if="icon" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg ring-1 ring-inset ring-current/15 transition-transform duration-200 ease-standard group-hover/tile:scale-110 motion-reduce:transition-none" :class="chip[accent]" aria-hidden="true">
                <Icon :name="icon" />
            </span>
        </div>
    </component>
</template>
