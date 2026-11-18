<script setup>
import { computed } from 'vue';
import { useToasts } from '@/Composables/useToasts';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';

const { toasts, dismiss, pause, resume } = useToasts();

/**
 * 'bottom' keeps toasts clear of the top of the screen. The public scanner
 * needs it: its scan verdict and sync status both sit at the top, and toasts
 * landing over them hide exactly what the operator is looking at.
 */
const props = defineProps({
    position: { type: String, default: 'top' },
});

const placement = computed(() => (props.position === 'bottom'
    ? 'bottom-4 sm:bottom-4 sm:right-4'
    : 'top-20 sm:top-20 sm:right-4'));

/*
 * The shared kit's toast (@cscro8/ui DialogHost): a card on the surface with
 * the menu shadow, the icon in a tinted round chip, a short title over the
 * message. Same titles and icons as IMIS's, so a notice reads alike in both.
 */
const styles = {
    success: { icon: 'checkCircle', title: 'Done', chip: 'bg-success-bg text-success-fg' },
    info: { icon: 'info', title: 'Notice', chip: 'bg-info-bg text-info-fg' },
    warning: { icon: 'exclamation', title: 'Heads up', chip: 'bg-warning-bg text-warning-fg' },
    error: { icon: 'xCircle', title: 'Something went wrong', chip: 'bg-danger-bg text-danger-fg' },
};
const styleFor = (variant) => styles[variant] ?? styles.info;

/**
 * Only errors interrupt. `role="alert"` is assertive — it cuts a screen reader
 * off mid-sentence, which is right for "Save failed" and actively hostile for
 * "Member saved". Everything else announces politely, at the next pause.
 *
 * The roles sit on the toasts rather than on the container: a container-level
 * live region wrapping elements that carry their own roles gets announced twice
 * by several screen readers.
 */
const roleFor = (variant) => (variant === 'error' ? 'alert' : 'status');
</script>

<template>
    <Teleport to="body">
        <div
            class="pointer-events-none fixed inset-x-0 z-toast flex flex-col items-end gap-2 p-4 sm:inset-x-auto"
            :class="placement"
        >
            <TransitionGroup
                enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
                :enter-from-class="position === 'bottom' ? 'translate-y-2 opacity-0' : '-translate-y-2 opacity-0'"
                leave-active-class="transition duration-150 motion-reduce:transition-none"
                leave-to-class="opacity-0"
                move-class="transition duration-200 motion-reduce:transition-none"
            >
                <div
                    v-for="toast in toasts"
                    :key="toast.id"
                    class="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border border-border bg-surface p-3.5 pr-3 text-sm shadow-menu sm:w-96"
                    :role="roleFor(toast.variant)"
                    @mouseenter="pause(toast.id)"
                    @mouseleave="resume(toast.id)"
                    @focusin="pause(toast.id)"
                    @focusout="resume(toast.id)"
                >
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full" :class="styleFor(toast.variant).chip" aria-hidden="true">
                        <Icon :name="styleFor(toast.variant).icon" size="sm" />
                    </span>
                    <div class="min-w-0 flex-1 pt-0.5">
                        <p class="font-semibold text-text">{{ styleFor(toast.variant).title }}</p>
                        <p class="mt-0.5 leading-relaxed text-text-muted">{{ toast.message }}</p>
                    </div>
                    <button
                        type="button"
                        class="shrink-0 rounded-md p-1 text-text-muted hover:bg-surface-muted hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring max-sm:p-2"
                        aria-label="Dismiss notification"
                        @click="dismiss(toast.id)"
                    >
                        <Icon name="close" size="sm" />
                    </button>
                </div>
            </TransitionGroup>
        </div>
    </Teleport>
</template>
