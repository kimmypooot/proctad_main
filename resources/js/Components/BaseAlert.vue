<script setup>
import Alert from '@cscro8/ui/Components/Feedback/Alert.vue';

/**
 * PROCTAD's alert, rendered by the shared kit's Alert (@cscro8/ui): the tinted
 * panel with its icon in a round chip, as IMIS shows it. PROCTAD's `error`
 * is the kit's `danger`; the rest are the same names.
 */
defineProps({
    variant: {
        type: String,
        default: 'info',
        validator: (v) => ['info', 'success', 'warning', 'error'].includes(v),
    },
    title: { type: String, default: null },
    dismissible: { type: Boolean, default: false },
});

const emit = defineEmits(['dismiss']);
</script>

<template>
    <Alert
        :tone="variant === 'error' ? 'danger' : variant"
        :title="title"
        :dismissible="dismissible"
        class="animate-fade-in motion-reduce:animate-none"
        @dismiss="emit('dismiss')"
    >
        <slot />
    </Alert>
</template>
