<script setup>
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import UserAvatar from '@cscro8/ui/Components/UI/UserAvatar.vue';

/**
 * IMIS's sign-out confirmation: the person's avatar in a softly breathing
 * glow, a short word, and two clear choices. The layout does the signing out
 * (and clears the exam-day caches); this only asks.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    user: { type: Object, required: true },
    roleLabel: { type: String, default: '' },
    loading: { type: Boolean, default: false },
});

defineEmits(['close', 'confirm']);

const firstName = (name) => String(name ?? '').trim().split(/\s+/)[0] ?? '';
</script>

<template>
    <Modal :open="open" title="Sign out of PROCTAD?" icon="logout" size="sm" @close="$emit('close')">
        <div class="flex flex-col items-center text-center">
            <div class="relative rounded-full">
                <span class="absolute -inset-2 rounded-full bg-primary/30 blur-md motion-safe:animate-breathe" aria-hidden="true" />
                <span class="relative flex rounded-full">
                    <UserAvatar :name="user.name" :photo-url="user.avatar_url ?? null" size="xl" />
                    <span class="pointer-events-none absolute inset-0 rounded-full border border-primary" aria-hidden="true" />
                </span>
                <span class="absolute -bottom-1 -right-1 flex h-8 w-8 items-center justify-center rounded-full bg-primary text-white ring-4 ring-surface">
                    <Icon name="logout" size="sm" />
                </span>
            </div>
            <p class="mt-4 break-words text-base font-semibold text-text">{{ user.name }}</p>
            <p v-if="roleLabel" class="text-xs text-text-muted">{{ roleLabel }}</p>
            <p class="mt-4 text-sm text-text-muted">
                Leaving already, {{ firstName(user.name) }}? Your work is saved and your session will end on this device.
            </p>
        </div>

        <template #footer>
            <div class="flex w-full flex-col gap-3">
                <Button variant="danger" class="w-full justify-center" :loading="props.loading" data-autofocus @click="$emit('confirm')">
                    <Icon v-if="!props.loading" name="logout" size="sm" />
                    Sign out
                </Button>
                <Button variant="primary" class="w-full justify-center" :disabled="props.loading" @click="$emit('close')">
                    Stay signed in
                </Button>
            </div>
        </template>
    </Modal>
</template>
