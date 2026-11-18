<script setup>
import { computed } from 'vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';

/**
 * PROCTAD's button, rendered by the shared kit's Button (@cscro8/ui) so it
 * looks and behaves as IMIS's does — ripple, sheen, focus ring, 44px touch
 * height. The props are PROCTAD's own, so no page changes; the variants map
 * onto the kit's:
 *
 *   primary → primary       outline → secondary (neutral, bordered)
 *   secondary → outline     ghost → ghost
 *   (brand tint)            white → secondary (on a dark band)
 *   accent → danger         link / link-accent → an inline text action
 *   (IMIS keeps brand red for decoration; a red fill means danger)
 *
 * `icon` takes PROCTAD's names ('check-circle'); the kit's Icon reads them.
 */
const props = defineProps({
    variant: {
        type: String,
        default: 'primary',
        validator: (v) => ['primary', 'secondary', 'accent', 'outline', 'ghost', 'white', 'link', 'link-accent'].includes(v),
    },
    size: {
        type: String,
        default: 'md',
        validator: (v) => ['sm', 'md', 'lg'].includes(v),
    },
    type: { type: String, default: 'button' },
    href: { type: String, default: null },
    external: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    block: { type: Boolean, default: false },
    /** Leading icon; decorative — the label carries the meaning. Replaced by the spinner while loading. */
    icon: { type: String, default: null },
});

const kitVariant = {
    primary: 'primary',
    secondary: 'outline',
    accent: 'danger',
    outline: 'secondary',
    ghost: 'ghost',
    white: 'secondary',
};

const isLink = computed(() => props.variant === 'link' || props.variant === 'link-accent');

// An inline text action (a table row's "Edit" / "Remove"): no padding or fill.
const linkClasses = computed(() => [
    'inline-flex items-center gap-1.5 text-sm font-medium underline-offset-2 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring disabled:pointer-events-none disabled:opacity-50',
    props.variant === 'link-accent' ? 'text-danger-fg hover:text-danger-hover' : 'text-link hover:text-primary-hover',
    props.block ? 'w-full' : '',
]);
</script>

<template>
    <Button
        v-if="!isLink"
        :variant="kitVariant[variant]"
        :size="size"
        :type="type"
        :href="href"
        :external="external"
        :loading="loading"
        :disabled="disabled"
        :icon="icon"
        :class="{ 'w-full': block }"
    >
        <slot />
    </Button>
    <Button
        v-else-if="href"
        variant="link"
        :size="size"
        :href="href"
        :external="external"
        :disabled="disabled"
        :icon="icon"
        :class="linkClasses"
    >
        <slot />
    </Button>
    <button v-else :type="type" :disabled="disabled || loading" :aria-busy="loading || undefined" :class="linkClasses">
        <Icon v-if="icon" :name="icon" size="sm" />
        <slot />
    </button>
</template>
